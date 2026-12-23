<?php
// Minimal pure-PHP PDF writer (no libraries needed): A4, Helvetica.
// Used for direct "Download as PDF" (bypasses the print dialog).
// Supports text lines + bordered tables.
class MiniPDF {
    private $pages = [];
    private $cur = [];
    private $y = 800;
    private $footer = '';
    private $footerCenter = false;
    private $footerColor = null;
    private $headerSegs = null;
    private $images = [];   // JPEG payloads shared by all pages: [['bytes','w','h','channels'], ...]
    private $imageIdx = []; // md5(payload) => 1-based index in $images (dedupe)
    const LEFT = 50; const TOP = 800; const BOTTOM = 50; const PW = 595; const PH = 842;

    // $text may contain "\n" for multiple lines (first line is drawn bold,
    // matching the site footer's bold school name). $center centers the lines
    // like includes/footer.php; default false keeps the classic left-aligned
    // single-line footer used by existing PDFs. $color = [r,g,b] (null = black).
    public function setFooter(string $text, bool $center = false, ?array $color = null): void {
        $this->footer = $text;
        $this->footerCenter = $center;
        $this->footerColor = $color;
    }

    // Colored bar at the top of every page, like the site topbar.
    // $left/$right: segments [['text'=>..., 'color'=>[r,g,b], 'bold'=>bool,
    // 'size'=>float], ...] — left-aligned from LEFT, right-aligned to PW-LEFT.
    public function setHeader(array $left, array $right, array $bg, float $height = 28): void {
        $this->headerSegs = ['left' => $left, 'right' => $right, 'bg' => $bg, 'height' => $height];
    }

    public function addLine(string $text, int $size = 11, bool $bold = false, int $gap = 0, ?array $color = null): void {
        $h = $size * 1.35;
        foreach ($this->wrap($text, $size) as $w) {
            if ($this->y < self::BOTTOM) {
                $this->pages[] = $this->cur; $this->cur = []; $this->y = self::TOP;
            }
            $this->cur[] = ['t', $size, $bold, self::LEFT, $this->y, $w, $color];
            $this->y -= $h;
        }
        $this->y -= $gap;
    }

    public function blank(int $n = 1): void {
        for ($i = 0; $i < $n; $i++) $this->addLine(' ');
    }

    // Draw a JPEG at the left margin (question / choice illustrations).
    // $iw/$ih are the image's pixel size; it is scaled DOWN to fit
    // $maxW x $maxH points and never upscaled, then breaks the page if it
    // still does not fit — the same pagination rule addLine() uses.
    // JPEG bytes come from qimg_pdf() in includes/qimages.php.
    // $x offsets the left edge (option images sit under their label).
    public function addImage(string $jpeg, int $iw, int $ih, float $maxW = 460.0, float $maxH = 260.0, int $gap = 6, int $channels = 3, ?float $x = null): void {
        if ($jpeg === '' || $iw < 1 || $ih < 1) return;
        $scale = min($maxW / $iw, $maxH / $ih, 1.0);
        $w = $iw * $scale; $h = $ih * $scale;
        if ($this->y - $h < self::BOTTOM) {
            $this->pages[] = $this->cur; $this->cur = []; $this->y = self::TOP;
        }
        $hash = md5($jpeg);
        if (!isset($this->imageIdx[$hash])) {
            $this->images[] = ['bytes' => $jpeg, 'w' => $iw, 'h' => $ih, 'channels' => $channels === 1 ? 1 : 3];
            $this->imageIdx[$hash] = count($this->images);
        }
        $this->cur[] = ['i', $x ?? self::LEFT, $this->y - $h, $w, $h, $this->imageIdx[$hash]];
        $this->y -= $h + $gap;
    }

    // Bordered table. $widths must sum to <= 495. Header is drawn once (not
    // repeated on page breaks). $opts (all optional — defaults = legacy look):
    //   border      => [r,g,b] cell border color (default black)
    //   headerFill  => [r,g,b]|null header cell background (default 0.9 gray)
    //   headerColor => [r,g,b]|null header text color (default black)
    //   headerBold  => bool (default true)
    // Cells may be strings or specs:
    //   ['text' => ..., 'color' => [r,g,b], 'fill' => [r,g,b]|null, 'bold' => bool]
    //   ['runs' => [[text, color], ...]]  // multiple colored runs in one cell
    public function table(array $headers, array $widths, array $rows, int $size = 9, array $opts = []): void {
        $rowH = 16;
        $border = $opts['border'] ?? [0, 0, 0];
        $hFill = array_key_exists('headerFill', $opts) ? $opts['headerFill'] : 0.9;
        $hColor = $opts['headerColor'] ?? null;
        $hBold = $opts['headerBold'] ?? true;
        $total = array_sum($widths);
        $avail = self::PW - self::LEFT * 2;
        if ($total > $avail) { $scale = $avail / $total; foreach ($widths as &$w) $w = $w * $scale; unset($w); }
        $drawRow = function (array $cells, bool $bold, $fill, ?array $color) use ($widths, $rowH, $size, $border) {
            if ($this->y - $rowH < self::BOTTOM) {
                $this->pages[] = $this->cur; $this->cur = []; $this->y = self::TOP;
            }
            $x = self::LEFT; $yTop = $this->y;
            foreach ($cells as $i => $c) {
                $w = $widths[$i];
                $spec = is_array($c) ? $c : ['text' => (string)$c];
                $cellFill = array_key_exists('fill', $spec) ? $spec['fill'] : $fill;
                $cellColor = $spec['color'] ?? $color;
                $cellBold = $spec['bold'] ?? $bold;
                $this->cur[] = ['r', $x, $yTop - $rowH, $w, $rowH, $cellFill, $border];
                if (!empty($spec['runs'])) {
                    // Multiple colored runs — drawn left-to-right, no truncation
                    // (callers size the column to fit their content).
                    $rx = $x + 3;
                    foreach ($spec['runs'] as $run) {
                        $rText = (string)$run[0];
                        $this->cur[] = ['t', $size, $cellBold, $rx, $yTop - 12, $rText, $run[1] ?? $cellColor];
                        $rx += $this->textWidth($rText, $size);
                    }
                } else {
                    $c = (string)($spec['text'] ?? '');
                    $maxChars = max(4, (int)(($w - 6) / ($size * 0.52)));
                    $clen = function_exists('mb_strlen') ? mb_strlen($c, 'UTF-8') : strlen($c);
                    if ($clen > $maxChars) {
                        $c = (function_exists('mb_substr') ? mb_substr($c, 0, $maxChars - 3, 'UTF-8') : substr($c, 0, $maxChars - 3)) . '...';
                    }
                    $this->cur[] = ['t', $size, $cellBold, $x + 3, $yTop - 12, $c, $cellColor];
                }
                $x += $w;
            }
            $this->y -= $rowH;
        };
        $drawRow($headers, $hBold, $hFill, $hColor);
        foreach ($rows as $r) {
            $drawRow(array_values($r), false, null, null);
        }
    }

    private function wrap(string $text, int $size): array {
        $max = $size >= 14 ? 55 : 88;
        $words = preg_split('/\s+/', trim($text));
        $lines = []; $line = '';
        foreach ($words as $w) {
            if ($line !== '' && strlen($line . ' ' . $w) > $max) { $lines[] = $line; $line = $w; }
            else $line = $line === '' ? $w : $line . ' ' . $w;
        }
        if ($line !== '' || !$lines) $lines[] = $line;
        return $lines;
    }

    // Rough advance-width estimate for Helvetica — only used to center footer
    // lines (approximation is fine; exact metrics would need font tables).
    private function textWidth(string $text, float $size): float {
        $w = 0.0;
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $o = ord($text[$i]);
            if ($o === 32) $w += 0.28;
            elseif ($o > 127) $w += 0.66;              // accented caps (Ñ etc.)
            elseif ($text[$i] >= 'A' && $text[$i] <= 'Z') $w += 0.66;
            elseif ($text[$i] >= '0' && $text[$i] <= '9') $w += 0.556;
            else $w += 0.52;
        }
        return $w * $size;
    }

    public static function esc(string $s): string {
        $s = @iconv('UTF-8', 'WINDOWS-1252//TRANSLIT//IGNORE', $s);
        if ($s === false) $s = '';
        $out = '';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i]; $o = ord($c);
            if ($c === '(' || $c === ')' || $c === '\\') $out .= '\\' . $c;
            elseif ($o < 32 || $o > 126) $out .= sprintf('\\%03o', $o);
            else $out .= $c;
        }
        return $out;
    }

    // Draw the topbar replica: background bar + left/right colored segments.
    private function renderHeader(): string {
        $hd = $this->headerSegs;
        $h = $hd['height'];
        $yBar = self::PH - $h;
        $bg = $hd['bg'];
        $s = sprintf('%.3f %.3f %.3f rg %.2f %.2f %.2f %.2f re f' . "\n",
            $bg[0], $bg[1], $bg[2], 0, $yBar, self::PW, $h);
        $drawSegs = function (array $segs, float $x) use ($yBar, $h) {
            $out = '';
            foreach ($segs as $seg) {
                $size = (float)($seg['size'] ?? 9);
                $base = $yBar + $h / 2 + $size * 0.36;
                $c = $seg['color'] ?? [0, 0, 0];
                $out .= sprintf('%.3f %.3f %.3f rg BT /%s %s Tf %.2f %.2f Td (',
                        $c[0], $c[1], $c[2], !empty($seg['bold']) ? 'F2' : 'F1', $size, $x, $base)
                    . self::esc((string)$seg['text']) . ") Tj ET\n";
                $x += $this->textWidth((string)$seg['text'], $size);
            }
            return [$out, $x];
        };
        list($out, $endX) = $drawSegs($hd['left'], self::LEFT);
        $s .= $out;
        $rightW = 0.0;
        foreach ($hd['right'] as $seg) $rightW += $this->textWidth((string)$seg['text'], (float)($seg['size'] ?? 9));
        $rx = (self::PW - self::LEFT) - $rightW;   // right-aligned to the body margin
        $minX = $endX + 12;
        if ($rx < $minX) $rx = $minX;              // never overlap the brand
        list($out2,) = $drawSegs($hd['right'], $rx);
        return $s . $out2;
    }

    // Stream object for one embedded JPEG (DCTDecode = JPEG passed through
    // unchanged). 1 component -> DeviceGray, otherwise DeviceRGB; CMYK JPEGs
    // never get here (qimg_pdf() re-encodes or drops them).
    private function imageObject(array $img): string {
        $cs = ((int)$img['channels'] === 1) ? '/DeviceGray' : '/DeviceRGB';
        return '<< /Type /XObject /Subtype /Image /Width ' . (int)$img['w']
            . ' /Height ' . (int)$img['h']
            . ' /ColorSpace ' . $cs . ' /BitsPerComponent 8 /Filter /DCTDecode'
            . ' /Length ' . strlen($img['bytes']) . " >>\nstream\n"
            . $img['bytes'] . "\nendstream";
    }

    public function render(): string {
        $this->pages[] = $this->cur;
        $contents = [];
        $pageXobjs = [];   // per-page /XObject resource entries (image refs)
        $totalPages = count($this->pages);
        // Object layout: 1 catalog, 2 pages, then per page (page, contents),
        // then the two fonts, then the image XObjects (see $imgBase below).
        $fontBase = 3 + $totalPages * 2;
        foreach ($this->pages as $pi => $page) {
            $s = '';
            if ($this->headerSegs !== null) $s .= $this->renderHeader();
            $xobjs = '';
            foreach ($page as $rec) {
                if ($rec[0] === 'i') {
                    list(, $ix, $iy, $iw, $ih, $idx) = $rec;
                    $s .= sprintf('q %.2f 0 0 %.2f %.2f %.2f cm /Im%d Do Q' . "\n", $iw, $ih, $ix, $iy, $idx);
                    $xobjs .= '/Im' . $idx . ' ' . ($fontBase + 1 + $idx) . ' 0 R ';
                    continue;
                }
                if ($rec[0] === 'r') {
                    list(, $x, $y, $w, $h, $fill, $stroke) = $rec;
                    if ($fill !== null) {
                        $s .= (is_array($fill)
                                ? sprintf('%.3f %.3f %.3f rg ', $fill[0], $fill[1], $fill[2])
                                : sprintf('%.2f %.2f %.2f rg ', $fill, $fill, $fill))
                            . sprintf('%.2f %.2f %.2f %.2f re f' . "\n", $x, $y, $w, $h);
                    }
                    $s .= (is_array($stroke)
                            ? sprintf('%.3f %.3f %.3f rg ', $stroke[0], $stroke[1], $stroke[2])
                            : '0 0 0 rg ')
                        . sprintf('%.2f %.2f %.2f %.2f re S' . "\n", $x, $y, $w, $h);
                } else {
                    list(, $size, $bold, $x, $y, $text) = $rec;
                    $color = $rec[6] ?? null;
                    $f = $bold ? 'F2' : 'F1';
                    $s .= ($color === null ? '0 0 0' : sprintf('%.3f %.3f %.3f', $color[0], $color[1], $color[2]))
                        . ' rg BT /' . $f . ' ' . $size . ' Tf ' . $x . ' ' . $y . ' Td (' . self::esc($text) . ") Tj ET\n";
                }
            }
            if ($this->footer !== '') {
                $fc = $this->footerColor;
                $fcs = $fc === null ? '0 0 0' : sprintf('%.3f %.3f %.3f', $fc[0], $fc[1], $fc[2]);
                $flines = explode("\n", $this->footer);
                $fn = count($flines);
                $fy = 30 + 11 * ($fn - 1); // last line sits at y=30, like before
                foreach ($flines as $fi => $fline) {
                    $fx = self::LEFT;
                    if ($this->footerCenter) {
                        $fx = (self::PW - $this->textWidth($fline, 8)) / 2;
                        if ($fx < 4) $fx = 4;
                    }
                    $ff = ($fn > 1 && $fi === 0) ? 'F2' : 'F1';
                    $s .= $fcs . ' rg BT /' . $ff . ' 8 Tf ' . sprintf('%.2f', $fx) . ' ' . $fy . ' Td (' . self::esc($fline) . ") Tj ET\n";
                    $fy -= 11;
                }
                $s .= $fcs . ' rg BT /F1 8 Tf 470 30 Td (Page ' . ($pi + 1) . ' of ' . $totalPages . ") Tj ET\n";
            }
            $pageXobjs[$pi] = $xobjs;
            $contents[] = $s;
        }
        $n = count($contents);
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        for ($i = 0; $i < $n; $i++) $kids[] = (3 + $i * 2) . ' 0 R';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        $fontBase = 3 + $n * 2;
        for ($i = 0; $i < $n; $i++) {
            $pnum = 3 + $i * 2; $cnum = $pnum + 1;
            $pxo = $pageXobjs[$i] ?? '';
            $objs[$pnum] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 ' . $fontBase . ' 0 R /F2 ' . ($fontBase + 1) . ' 0 R >>'
                . ($pxo !== '' ? ' /XObject << ' . $pxo . '>>' : '')
                . ' >> /Contents ' . $cnum . ' 0 R >>';
            $objs[$cnum] = "<< /Length " . strlen($contents[$i]) . " >>\nstream\n" . $contents[$i] . 'endstream';
        }
        // /Encoding is REQUIRED to match what esc() writes: it converts text
        // to WINDOWS-1252 (= WinAnsiEncoding) but, without this entry, every
        // viewer falls back to its own default code table and mangles the
        // accented characters. Measured in Chrome's PDF viewer on the same
        // bytes: "DOÑA é ñ" came out as "DOÑA Ø æ" (tilde over the wrong
        // letter, é as O-slash, ñ as a-ligature). ASCII is identical in both
        // tables, so declaring it can only fix characters, never break them.
        $objs[$fontBase] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[$fontBase + 1] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $max = $fontBase + 1;
        // Image XObjects come right after the fonts, numbered 1-based to match
        // the /Im<n> names referenced from each page's /XObject resources.
        $imgBase = $fontBase + 2;
        foreach ($this->images as $i => $img) {
            $objs[$imgBase + $i] = $this->imageObject($img);
            $max = $imgBase + $i;
        }
        $pdf = "%PDF-1.4\n";
        $off = [];
        for ($i = 1; $i <= $max; $i++) { $off[$i] = strlen($pdf); $pdf .= $i . " 0 obj\n" . $objs[$i] . "\nendobj\n"; }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n" . '0 ' . ($max + 1) . "\n" . "0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) $pdf .= sprintf("%010d 00000 n \n", $off[$i]);
        $pdf .= 'trailer' . "\n" . '<< /Size ' . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}
