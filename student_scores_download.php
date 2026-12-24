<?php
// Student download: all submitted assessment results as a real PDF file —
// a faithful replica of the student_scores.php page: green topbar header,
// colored result badges, muted two-line footer (site palette from assets/style.css).
// Correct answers are NEVER included (not queried, not in the file).
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
ensure_per_student_retake();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
require __DIR__ . '/includes/pdf.php';
ensure_subjects();
$user = require_role('student');

// Same rows, same ordering and the SAME subject filter as student_scores.php,
// so the PDF holds exactly what the page showed (0 = all, -1 = Unspecified).
$subFilter = (int)($_GET['subject_id'] ?? 0);
$subSql = '';
$subParams = [];
if ($subFilter === -1) {
    $subSql = ' AND e.subject_id IS NULL';
} elseif ($subFilter > 0) {
    $subSql = ' AND e.subject_id=?';
    $subParams[] = $subFilter;
}
$st = db()->prepare("SELECT a.*, e.title, e.passing_percent, sub.name AS subject_name FROM attempts a
    JOIN exams e ON e.id=a.exam_id LEFT JOIN subjects sub ON sub.id=e.subject_id
    WHERE a.student_id=? AND a.submitted_at IS NOT NULL" . $subSql . " ORDER BY a.submitted_at DESC");
$st->execute(array_merge([$user['id']], $subParams));
$rows = $st->fetchAll();

// Site palette (assets/style.css) so the PDF matches the page
$ink     = [0.102, 0.137, 0.196];  // --ink       #1a2332
$muted   = [0.400, 0.439, 0.522];  // --muted     #667085
$line    = [0.894, 0.906, 0.929];  // --line      #e4e7ec
$barBg   = [0.078, 0.325, 0.176];  // .topbar     #14532d
$navC    = [0.863, 0.953, 0.898];  // .nav a      #dcf3e5
$roleC   = [0.663, 0.875, 0.753];  // .hello small #a9dfc0
$okBg    = [0.863, 0.988, 0.906];  // .b-published bg #dcfce7
$okTx    = [0.086, 0.396, 0.204];  // .b-published fg #166534
$badBg   = [0.996, 0.886, 0.886];  // .b-closed   bg  #fee2e2
$badTx   = [0.600, 0.106, 0.106];  // .b-closed   fg  #991b1b
$draftBg = [0.996, 0.953, 0.780];  // .b-draft    bg  #fef3c7
$draftTx = [0.573, 0.251, 0.055];  // .b-draft    fg  #92400e

$pdf = new MiniPDF();
// Topbar replica: dark-green bar on every page — brand left,
// identity + nav right (page colors: white / #a9dfc0 / #dcf3e5)
$pdf->setHeader(
    [['text' => 'Computer-Based Assessment', 'color' => [1, 1, 1], 'bold' => true, 'size' => 10]],
    [
        ['text' => $user['fullname'], 'color' => [1, 1, 1], 'size' => 9],
        ['text' => ' (student)', 'color' => $roleC, 'size' => 9],
        ['text' => '   Home   Exams   My Scores   Password   Logout', 'color' => $navC, 'size' => 9],
    ],
    $barBg, 28
);
// Site footer replica: centered, muted gray, school name bold (includes/footer.php)
$pdf->setFooter("DOÑA JUANA CHIOCO NATIONAL HIGH SCHOOL\nComputer-based Assessment - JDS", true, $muted);
$pdf->addLine('My Scores', 16, true, 0, $ink); // page <h1>
$pdf->blank();

if ($rows) {
    $trows = [];
    foreach ($rows as $r) {
        // Same result wording + badge colors as the page's Result column
        if (!empty($r['needs_grading'])) {
            $result = 'FOR CHECKING'; $bg = $draftBg; $tx = $draftTx;
        } elseif ((float)$r['percentage'] >= (float)$r['passing_percent']) {
            $result = 'PASSED'; $bg = $okBg; $tx = $okTx;
        } else {
            $result = 'FAILED'; $bg = $badBg; $tx = $badTx;
        }
        // Remedial badge (page: b-draft) sits beside PASSED/FAILED —
        // skipped for FOR CHECKING rows so the two runs fit the cell.
        $runs = [[$result, $tx]];
        if (!empty($r['is_remedial']) && $result !== 'FOR CHECKING') $runs[] = [' REMEDIAL', $draftTx];
        $trows[] = [
            ['text' => $r['title'], 'color' => $ink],
            ['text' => (string)($r['subject_name'] ?? 'Unspecified'), 'color' => $ink],
            ['text' => $r['score'] . '/' . $r['total'], 'color' => $ink],  // page-exact: "32.00/50.00"
            ['text' => $r['percentage'] . '%', 'color' => $ink],           // page-exact: "64.00%"
            ['fill' => $bg, 'runs' => $runs],
            ['text' => (string)$r['submitted_at'], 'color' => $ink],       // page-exact DB timestamp
        ];
    }
    // Header row styled like the page's th (muted, no fill, not bold);
    // borders like --line #e4e7ec. Widths sized for page-exact values —
    // longest cells: "PASSED REMEDIAL" (~87pt drawn, no clipping in PDF),
    // "32.00/50.00" and "100.00%" fit, "100.00/100.00" fits, the DATE column
    // holds a 19-char timestamp exactly (a 26-char one keeps the seconds and
    // ellipsises only the microseconds). Sum = 495 = the printable width.
    $pdf->table(['EXAM', 'SUBJECT', 'SCORE', '%', 'RESULT', 'DATE'],
        [120, 61, 68, 44, 92, 110], $trows, 9,
        ['border' => $line, 'headerFill' => null, 'headerColor' => $muted, 'headerBold' => false]);
} else {
    $pdf->addLine('No scores yet.', 11, false, 0, $ink);
}

$bin = $pdf->render();
$fname = 'My-Scores-' . date('Y-m-d') . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Content-Length: ' . strlen($bin));
header('Cache-Control: private, must-revalidate');
echo $bin;
exit;
