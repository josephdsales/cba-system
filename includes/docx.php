<?php
// =============================================
// Minimal OOXML (.docx) writer — no libraries beyond the zip extension.
//
// Why this exists: includes/pdf.php renders text with Helvetica encoded as
// WINDOWS-1252, so characters with no Latin-1 equivalent are dropped (pi,
// sqrt, sum, most Greek letters) or approximated (<= instead of <=).
// For a mathematics paper that is a real loss. A .docx is UTF-8 XML in a
// ZIP and Word lays it out with the reader's own fonts, so every character
// survives and there is nothing to subset.
//
// There is no layout engine here on purpose: paragraphs and images are
// emitted in order and Word does the wrapping, pagination and printing.
//
// Parts written:
//   [Content_Types].xml          what each file in the package is
//   _rels/.rels                  points at word/document.xml
//   word/document.xml            the body
//   word/_rels/document.xml.rels styles + one entry per image
//   word/styles.xml              default font/size
//   word/media/imageN.png|jpg    the pictures
//
// Include AFTER includes/qimages.php if you use addImageDataUri() with
// images validated by qimg_uri(); this class re-validates on its own.
// =============================================

class DocxWriter {
    const EMU_PER_INCH = 914400;   // English Metric Units: 1 inch
    const EMU_PER_PX   = 9525;     // 1 pixel at 96 dpi

    /** @var array<int,array> body blocks in document order */
    private array $blocks = [];
    /** @var array<string,string> 'word/media/image1.png' => raw bytes */
    private array $media = [];
    /** @var array<string,string> 'rId3' => 'media/image1.png' */
    private array $imgRels = [];
    /** @var array<string,true> file extensions that need a content-type */
    private array $extUsed = [];
    private int $rIdSeq = 2;        // rId1 is styles.xml
    private int $mediaSeq = 0;
    /** @var string|null footer text (one paragraph per "\n"-separated line) */
    private ?string $footerText = null;
    private int $footerRid = 0;     // reserved when setFooter() runs
    private int $settingsRid = 0;   // settings.xml (tells Word to refresh fields)

    // ---------- building ----------

    // Text repeated at the bottom of every page, matching MiniPDF::setFooter()
    // (8 pt, left-aligned; "Page X of Y" on the right like the PDF).
    // Must be called before files()/send(); the part and its relationships are
    // allocated once, so calling it twice only replaces the text.
    public function setFooter(string $text): void {
        if ($this->footerRid === 0) {
            $this->footerRid  = $this->rIdSeq++;
            $this->settingsRid = $this->rIdSeq++;
        }
        $this->footerText = $text;
    }

    // A run of text. $size is in points, $indent in levels (0.5" each),
    // $gap is spacing after the paragraph in points.
    //
    // Leading spaces are how the rest of this app expresses indentation (the
    // PDF writer prints them literally), so they are converted into a real
    // paragraph indent here — a run of spaces looks wrong in Word.
    public function line(string $text, int $size = 11, bool $bold = false, int $indent = 0, int $gap = 0): void {
        if (preg_match('/^( +)/', $text, $m)) {
            $indent = max($indent, (int)round(strlen($m[1]) / 4));
            $text = substr($text, strlen($m[1]));
        }
        $this->blocks[] = ['t' => 'line', 'text' => $text, 'size' => $size,
            'bold' => $bold, 'indent' => max(0, $indent), 'gap' => max(0, $gap)];
    }

    public function blank(int $n = 1): void {
        for ($i = 0; $i < $n; $i++) $this->blocks[] = ['t' => 'blank'];
    }

    // A picture given as a data URI (the form every question image is stored
    // in). Scaled down to fit $maxWpt x $maxHpt (points) but never enlarged.
    // Returns false when there is no usable picture — the caller treats that
    // exactly like the PDF path treats a missing image: silently nothing.
    public function addImageDataUri(?string $uri, float $maxWpt = 420.0, float $maxHpt = 260.0, int $indent = 0): bool {
        if (!is_string($uri)) return false;
        $uri = trim($uri);
        $comma = strpos($uri, ',');
        if ($comma === false) return false;
        if (!preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $uri)) return false;
        $bytes = base64_decode(substr($uri, $comma + 1), true);
        if ($bytes === false || $bytes === '') return false;
        $info = @getimagesizefromstring($bytes);
        if ($info === false || (int)$info[0] < 1 || (int)$info[1] < 1) return false;
        $mime = strtolower((string)($info['mime'] ?? ''));
        $ext  = $mime === 'image/png' ? 'png' : ($mime === 'image/gif' ? 'gif'
            : (in_array($mime, ['image/jpeg', 'image/jpg'], true) ? 'jpeg' : ''));

        // Word does not reliably read WebP, so re-encode it (GD is installed
        // in the Docker image). Without GD the picture is dropped rather than
        // written in a format Word may refuse to open.
        if ($ext === '') {
            if ($mime !== 'image/webp' || !function_exists('imagecreatefromstring')) return false;
            $src = @imagecreatefromstring($bytes);
            if (!$src) return false;
            ob_start();
            imagepng($src);
            $bytes = (string)ob_get_clean();
            imagedestroy($src);
            if ($bytes === '') return false;
            $info = @getimagesizefromstring($bytes);
            if ($info === false || (int)$info[0] < 1 || (int)$info[1] < 1) return false;
            $ext = 'png';
        }

        $this->mediaSeq++;
        $file = 'word/media/image' . $this->mediaSeq . '.' . $ext;
        $this->media[$file] = $bytes;
        $rid = 'rId' . $this->rIdSeq++;
        $this->imgRels[$rid] = 'media/image' . $this->mediaSeq . '.' . $ext;
        $this->extUsed[$ext] = true;

        // Fit inside the box, keeping the aspect ratio; never upscale, so a
        // small diagram stays the size the teacher drew it.
        $w = (int)$info[0] * self::EMU_PER_PX;
        $h = (int)$info[1] * self::EMU_PER_PX;
        $boxW = (int)round($maxWpt / 72 * self::EMU_PER_INCH);
        $boxH = (int)round($maxHpt / 72 * self::EMU_PER_INCH);
        $scale = min(1.0, $boxW / $w, $boxH / $h);

        $this->blocks[] = ['t' => 'image', 'rid' => $rid,
            'cx' => max(1, (int)round($w * $scale)),
            'cy' => max(1, (int)round($h * $scale)),
            'indent' => max(0, $indent)];
        return true;
    }

    // ---------- package parts ----------

    /** Every file in the package: path => content. Used by send() and tests. */
    public function files(): array {
        $out = [
            '[Content_Types].xml'          => $this->contentTypesXml(),
            '_rels/.rels'                  => $this->rootRelsXml(),
            'word/document.xml'            => $this->documentXml(),
            'word/_rels/document.xml.rels' => $this->documentRelsXml(),
            'word/styles.xml'              => $this->stylesXml(),
        ];
        if ($this->footerText !== null) {
            $out['word/footer1.xml']  = $this->footerXml();
            $out['word/settings.xml'] = $this->settingsXml();
        }
        return $out + $this->media;
    }

    private static function esc(string $s): string {
        // & < > and the quotes first (ENT_XML1 also escapes apostrophes, which
        // is legal inside element content and keeps the output boring).
        $s = htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        // Control bytes are valid UTF-8 but ILLEGAL in XML 1.0 — a single one
        // makes Word refuse the whole file. Tab/LF/CR are allowed and kept.
        // Safe to do byte-wise: after escaping, every byte >= 0x80 belongs to
        // a multibyte sequence whose bytes are all >= 0x80.
        return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    }

    private function contentTypesXml(): string {
        $defaults = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                  . '<Default Extension="xml" ContentType="application/xml"/>';
        foreach (array_keys($this->extUsed) as $ext) {
            $ct = $ext === 'png' ? 'image/png' : ($ext === 'gif' ? 'image/gif' : 'image/jpeg');
            $defaults .= '<Default Extension="' . $ext . '" ContentType="' . $ct . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . $defaults
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . ($this->footerText !== null
                ? '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
                  . '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
                : '')
            . '</Types>';
    }

    private function rootRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
    }

    private function documentRelsXml(): string {
        $out = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        foreach ($this->imgRels as $rid => $target) {
            $out .= '<Relationship Id="' . $rid . '"'
                  . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                  . ' Target="' . self::esc($target) . '"/>';
        }
        if ($this->footerText !== null) {
            $out .= '<Relationship Id="rId' . $this->footerRid . '"'
                  . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer"'
                  . ' Target="footer1.xml"/>'
                  . '<Relationship Id="rId' . $this->settingsRid . '"'
                  . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings"'
                  . ' Target="settings.xml"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $out . '</Relationships>';
    }

    // The footer part: one paragraph per line, 8 pt like the PDF's footer,
    // with "Page X of Y" pushed to the right margin by a right tab stop.
    // PAGE/NUMPAGES are field codes; settings.xml makes Word refresh them
    // when the document opens (the cached "1" is a placeholder).
    private function footerXml(): string {
        $lines = explode("\n", (string)$this->footerText);
        $tabPos = 11906 - 1440 - 1440;              // page width - both margins, twips
        $body = '';
        foreach ($lines as $i => $text) {
            $last = ($i === count($lines) - 1);
            $pPr = '<w:pPr><w:tabs><w:tab w:val="right" w:pos="' . $tabPos . '"/></w:tabs>'
                 . '<w:spacing w:after="0"/></w:pPr>';
            $rPr = '<w:rPr><w:sz w:val="16"/><w:szCs w:val="16"/></w:rPr>';   // 8 pt
            $body .= '<w:p>' . $pPr
                  . '<w:r>' . $rPr . '<w:t xml:space="preserve">' . self::esc($text) . '</w:t></w:r>';
            if ($last) {
                $body .= '<w:r>' . $rPr . '<w:tab/><w:t xml:space="preserve">Page </w:t></w:r>'
                      . '<w:fldSimple w:instr=" PAGE "><w:r>' . $rPr . '<w:t>1</w:t></w:r></w:fldSimple>'
                      . '<w:r>' . $rPr . '<w:t xml:space="preserve"> of </w:t></w:r>'
                      . '<w:fldSimple w:instr=" NUMPAGES "><w:r>' . $rPr . '<w:t>1</w:t></w:r></w:fldSimple>';
            }
            $body .= '</w:p>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . $body . '</w:ftr>';
    }

    // Only job: ask Word to refresh fields (the page numbers) on open.
    private function settingsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:updateFields w:val="true"/></w:settings>';
    }

    private function stylesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr>'
            . '<w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>'
            . '<w:sz w:val="22"/><w:szCs w:val="22"/>'
            . '</w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:pPrDefault>'
            . '</w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal">'
            . '<w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '</w:styles>';
    }

    private function documentXml(): string {
        $body = '';
        $imgN = 0;   // local, so files() can be called repeatedly with the same result
        foreach ($this->blocks as $b) {
            if ($b['t'] === 'line')       $body .= $this->paragraphXml($b);
            elseif ($b['t'] === 'image')  $body .= $this->imageXml($b, ++$imgN);
            else                          $body .= '<w:p/>';   // blank line
        }
        // A4 with 1" margins, matching the PDF's page size. The footer
        // reference must be the first child of sectPr (schema order).
        $foot = $this->footerText !== null
            ? '<w:footerReference w:type="default" r:id="rId' . $this->footerRid . '"/>' : '';
        $body .= '<w:sectPr>' . $foot . '<w:pgSz w:w="11906" w:h="16838"/>'
               . '<w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"'
               . ' w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<w:body>' . $body . '</w:body></w:document>';
    }

    private function paragraphXml(array $b): string {
        $pPr = '<w:pPr>';
        $sp = [];
        if ($b['gap'] > 0)  $sp[] = 'w:after="' . ($b['gap'] * 20) . '"';   // 1 pt = 20 twips
        if ($sp) $pPr .= '<w:spacing ' . implode(' ', $sp) . '/>';
        if ($b['indent'] > 0) $pPr .= '<w:ind w:left="' . ($b['indent'] * 720) . '"/>';  // 0.5" per level
        $pPr .= '</w:pPr>';

        $rPr = '<w:rPr>';
        if ($b['bold']) $rPr .= '<w:b/><w:bCs/>';
        $sz = max(8, min(72, (int)$b['size'])) * 2;   // half-points
        $rPr .= '<w:sz w:val="' . $sz . '"/><w:szCs w:val="' . $sz . '"/></w:rPr>';

        return '<w:p>' . $pPr . '<w:r>' . $rPr
             . '<w:t xml:space="preserve">' . self::esc($b['text']) . '</w:t>'
             . '</w:r></w:p>';
    }

    private function imageXml(array $b, int $id): string {
        $ind = $b['indent'] > 0 ? '<w:ind w:left="' . ($b['indent'] * 720) . '"/>' : '';
        $size = 'cx="' . $b['cx'] . '" cy="' . $b['cy'] . '"';
        return '<w:p><w:pPr>' . $ind . '</w:pPr><w:r><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent ' . $size . '/><wp:effectExtent l="0" t="0" r="0" b="0"/>'
            . '<wp:docPr id="' . $id . '" name="Picture ' . $id . '"/>'
            . '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic><pic:nvPicPr>'
            . '<pic:cNvPr id="' . $id . '" name="Picture ' . $id . '"/>'
            . '<pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="' . $b['rid'] . '"/>'
            . '<a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext ' . $size . '/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:inline>'
            . '</w:drawing></w:r></w:p>';
    }

    // ---------- output ----------

    // Zip every part and stream it as a download. The file is built in the
    // system temp dir (never next to the app) and removed afterwards; the
    // bytes are written out a megabyte at a time so a picture-heavy result
    // does not have to sit in memory twice.
    public function send(string $filename): void {
        if (!class_exists('ZipArchive')) {
            http_response_code(500);
            exit('Word export is not available on this server (the zip PHP extension is missing).');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cba');
        if ($tmp === false) {
            http_response_code(500);
            exit('Cannot build the document (temporary file unavailable).');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('cannot open the archive for writing');
            }
            foreach ($this->files() as $name => $content) $zip->addFromString($name, $content);
            $zip->close();

            $size = (int)filesize($tmp);
            header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . $size);
            header('Cache-Control: private, must-revalidate');
            header('X-Content-Type-Options: nosniff');

            $fh = @fopen($tmp, 'rb');
            if ($fh !== false) {
                while (!feof($fh)) {
                    $chunk = fread($fh, 1048576);
                    if ($chunk === false) break;
                    echo $chunk;
                    if (ob_get_level() > 0) @ob_flush();
                    flush();
                }
                fclose($fh);
            }
        } finally {
            @unlink($tmp);
        }
        exit;
    }
}
