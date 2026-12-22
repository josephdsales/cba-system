<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/qimages.php';
$user = require_role('teacher');

$exam_id = (int)($_GET['exam_id'] ?? 0);
$st = db()->prepare('SELECT * FROM exams WHERE id=? AND teacher_id=?');
$st->execute([$exam_id, $user['id']]);
$exam = $st->fetch();
if (!$exam) { header('Location: teacher_exams.php'); exit; }

// Ensure the questions table has steps_data + the 'arrangingsteps' qtype
// (older deployments created the table before these existed).
ensure_arrangingsteps();
// Image columns on questions + the staging table for .docx pictures.
ensure_question_images();
ensure_exam_import_images();

// ---------- helpers ----------
// Read a .docx: its plain text plus every embedded picture.
// Each <w:drawing>/<w:pict> block is swapped for a [[IMG:token]] marker before
// tag-stripping (markers are plain text, so they survive strip_tags) and the
// picture bytes come back under the same token. The parsers then attach a
// marker to whichever question or option it sits in.
function docx_read(string $path): array {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('Cannot open .docx file.');
    try {
        $xml = $zip->getFromName('word/document.xml');
        if (!$xml) throw new RuntimeException('Invalid .docx: word/document.xml missing.');

        // rId -> zip path, from word/_rels/document.xml.rels.
        // Attribute order inside <Relationship> varies between producers,
        // so Id and Target are matched independently.
        $relMap = [];
        $rels = $zip->getFromName('word/_rels/document.xml.rels');
        if ($rels && preg_match_all('#<Relationship\b[^>]*>#i', $rels, $relTags)) {
            foreach ($relTags[0] as $tag) {
                if (!preg_match('#\bId="([^"]+)"#', $tag, $idm)) continue;
                if (!preg_match('#\bTarget="([^"]+)"#', $tag, $tm)) continue;
                $relMap[$idm[1]] = docx_zip_path('word', $tm[1]);
            }
        }

        $images = []; // token => raw bytes
        $seen = [];   // md5(bytes) => token (a picture used twice costs one slot)
        $n = 0;
        $grab = function (array $m) use (&$images, &$seen, &$n, $relMap, $zip): string {
            $block = $m[0];
            if (!preg_match('#r:(?:embed|id)="([^"]+)"#i', $block, $rm)) return '';
            $target = $relMap[$rm[1]] ?? '';
            // only real media: charts/OLE/SmartArt also use r:embed but are not pictures
            if ($target === '' || !preg_match('#^word/media/#', $target)) return '';
            $bytes = $zip->getFromName($target);
            if ($bytes === false || $bytes === '') return '';
            $hash = md5($bytes);
            if (!isset($seen[$hash])) {
                $n++;
                $seen[$hash] = 'img' . $n;
                $images['img' . $n] = $bytes;
            }
            return '[[IMG:' . $seen[$hash] . ']]';
        };
        // mc:AlternateContent wraps a DrawingML choice AND a VML fallback of the
        // SAME picture - replace the whole block first so it counts only once.
        $xml = preg_replace_callback('#<mc:AlternateContent\b.*?</mc:AlternateContent>#is', $grab, $xml);
        $xml = preg_replace_callback('#<w:drawing\b.*?</w:drawing>#is', $grab, $xml);
        $xml = preg_replace_callback('#<w:pict\b.*?</w:pict>#is', $grab, $xml);

        // paragraphs AND table cells/rows -> newlines; soft line-breaks -> newlines too
        $xml = preg_replace('/<\/(w:p|w:tc|w:tr)[^>]*>/i', "\n", $xml);
        $xml = preg_replace('/<w:br[^>]*\/>/i', "\n", $xml);
        $xml = preg_replace('/<w:tab[^>]*\/>/i', ' ', $xml);
        $text = strip_tags($xml);
        // collapse 3+ newlines (keeps blank-line separators intact)
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return ['text' => html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8'), 'images' => $images];
    } finally {
        $zip->close();
    }
}

// Resolve a relationship Target (relative to the folder of the part that owns
// the .rels file) into a plain zip path: 'word' + 'media/a.png' -> word/media/a.png.
function docx_zip_path(string $base, string $target): string {
    $parts = [];
    $segments = ($target !== '' && $target[0] === '/')
        ? explode('/', ltrim($target, '/'))
        : explode('/', $base . '/' . $target);
    foreach ($segments as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($parts); continue; }
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

// Parse plain-text / docx exam format into questions.
// Supports paper-style tests with section headers (Multiple Choice, True or False,
// Identification, Arranging Steps), two-column options, inline ID items, and optional answers.
function parse_exam_text(string $text): array {
    $text = str_replace(["\r\n", "\r"], "\n", trim($text));
    // Keep leading indentation (code blocks!) but drop blank lines.
    $lines = [];
    foreach (explode("\n", $text) as $raw) {
        $raw = rtrim($raw);
        if (trim($raw) !== '') $lines[] = $raw;
    }
    $flat = array_map('trim', $lines); // the legacy scanner expects trimmed lines

    // Files that number their questions (Q1. / 1. / Question 1.) are parsed
    // block-by-block — one block per question — so multi-line code stems, code
    // options written as "A." alone on a line and their continuation lines are
    // never mistaken for extra questions. Files without numbering fall back to
    // the legacy line-by-line scanner below.
    $starts = [];
    foreach ($lines as $i => $ln) {
        if (exam_is_qstart($ln)) $starts[] = $i;
    }
    $out = count($starts) >= 2 ? parse_numbered_exam($lines, $starts) : parse_exam_text_legacy($flat);

    // Answer key block at end: "Answers: 1.B 2.A 3.C"
    if (preg_match('/answers?\s*:\s*(.+)/i', $text, $keyMatch)) {
        $entries = preg_split('/\s+/', $keyMatch[1]);
        foreach ($entries as $e) {
            if (preg_match('/^(\d+)\s*[.):\-]?\s*([A-Za-z])/i', $e, $m)) {
                $idx = (int)$m[1] - 1;
                if (isset($out[$idx])) {
                    $out[$idx]['answer'] = strtoupper($m[2]);
                }
            }
        }
    }

    $finalOut = [];
    foreach ($out as $q) {
        if ($q['qtype'] === 'mcq') {
            $q['answer'] = $q['answer'] !== '' ? strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $q['answer']), 0, 1)) : 'A';
        } elseif ($q['qtype'] === 'truefalse') {
            $q['answer'] = in_array(strtolower($q['answer']), ['false', 'f', 'no'], true) ? 'False' : 'True';
        } else {
            $q['answer'] = $q['answer'] !== '' ? $q['answer'] : '?';
        }
        $q = exam_attach_images($q);
        // Nothing left to show (e.g. an orphan marker with no stem text) —
        // drop it here so the preview count matches what actually imports.
        if (($q['text'] ?? '') === '') continue;
        $finalOut[] = $q;
    }
    return $finalOut;
}

// ---------- shared line classifiers ----------

// A question line starts with "1.", "Q1.", "Question 1.", etc.
// Range headers like "Q18-Q25." introduce a block of items, not a question —
// and data rows like "90-100: Outstanding" are not questions either.
function exam_is_qstart(string $ln): bool {
    if (preg_match('/^\s*(?:Q\s*)?\d+\s*[-–—]\s*\d+/i', $ln)) return false;
    if (preg_match('/^\s*\d+\s*\.\s*\d+/', $ln)) return false; // decimal number
    return (bool)preg_match('/^\s*(?:Q\s*\d+|Question\s*\d+|\d+)\s*[.):\-]\s*\S/i', $ln);
}

function exam_section_header(string $ln): ?string {
    if (preg_match('/multiple\s+choice/i', $ln)) return 'mcq';
    if (preg_match('/true\s+or\s+false|true\s*\/\s*false/i', $ln)) return 'truefalse';
    if (preg_match('/identification/i', $ln)) return 'identification';
    if (preg_match('/arrange|arranging|chronological/i', $ln)) return 'arrangingsteps';
    if (preg_match('/essay/i', $ln)) return 'essay';
    return null;
}

function exam_header_junk(string $ln): bool {
    if (preg_match('/^name\s*:/i', $ln)) return true;
    if (preg_match('/^grade\s+and\s+section/i', $ln)) return true;
    if (preg_match('/^date\s*:/i', $ln)) return true;
    if (preg_match('/^score\s*:/i', $ln)) return true;
    if (preg_match('/^(tle\s*\d+|summative|test|quiz|examination|periodical|quarterly|midterm|final|pretest|posttest)\b/i', $ln)) return true;
    if (preg_match('/^(i{1,3}v?|iv|v?i{0,3})\s*[.)]\s*\S/i', $ln) && strlen($ln) < 120) return true;
    if (preg_match('/^write\s+[ts]\s+if|write\s+s\s+for|choose\s+the\s+letter/i', $ln)) return true;
    if (preg_match('/^for\s+items\s+\d+\s*-\s*\d+\s*\./i', $ln)) return true;
    return false;
}

// "Answer: B" / "Ans: B" / "Correct answer: B" -> "B" ("" when nothing follows).
function exam_answer_of(string $ln): ?string {
    if (preg_match('/^(?:answer|ans|correct\s*answer)\s*(?:key)?\s*[:.\-]\s*(.*)$/i', $ln, $m)) return trim($m[1]);
    return null;
}

function exam_strip_qnum(string $ln): string {
    return trim(preg_replace('/^\s*(Q\s*\d*|Question\s*\d+|\d+)\s*[.):\-]\s*/i', '', $ln));
}

// ---------- picture markers (written by docx_read()) ----------

// Pull every [[IMG:token]] out of one string into $slot (first one wins, the
// rest are dropped) and return the marker-free text.
function exam_img_take(string $s, ?string &$slot): string {
    if (preg_match_all('/\[\[IMG:([A-Za-z0-9_]+)\]\]/', $s, $m)) {
        if ($slot === null) $slot = $m[1][0];
        $s = str_replace($m[0], '', $s);
    }
    return $s;
}

// Move the markers a parser left behind in a question into real image fields:
// markers in the stem become the question image, markers inside a choice become
// that choice's image. Applied to every parsed question, so both the numbered
// block parser and the legacy line scanner are covered without per-branch code.
function exam_attach_images(array $q): array {
    $q['img'] = $q['img'] ?? null;
    foreach (['a', 'b', 'c', 'd'] as $L) {
        $key = 'img_' . $L;
        $q[$key] = $q[$key] ?? null;
        if (($q[$L] ?? null) !== null) $q[$L] = trim(exam_img_take($q[$L], $q[$key]));
    }
    if (($q['text'] ?? null) !== null) $q['text'] = trim(exam_img_take($q['text'], $q['img']));
    return $q;
}

// Inline identification series: "1. Paris 2. Tokyo 3. Rome" (or with ___ blanks).
function exam_inline_ident(string $lnText): array {
    $items = [];
    if (preg_match_all('/(?:_{3,}|\b)\s*(\d+)\s*[.):\-]\s*([A-Za-z0-9][^_]*?)(?=\s+(?:_{3,}|\b\d+\s*[.):\-])|\s{3,}_|$)/u', $lnText, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $txt = trim(preg_replace('/^[_\-\s]+/', '', $m[2]));
            if ($txt !== '') $items[] = ['n' => (int)$m[1], 'text' => $txt];
        }
    }
    return $items;
}

function exam_ident_question(array $it): array {
    return [
        'qtype' => 'identification',
        'text' => $it['text'],
        'steps_data' => null,
        'correct_answer' => '?',
        'points' => 1,
        'a' => null, 'b' => null, 'c' => null, 'd' => null,
        'answer' => '?'
    ];
}

// Decide qtype + default answer once the choices/answer are known.
function exam_finalize(array $q, bool $hasOpts, ?string $curSection, string $typeHint = ''): array {
    if ($hasOpts) {
        $q['qtype'] = 'mcq';
        if ($q['answer'] === '') $q['answer'] = 'A';
    } elseif ($curSection === 'truefalse'
        || preg_match('/true|false/i', $typeHint)
        || preg_match('/^(true|false|t|f)\b/i', $q['answer'])) {
        $q['qtype'] = 'truefalse';
        $q['answer'] = in_array(strtolower($q['answer']), ['false', 'f'], true) ? 'False' : 'True';
    } else {
        // Identification. An empty '?' answer lets the teacher type the
        // correct answer later; any answer found in the file is kept.
        $q['qtype'] = 'identification';
        if ($q['answer'] === '') $q['answer'] = '?';
    }
    return $q;
}

// Block parser for files whose questions are numbered: everything from one
// "Q12." line up to (but not including) the next one belongs to that question.
// Stem lines, multi-line code and multi-line options all stay inside the block.
function parse_numbered_exam(array $lines, array $starts): array {
    $out = [];

    // Section headers ("II. True or False (Q19-Q25)") are recorded with their
    // position; each block takes the last header seen before it starts.
    $sections = [];
    foreach ($lines as $i => $ln) {
        $sec = exam_section_header($ln);
        if ($sec) $sections[$i] = $sec;
    }
    $secKeys = array_keys($sections);

    $starts[] = count($lines); // sentinel: end of the last block
    $lastBlock = count($starts) - 1;

    for ($b = 0; $b < $lastBlock; $b++) {
        $start = $starts[$b];
        $end = $starts[$b + 1];

        $curSection = null;
        foreach ($secKeys as $sk) {
            if ($sk < $start) $curSection = $sections[$sk]; else break;
        }

        $stem = [exam_strip_qnum($lines[$start])];
        $opts = [];
        $cur = null;
        $answer = '';
        $points = null;
        $typeHint = '';
        $stepLines = [];
        $tail = [];           // lines after the answer
        $tailSection = null;  // a section header between this question and the next
        $answered = false;

        for ($i = $start + 1; $i < $end; $i++) {
            $l = $lines[$i];       // original line: keeps code indentation
            $c = ltrim($l);        // classification copy
            if (preg_match('/^points?\s*[:\-]\s*(\d+)/i', $c, $m)) { $points = max(1, (int)$m[1]); continue; }
            $ans = exam_answer_of($c);
            if ($ans !== null) { $answer = $ans; $answered = true; continue; }
            if (preg_match('/^type\s*[:\-]\s*(.+)$/i', $c, $m)) { $typeHint = trim($m[1]); continue; }
            $sec = exam_section_header($c);
            if ($sec) {
                if ($answered) { $tailSection = $sec; continue; }
                break; // the next section starts inside this question's text
            }
            if ($answered) { $tail[] = $c; continue; } // trailing lines after the answer
            if (exam_header_junk($c)) continue;
            if (preg_match('/^step\s*\d+\s*[:.\-]/i', $c)) { $stepLines[] = $l; continue; }
            // Option letter: "A. text", "A) text" or "A." alone (code follows)
            if (preg_match('/^\(?([A-D])[.)]\s*(.*)$/i', $c, $m)
                && in_array(strtolower($m[1]), ['a', 'b', 'c', 'd'], true)) {
                $cur = strtolower($m[1]);
                $val = trim($m[2]);
                if (!isset($opts[$cur])) $opts[$cur] = $val;
                elseif ($val !== '') $opts[$cur] .= "\n" . $val;
                continue;
            }
            if ($cur !== null) { // continuation of the current option (code block)
                $opts[$cur] .= ($opts[$cur] === '' ? '' : "\n") . $l;
                continue;
            }
            $stem[] = $l;
        }

        // Arranging-steps item: "Step 1. ..." lines (or a matching section/type).
        $isArranging = $curSection === 'arrangingsteps' || preg_match('/arrange|chronological/i', $typeHint);
        $steps = [];
        $order = [];
        if ($isArranging || count($stepLines) >= 2) {
            foreach ($stepLines as $sl) {
                $slc = ltrim($sl);
                if (preg_match('/^step\s*(\d+)\s*[:.\-]\s*(.+)$/i', $slc, $sm)) {
                    $steps[] = ['step' => (int)$sm[1], 'text' => trim($sm[2])];
                    $order[] = (string)(int)$sm[1];
                }
            }
        }
        if (count($steps) >= 2) {
            $qtext = trim(implode("\n", $stem));
            $out[] = [
                'qtype' => 'arrangingsteps',
                'text' => $qtext !== '' ? $qtext : 'Arrange the following steps in correct order',
                'steps_data' => json_encode($steps),
                'answer' => implode('-', $order),
                'points' => count($steps),
                'a' => null, 'b' => null, 'c' => null, 'd' => null
            ];
            continue;
        }
        foreach ($stepLines as $sl) $stem[] = $sl; // ordinary item: keep as text
        $qtext = trim(implode("\n", $stem));

        foreach ($opts as $k => $v) if (trim($v) === '') unset($opts[$k]);
        $hasOpts = !empty($opts);

        // Inline identification series ("1. Paris 2. Tokyo 3. Rome"): either in
        // this question's own text or in a section that follows its answer.
        if ($tailSection === 'identification' && count($tail)) {
            foreach (exam_inline_ident(implode("\n", $tail)) as $it) $out[] = exam_ident_question($it);
        } elseif (!$hasOpts && $answer === '' && $curSection === 'identification') {
            $items = exam_inline_ident(implode("\n", array_merge($stem, $tail)));
            if (count($items) >= 2) {
                foreach ($items as $it) $out[] = exam_ident_question($it);
                continue;
            }
        }

        if ($qtext === '' && !$hasOpts && $answer === '') continue; // nothing usable

        $q = [
            'qtype' => 'mcq',
            'text' => $qtext,
            'a' => $opts['a'] ?? null,
            'b' => $opts['b'] ?? null,
            'c' => $opts['c'] ?? null,
            'd' => $opts['d'] ?? null,
            'steps_data' => null,
            'correct_answer' => '',
            'points' => $points ?? 1,
            'answer' => $answer
        ];
        $out[] = exam_finalize($q, $hasOpts, $curSection, $typeHint);
    }
    return $out;
}

// Legacy line-by-line scanner, kept for files that do not number their questions.
function parse_exam_text_legacy(array $lines): array {
    $out = [];
    $curSection = null;

    $LETTERS = ['a', 'b', 'c', 'd'];
    $LIDX = ['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3];

    $stripQ = function(string $ln): string {
        return preg_replace('/^\s*(Q\s*\d*|Question\s*\d+|\d+)\s*[.):\-]\s*/i', '', $ln);
    };
    $stripPrefix = function(string $ln): string {
        return trim(preg_replace('/^[_\-\s]+/', '', $ln));
    };
    $stripQnum = function(string $ln): string {
        return trim(preg_replace('/^\s*\d+\s*[.):\-]\s*/', '', $ln));
    };
    $splitOptionParts = function(string $ln): array {
        return preg_split('/\s+(?=[A-D][.):])/i', $ln);
    };
    $assignOptions = function(array &$q, array $parts) use ($LETTERS, $LIDX) {
        $firstFree = function() use (&$q, $LETTERS) {
            for ($i = 0; $i < 4; $i++) if ($q[$LETTERS[$i]] === null) return $i;
            return -1;
        };
        foreach ($parts as $part) {
            if (preg_match('/^\(?([A-D])[.):]\s*(.+)$/i', $part, $m)) {
                $idx = $LIDX[strtolower($m[1])] ?? null;
                if ($idx !== null && $q[$LETTERS[$idx]] === null) $q[$LETTERS[$idx]] = trim($m[2]);
            } else {
                $idx = $firstFree();
                if ($idx >= 0 && $q[$LETTERS[$idx]] === null) $q[$LETTERS[$idx]] = trim($part);
            }
        }
    };
    $extractSteps = function(array $linesArr): array {
        $steps = [];
        foreach ($linesArr as $ln) {
            if (preg_match('/^step\s*(\d+)\s*[:.\-]\s*(.+)$/i', $ln, $s)) {
                $steps[] = ['n' => (int)$s[1], 'text' => trim($s[2])];
            }
        }
        return $steps;
    };
    $extractInlineIdent = function(string $lnText): array {
        $items = [];
        if (preg_match_all('/(?:_{3,}|\b)\s*(\d+)\s*[.):\-]\s*([A-Za-z0-9][^_]*?)(?=\s+(?:_{3,}|\b\d+\s*[.):\-])|\s{3,}_|$)/u', $lnText, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $txt = trim(preg_replace('/^[_\-\s]+/', '', $m[2]));
                if ($txt !== '') $items[] = ['n' => (int)$m[1], 'text' => $txt];
            }
        }
        return $items;
    };

    for ($i = 0; $i < count($lines); $i++) {
        $ln = $lines[$i];
        $sec = exam_section_header($ln);
        if ($sec) { $curSection = $sec; continue; }
        if (exam_header_junk($ln)) continue;

        // 1. Arranging Steps
        if (preg_match('/^step\s*\d+\s*[:.\-]/i', $ln) || $curSection === 'arrangingsteps') {
            if (preg_match('/^step\s*\d+\s*[:.\-]/i', $ln)) {
                $stepLines = [$ln];
                while ($i + 1 < count($lines) && preg_match('/^step\s*\d+\s*[:.\-]/i', $lines[$i + 1])) {
                    $i++;
                    $stepLines[] = $lines[$i];
                }
                $stepObjs = $extractSteps($stepLines);
                if (!empty($stepObjs)) {
                    $order = [];
                    $stepsData = [];
                    foreach ($stepObjs as $so) {
                        $order[] = (string)$so['n'];
                        $stepsData[] = ['step' => $so['n'], 'text' => $so['text']];
                    }
                    $out[] = [
                        'qtype' => 'arrangingsteps',
                        'text' => 'Arrange the following steps in correct order',
                        'steps_data' => json_encode($stepsData),
                        'answer' => implode('-', $order),
                        'points' => count($stepObjs),
                        'a' => null, 'b' => null, 'c' => null, 'd' => null
                    ];
                    continue;
                }
            } elseif (preg_match('/^[_\-\s]{3,}/', $ln) && $curSection === 'arrangingsteps') {
                $stepLines = [];
                $j = $i;
                while ($j < count($lines) && preg_match('/^[_\-\s]{3,}/', $lines[$j]) && !preg_match('/^[_\-\s]{3,}\s*\d+\s*[.):\-]/', $lines[$j])) {
                    $stepLines[] = $lines[$j];
                    $j++;
                }
                if (count($stepLines) >= 2) {
                    $stepsData = [];
                    $order = [];
                    foreach ($stepLines as $idx => $sl) {
                        $stepNum = $idx + 1;
                        $stepsData[] = ['step' => $stepNum, 'text' => $stripPrefix($sl)];
                        $order[] = (string)$stepNum;
                    }
                    $out[] = [
                        'qtype' => 'arrangingsteps',
                        'text' => 'Arrange the following steps in correct order',
                        'steps_data' => json_encode($stepsData),
                        'answer' => implode('-', $order),
                        'points' => count($stepsData),
                        'a' => null, 'b' => null, 'c' => null, 'd' => null
                    ];
                    $i = $j - 1;
                    continue;
                }
            }
        }

        // 2. Identification: inline multi-item
        if ($curSection === 'identification' && (strpos($ln, '___') !== false || preg_match('/\d+\s*[.):\-]/', $ln))) {
            $items = $extractInlineIdent($ln);
            if (!empty($items)) {
                foreach ($items as $it) {
                    $out[] = [
                        'qtype' => 'identification',
                        'text' => $it['text'],
                        'steps_data' => null,
                        'correct_answer' => '?',
                        'points' => 1,
                        'a' => null, 'b' => null, 'c' => null, 'd' => null,
                        'answer' => '?'
                    ];
                }
                continue;
            }
        }

        // 3. Standard numbered question (MCQ, True/False, or Identification)
        if (exam_is_qstart($ln)) {
            // Lines like "Q5. Arrange the following steps..." only introduce an
            // Arranging-Steps item — skip them and let the Step N. lines below
            // build the question (otherwise a duplicate junk question is made).
            $nxt = $lines[$i + 1] ?? '';
            if (exam_section_header($nxt) === 'arrangingsteps' || preg_match('/^step\s*\d+\s*[:.\-]/i', $nxt)) {
                continue;
            }
            $cleanedLine = $stripPrefix($ln);
            $qtext = $stripQ($cleanedLine);
            $qlines = [$qtext];
            
            $lookahead = [];
            $idx = $i;
            while ($idx + 1 < count($lines) && !exam_is_qstart($lines[$idx + 1]) && !exam_section_header($lines[$idx + 1])) {
                $idx++;
                $lookahead[] = $lines[$idx];
            }

            $q = [
                'qtype' => 'mcq',
                'text' => $qtext,
                'a' => null, 'b' => null, 'c' => null, 'd' => null,
                'steps_data' => null,
                'correct_answer' => '',
                'points' => 1,
                'answer' => ''
            ];

            $hasOpts = false;
            $curOpt = null;
            foreach ($lookahead as $la) {
                // A picture on its own line: keep it with the choice it follows
                // (or with the stem) so exam_attach_images can turn it into an
                // image instead of letting it vanish between the lines.
                $mk = null;
                $laText = exam_img_take($la, $mk);
                if ($mk !== null && trim($laText) === '') {
                    if ($curOpt !== null && ($q[$curOpt] ?? null) !== null) $q[$curOpt] .= "\n" . $la;
                    else $q['text'] .= "\n" . $la;
                    $i++; // consume line
                    continue;
                }
                if (preg_match('/^[A-D][.):]/i', $la)) {
                    $curOpt = strtolower($la[0]);
                    $parts = $splitOptionParts($la);
                    $assignOptions($q, $parts);
                    $hasOpts = true;
                    $i++; // consume line
                } elseif (preg_match('/^(answer|ans|correct\s*answer)\s*(?:key)?\s*[:.\-]\s*(.+)$/i', $la, $am)) {
                    $q['answer'] = trim($am[2]);
                    $i++; // consume line
                }
            }

            $q = exam_finalize($q, $hasOpts, $curSection);
            $out[] = $q;
            continue;
        }

        // 4. Word auto-numbered questions: the numbering lives in Word's list
        // formatting, so the text has no "1." / "Q1." prefix. A plain line only
        // counts as a question when choices or an Answer line follow it.
        if (!preg_match('/^(answer|ans|correct\s*answer)\s*(?:key)?\s*[:.\-]/i', $ln)
            && !preg_match('/^points?\s*[:\-]/i', $ln)) {
            $group = [$ln];
            $idx = $i;
            while ($idx + 1 < count($lines)
                   && !exam_is_qstart($lines[$idx + 1])
                   && !exam_section_header($lines[$idx + 1])
                   && !preg_match('/^step\s*\d+\s*[:.\-]/i', $lines[$idx + 1])) {
                $idx++;
                $group[] = $lines[$idx];
            }
            $textParts = [];
            $hasOpts = false;
            $answer = '';
            $lastConsumed = $i;
            foreach ($group as $gi => $gl) {
                if (preg_match('/^(answer|ans|correct\s*answer)\s*(?:key)?\s*[:.\-]\s*(.+)$/i', $gl, $am)) {
                    $answer = trim($am[2]);
                    $lastConsumed = $i + $gi;
                    break; // the answer line completes the question
                }
                if (preg_match('/^[A-D][.):]/i', $gl)) {
                    $hasOpts = true;
                    $lastConsumed = $i + $gi;
                    continue;
                }
                // A picture on its own line stays with this question even after
                // the choices: without this it would break the block and steal
                // this question's Answer line.
                $mk = null;
                $glText = exam_img_take($gl, $mk);
                if ($mk !== null && trim($glText) === '') {
                    $textParts[] = $gl;
                    $lastConsumed = $i + $gi;
                    continue;
                }
                if ($hasOpts) break; // a bare line after choices = next question
                $textParts[] = $gl;  // wrapped text (soft line break) joins in
                $lastConsumed = $i + $gi;
            }
            if ($hasOpts || $answer !== '') {
                $q = [
                    'qtype' => 'mcq',
                    'text' => trim(implode(' ', $textParts)),
                    'a' => null, 'b' => null, 'c' => null, 'd' => null,
                    'steps_data' => null,
                    'correct_answer' => '',
                    'points' => 1,
                    'answer' => $answer
                ];
                if ($hasOpts) {
                    foreach ($group as $gl) {
                        if (preg_match('/^[A-D][.):]/i', $gl)) $assignOptions($q, $splitOptionParts($gl));
                    }
                }
                $q = exam_finalize($q, $hasOpts, $curSection);
                $i = $lastConsumed;
                $out[] = $q;
                continue;
            }
        }

        // Answer: B (standalone)
        $ansMatch = [];
        if (preg_match('/^(answer|ans|correct\s*answer)\s*(?:key)?\s*[:.\-]\s*(.+)$/i', $ln, $ansMatch)) {
            $ans = trim($ansMatch[2]);
            if (!empty($out)) {
                $last = &$out[count($out) - 1];
                $last['answer'] = $ans;
                if ($last['qtype'] === 'mcq') {
                    $clean = preg_replace('/[^A-Za-z]/', '', $ans);
                    $last['answer'] = strtoupper(substr($clean, 0, 1));
                } elseif ($last['qtype'] === 'truefalse') {
                    $last['answer'] = in_array(strtolower($ans), ['false', 'f'], true) ? 'False' : 'True';
                }
            }
            continue;
        }

        // Points: 2
        $ptsMatch = [];
        if (preg_match('/^points?\s*[:\-]\s*(\d+)/i', $ln, $ptsMatch)) {
            if (!empty($out)) {
                $out[count($out) - 1]['points'] = max(1, (int)$ptsMatch[1]);
            }
            continue;
        }
    }

    return $out;
}
// Preview payload: the parsed questions travel through a hidden field between
// the "check" step and the "import" step, so nothing is written to the database
// until the teacher has seen and confirmed the parsed questions.
function import_encode_payload(array $qs): string {
    return base64_encode(json_encode($qs, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

function import_decode_payload(string $payload): array {
    $raw = base64_decode(trim($payload), true);
    if ($raw === false) return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) return [];
    $opt = function ($v) { return ($v === null || $v === '') ? null : (string)$v; };
    // picture tokens are short identifiers (img1, img2, ...); anything else is
    // dropped so a hand-edited payload can never inject arbitrary column data
    $tok = function ($v) {
        $v = (string)$v;
        return ($v !== '' && preg_match('/^[A-Za-z0-9_]{1,64}$/', $v)) ? $v : null;
    };
    $out = [];
    foreach ($data as $q) {
        if (!is_array($q)) continue;
        $text = trim((string)($q['text'] ?? ''));
        if ($text === '') continue;
        $qtype = (string)($q['qtype'] ?? 'mcq');
        if (!in_array($qtype, ['mcq', 'truefalse', 'identification', 'essay', 'arrangingsteps'], true)) $qtype = 'mcq';
        $out[] = [
            'qtype' => $qtype,
            'text' => $text,
            'a' => $opt($q['a'] ?? null),
            'b' => $opt($q['b'] ?? null),
            'c' => $opt($q['c'] ?? null),
            'd' => $opt($q['d'] ?? null),
            'steps_data' => isset($q['steps_data']) && $q['steps_data'] !== '' ? (string)$q['steps_data'] : null,
            'answer' => (string)($q['answer'] ?? ''),
            'points' => max(1, (int)($q['points'] ?? 1)),
            'img' => $tok($q['img'] ?? null),
            'img_a' => $tok($q['img_a'] ?? null),
            'img_b' => $tok($q['img_b'] ?? null),
            'img_c' => $tok($q['img_c'] ?? null),
            'img_d' => $tok($q['img_d'] ?? null),
        ];
    }
    return $out;
}

$imported = 0; $error = ''; $preview = null; $payload = '';
$batch = ''; $staged = []; $imgSkipped = 0; $imgFailed = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        // Step 2: the teacher confirmed the preview — now insert.
        if (isset($_POST['confirm'])) {
            $qs = import_decode_payload($_POST['payload'] ?? '');
            if (!$qs) throw new RuntimeException('Nothing to import — please upload the file again.');
            // Resolve the payload's picture tokens against the pictures staged
            // for this preview (they were compressed when the file was parsed).
            $batch = preg_replace('/[^a-f0-9]/', '', (string)($_POST['batch'] ?? ''));
            $imgs = [];
            if ($batch !== '') {
                $st = db()->prepare('SELECT token, data_uri FROM exam_import_images WHERE batch_id=? AND user_id=?');
                $st->execute([$batch, $user['id']]);
                foreach ($st->fetchAll() as $r) $imgs[$r['token']] = $r['data_uri'];
            }
            $resolvePic = function ($tok) use ($imgs): ?string {
                $tok = (string)$tok;
                return ($tok !== '' && isset($imgs[$tok])) ? $imgs[$tok] : null;
            };
            $st = db()->prepare('SELECT COALESCE(MAX(sort_order),0) m FROM questions WHERE exam_id=?');
            $st->execute([$exam_id]); $n = (int)$st->fetch()['m'];
            $ins = db()->prepare('INSERT INTO questions (exam_id, question_text, qtype, option_a, option_b, option_c, option_d, steps_data, correct_answer, points, sort_order, question_image, option_a_image, option_b_image, option_c_image, option_d_image) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($qs as $q) {
                $n++;
                $ins->execute([
                    $exam_id, $q['text'], $q['qtype'],
                    $q['a'] ?? null, $q['b'] ?? null, $q['c'] ?? null, $q['d'] ?? null,
                    $q['steps_data'] ?? null, $q['answer'], $q['points'], $n,
                    $resolvePic($q['img'] ?? null),
                    $resolvePic($q['img_a'] ?? null), $resolvePic($q['img_b'] ?? null),
                    $resolvePic($q['img_c'] ?? null), $resolvePic($q['img_d'] ?? null),
                ]);
                $imported++;
            }
            // Staged pictures are single-use: clear them once imported.
            if ($batch !== '') {
                $st = db()->prepare('DELETE FROM exam_import_images WHERE batch_id=? AND user_id=?');
                $st->execute([$batch, $user['id']]);
            }
            // Importing only appends questions, but re-score anyway so any
            // attempt that had no answers recorded (or stale totals) catches up.
            $regraded = regrade_exam_attempts($exam_id);
            set_flash("Imported $imported question(s) into '{$exam['title']}'." . ($regraded ? " Scores recalculated for $regraded submitted attempt(s)." : ''));
            header("Location: teacher_questions.php?exam_id=$exam_id"); exit;
        }

        // Step 1: parse the file and show a preview (nothing saved yet).
        if (empty($_FILES['examfile']) || $_FILES['examfile']['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Please choose a .docx or .txt file.');
        }
        $ext = strtolower(pathinfo($_FILES['examfile']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['docx', 'txt'], true)) throw new RuntimeException('Only .docx or .txt files are accepted.');
        if ($ext === 'docx') {
            $doc = docx_read($_FILES['examfile']['tmp_name']);
            $raw = $doc['text'];
            $images = $doc['images'];
        } else {
            $raw = (string)file_get_contents($_FILES['examfile']['tmp_name']);
            $images = [];
        }

        // More pictures than one file may carry: drop the extras (markers and
        // all) so the preview can report exactly how many were left out.
        if (count($images) > QIMG_IMPORT_MAX) {
            $keep = array_slice($images, 0, QIMG_IMPORT_MAX, true);
            $imgSkipped = count($images) - count($keep);
            foreach (array_diff_key($images, $keep) as $tok => $unused) {
                $raw = str_replace('[[IMG:' . $tok . ']]', '', $raw);
            }
            $images = $keep;
        }

        // Compress + stage the pictures BEFORE parsing, so a marker whose
        // picture cannot be read disappears from the text up front.
        $batch = bin2hex(random_bytes(16));
        foreach ($images as $tok => $bytes) {
            [$uri] = qimg_normalise($bytes);
            if ($uri === null) {
                $imgFailed++;
                $raw = str_replace('[[IMG:' . $tok . ']]', '', $raw);
            } else {
                $staged[$tok] = $uri;
            }
        }

        $qs = parse_exam_text($raw);
        if (!$qs) {
            $snippet = trim(preg_replace('/\s+/', ' ', substr($raw, 0, 300)));
            throw new RuntimeException('No valid questions found. Follow the sample format below (need "Answer:" line per question). Text read from your file starts with: "' . $snippet . '"');
        }

        // Park the pictures in the DB so the hidden preview payload only has to
        // carry short tokens. One active preview per teacher: uploading again
        // clears whatever an earlier, abandoned preview left behind.
        $st = db()->prepare('DELETE FROM exam_import_images WHERE user_id=?');
        $st->execute([$user['id']]);
        if ($staged) {
            $st = db()->prepare('INSERT INTO exam_import_images (batch_id, user_id, token, data_uri) VALUES (?, ?, ?, ?)');
            foreach ($staged as $tok => $uri) $st->execute([$batch, $user['id'], $tok, $uri]);
        }

        $preview = $qs;
        $payload = import_encode_payload($qs);
    } catch (Throwable $ex) { $error = $ex->getMessage(); }
}

// Token -> staged data URI, for rendering the preview.
$pict = function ($tok) use ($staged): ?string {
    $tok = (string)$tok;
    return ($tok !== '' && isset($staged[$tok])) ? $staged[$tok] : null;
};

$title = 'Import from Word';
include __DIR__ . '/includes/header.php';
?>
<?php if ($preview !== null): ?>
<div class="card">
  <p class="hint">Exam: <b><?= e($exam['title']) ?></b> · <b><?= count($preview) ?></b> question(s) read from your file<?php if ($staged): ?> · <b><?= count($staged) ?></b> picture(s) attached<?php endif; ?>. Review them below — <b>nothing has been saved yet</b>.</p>
  <?php if ($imgSkipped > 0 || $imgFailed > 0): ?>
  <p style="color:#92400e;background:#fef3c7;border:1px solid #fcd34d;padding:8px 12px;border-radius:8px">
    ⚠ <b><?= $imgSkipped + $imgFailed ?> picture(s) were left out</b> — one Word file may carry at most <?= QIMG_IMPORT_MAX ?> images<?php if ($imgFailed > 0): ?>, and <?= $imgFailed ?> could not be read<?php endif; ?>. The affected questions are imported without their picture.
  </p>
  <?php endif; ?>
  <?php if ($error): ?><p style="color:#b91c1c"><b><?= e($error) ?></b></p><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="payload" value="<?= e($payload) ?>">
    <input type="hidden" name="batch" value="<?= e($batch) ?>">
    <div class="btnrow"><button class="btn" type="submit" name="confirm" value="1">Import <?= count($preview) ?> question(s)</button>
    <a class="btn ghost" href="teacher_questions.php?exam_id=<?= $exam_id ?>">Cancel</a></div>
  </form>
</div>
<div class="card">
  <h3 style="margin-top:0">Preview — <?= count($preview) ?> question(s)</h3>
  <?php $i = 1; foreach ($preview as $q): ?>
  <div class="q">
    <h3><?= $i++ ?>. <?= ebr($q['text']) ?> <small class="hint">[<?= e($q['qtype']) ?> · <?= (int)$q['points'] ?> pt(s)]</small></h3>
    <?= qimg_html($pict($q['img'] ?? null), 'Question illustration') ?>
    <?php if ($q['qtype'] === 'mcq'): ?>
      <?php foreach (['a', 'b', 'c', 'd'] as $L):
        $ov = $q[$L];
        $oimg = $pict($q['img_' . $L] ?? null);
        if (($ov === null || $ov === '') && $oimg === null) continue; ?>
      <div class="hint"><?= strtoupper($L) ?>. <?= ($ov !== null && $ov !== '') ? ebr($ov) : '' ?><?= qimg_html($oimg, 'Option ' . strtoupper($L), 'opt-img') ?></div>
      <?php endforeach; ?>
    <?php elseif ($q['qtype'] === 'truefalse'): ?>
      <div class="hint">True / False</div>
    <?php elseif ($q['qtype'] === 'arrangingsteps'):
      $steps = json_decode($q['steps_data'] ?? '[]', true);
      if (!is_array($steps)) $steps = []; ?>
      <div class="hint">Steps: <?php foreach ($steps as $s) echo e($s['text'] ?? '') . ' · '; ?></div>
    <?php endif; ?>
    <div class="hint">Answer: <b><?= e($q['answer']) ?></b></div>
  </div>
  <?php endforeach; ?>
</div>
<div class="card">
  <h3 style="margin-top:0">Upload a different file</h3>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label>Word / text file</label>
    <input type="file" name="examfile" accept=".docx,.txt" required>
    <div class="btnrow"><button class="btn" type="submit">Parse another file</button></div>
  </form>
</div>
<?php else: ?>
<div class="card">
  <p class="hint">Exam: <b><?= e($exam['title']) ?></b> · Upload a Word <code class="inline">.docx</code> (or plain <code class="inline">.txt</code>) file. Blank line separates questions. Pictures inside the <code class="inline">.docx</code> are imported with their question too (up to 30 per file). You will see a preview before anything is saved.</p>
  <?php if ($error): ?><p style="color:#b91c1c"><b><?= e($error) ?></b></p><?php endif; ?>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label>Word / text file</label>
    <input type="file" name="examfile" accept=".docx,.txt" required>
    <div class="btnrow"><button class="btn" type="submit">Parse &amp; preview</button>
    <a class="btn ghost" href="teacher_questions.php?exam_id=<?= $exam_id ?>">Back</a></div>
  </form>
</div>
<?php endif; ?>
<div class="card">
  <h3 style="margin-top:0">Required file format</h3>
  <pre class="sample">Q1. What is the capital of the Philippines?
A. Cebu
B. Manila
C. Davao
D. Baguio
Answer: B
Points: 1

Q2. The Earth is flat.
Type: True/False
Answer: False
Points: 1

Q3. Who is the national hero of the Philippines?
Answer: Jose Rizal
Points: 2

Q4. Arrange the following steps in the correct order.
Type: Arranging Steps
Step 1. Open the box
Step 2. Remove the manual
Step 3. Plug in the power cord</pre>
  <p class="hint">Tips: one question per block, blank line between (also works without blank lines if each question starts with Q1., 1., etc.). Options as <code class="inline">A. ...</code> (also <code class="inline">A) ...</code>; several options on one line are split automatically). Answer line as <code class="inline">Answer: B</code> (also <code class="inline">Ans:</code> / <code class="inline">Correct answer:</code> / <code class="inline">Answer Key:</code>) / <code class="inline">True</code> / text. Word auto-numbered lists work too. <b>Arranging steps</b>: add <code class="inline">Type: Arranging Steps</code> and list the steps <b>in the correct order</b> as <code class="inline">Step 1. ...</code> (plain numbered lines like <code class="inline">1. ...</code> also work; a range header like <code class="inline">Q18-Q25.</code> is fine) — the system shuffles them for students, and the item is worth one point per step (partial credit per correctly placed step). Save as <code class="inline">.docx</code> then upload. If it fails, the error shows the text read from your file — compare it with the format above.</p>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
