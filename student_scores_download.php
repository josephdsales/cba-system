<?php
// Student download: all submitted assessment results as a real PDF file
// (summary table mirroring student_scores.php) — no print dialog.
// Correct answers are NEVER included (not queried, not in the file).
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
ensure_per_student_retake();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
require __DIR__ . '/includes/pdf.php';
$user = require_role('student');

// Same rows and ordering as student_scores.php
$st = db()->prepare("SELECT a.*, e.title, e.passing_percent FROM attempts a
    JOIN exams e ON e.id=a.exam_id
    WHERE a.student_id=? AND a.submitted_at IS NOT NULL ORDER BY a.submitted_at DESC");
$st->execute([$user['id']]);
$rows = $st->fetchAll();

$pdf = new MiniPDF();
$pdf->setFooter('DONA JUANA CHIOCO NATIONAL HIGH SCHOOL - Computer-based Assessment - JDS');
$pdf->addLine($user['fullname'], 16, true);
$pdf->addLine('My Scores - Summary of All Results', 11);
$pdf->addLine('Generated: ' . date('m-d-Y H:i:s'), 11);
$pdf->blank();

if ($rows) {
    $passed = 0; $failed = 0; $forChecking = 0; $hasRemedial = false;
    $pcts = [];
    foreach ($rows as $r) {
        $pcts[] = (float)$r['percentage'];
        if (!empty($r['needs_grading'])) $forChecking++;
        elseif ((float)$r['percentage'] >= (float)$r['passing_percent']) $passed++;
        else $failed++;
        if (!empty($r['is_remedial'])) $hasRemedial = true;
    }
    $pdf->addLine('Assessments taken: ' . count($rows));
    $pdf->addLine('Average: ' . round(array_sum($pcts) / count($pcts), 2) . '%');
    $pdf->addLine('Passed: ' . $passed . ' | Failed: ' . $failed . ' | For checking: ' . $forChecking);
    $pdf->blank();

    $trows = [];
    foreach ($rows as $r) {
        $result = !empty($r['needs_grading']) ? 'FOR CHECKING'
            : ((float)$r['percentage'] >= (float)$r['passing_percent'] ? 'PASSED' : 'FAILED');
        if (!empty($r['is_remedial'])) $result .= ' (REM)';
        $trows[] = [
            $r['title'],
            $r['score'] . '/' . $r['total'],
            $r['percentage'] . '%',
            $result,
            date('m-d-Y H:i:s', strtotime($r['submitted_at'])),
        ];
    }
    $pdf->table(['Exam', 'Score', '%', 'Result', 'Date'],
        [165, 52, 38, 78, 112], $trows, 9);
    if ($hasRemedial) {
        $pdf->blank();
        $pdf->addLine('REM = remedial result (score capped at passing percent).', 9);
    }
} else {
    $pdf->addLine('No scores yet.');
}

$bin = $pdf->render();
$fname = 'My-Scores-' . date('Y-m-d') . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Content-Length: ' . strlen($bin));
header('Cache-Control: private, must-revalidate');
echo $bin;
exit;
