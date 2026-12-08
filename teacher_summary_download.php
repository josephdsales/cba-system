<?php
// Teacher download: exam summary as a real PDF file
// (title, stats, student list with scores) — no print dialog.
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
require __DIR__ . '/includes/pdf.php';
$user = require_role('teacher');

$exam_id = (int)($_GET['exam_id'] ?? 0);
$st = db()->prepare('SELECT * FROM exams WHERE id=? AND teacher_id=?');
$st->execute([$exam_id, $user['id']]);
$exam = $st->fetch();
if (!$exam) { http_response_code(404); exit('Exam not found.'); }

$st = db()->prepare("SELECT a.*, u.fullname, u.lastname, u.firstname, u.gender, s.name AS section_name
    FROM attempts a
    JOIN users u ON u.id=a.student_id
    LEFT JOIN sections s ON s.id=u.section_id
    JOIN (
        SELECT bt.id AS best_id
        FROM attempts bt
        WHERE bt.exam_id=? AND bt.submitted_at IS NOT NULL
          AND NOT EXISTS (
            SELECT 1 FROM attempts b2
            WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
              AND b2.submitted_at IS NOT NULL
              AND (b2.percentage > bt.percentage
                OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
          )
    ) best ON best.best_id=a.id
    WHERE a.exam_id=? AND a.submitted_at IS NOT NULL");
$st->execute([$exam_id, $exam_id]);
$rows = $st->fetchAll();

// Sort in PHP (not SQL) so ordering is case-insensitive —
// ALL CAPS / lowercase names would otherwise group separately
// depending on the database collation.
$gorder = ['Male' => 0, 'Female' => 1];
usort($rows, function ($a, $b) use ($gorder) {
    $ga = $gorder[$a['gender'] ?? ''] ?? 2;
    $gb = $gorder[$b['gender'] ?? ''] ?? 2;
    if ($ga !== $gb) return $ga <=> $gb;
    $an = (($a['lastname'] ?? '') !== '' ? $a['lastname'] . ' ' . $a['firstname'] : $a['fullname']);
    $bn = (($b['lastname'] ?? '') !== '' ? $b['lastname'] . ' ' . $b['firstname'] : $b['fullname']);
    $c = strnatcasecmp($an, $bn);
    if ($c === 0) $c = strnatcasecmp($a['fullname'] ?? '', $b['fullname'] ?? '');
    return $c;
});

$pdf = new MiniPDF();
$pdf->setFooter('DONA JUANA CHIOCO NATIONAL HIGH SCHOOL - Computer-based Assessment - JDS');
$pdf->addLine($exam['title'], 16, true);
$pdf->addLine('Summary of scores', 11);
$pdf->addLine('Generated: ' . date('m-d-Y H:i:s'), 11);
$pdf->blank();

if ($rows) {
    $perc = array_column($rows, 'percentage');
    $hi = (float)max($perc); $lo = (float)min($perc);
    $topNames = [];
    $lowNames = [];
    foreach ($rows as $r) {
        if ((float)$r['percentage'] == $hi) $topNames[] = $r['fullname'];
        if ((float)$r['percentage'] == $lo) $lowNames[] = $r['fullname'];
    }
    $pdf->addLine('Takers: ' . count($rows));
    $pdf->addLine('Average: ' . round(array_sum($perc) / count($perc), 2) . '%');
    $pdf->addLine('Highest: ' . $hi . '% (' . implode(', ', $topNames) . ')');
    $pdf->addLine('Lowest: ' . $lo . '% (' . implode(', ', $lowNames) . ')');
    $total = (float)$rows[0]['total'];
    $cut = round($total * 0.6, 2);
    $grp = function ($list) use ($cut, $total) {
        $reach = 0; $sum = 0;
        foreach ($list as $r) { $sum += (float)$r['score']; if ((float)$r['score'] >= $cut) $reach++; }
        $n = count($list);
        return ['n' => $n, 'reach' => $reach, 'mps' => ($n > 0 && $total > 0) ? round($sum / $n / $total * 100, 2) : null];
    };
    $male = array_values(array_filter($rows, function ($r) { return ($r['gender'] ?? '') === 'Male'; }));
    $female = array_values(array_filter($rows, function ($r) { return ($r['gender'] ?? '') === 'Female'; }));
    $gAll = $grp($rows); $gM = $grp($male); $gF = $grp($female);
    $pdf->addLine('MPL (60% of ' . $total . '): at least ' . $cut . ' pts');
    $pdf->addLine('   Male: ' . $gM['reach'] . '/' . $gM['n'] . ' reached | Female: ' . $gF['reach'] . '/' . $gF['n'] . ' reached | All: ' . $gAll['reach'] . '/' . $gAll['n'] . ' reached');
    $pdf->addLine('MPS - Male: ' . ($gM['mps'] === null ? '-' : $gM['mps'] . '%') . ' | Female: ' . ($gF['mps'] === null ? '-' : $gF['mps'] . '%') . ' | All: ' . $gAll['mps'] . '%');
    $pdf->blank();
    // Gender domain is Male/Female only: list just these two groups —
    // students without a gender are not listed.
    $groups = ['Male' => [], 'Female' => []];
    foreach ($rows as $r) {
        if (in_array($r['gender'] ?? '', ['Male', 'Female'], true)) $groups[$r['gender']][] = $r;
    }
    $i = 1;
    foreach (['Male' => 'MALE', 'Female' => 'FEMALE'] as $g => $label) {
        if (empty($groups[$g])) continue;
        $pdf->addLine($label, 11, true, 2);
        $trows = [];
        foreach ($groups[$g] as $r) {
            $trows[] = [$i++, $r['fullname'], ($r['section_name'] ?? '-'),
                $r['score'] . '/' . $r['total'], $r['percentage'] . '%',
                date('m-d-Y H:i:s', strtotime($r['submitted_at']))];
        }
        $pdf->table(['#', 'Student', 'Section', 'Score', '%', 'Submitted'],
            [28, 168, 80, 62, 45, 112], $trows, 9);
        $pdf->blank();
    }
} else {
    $pdf->addLine('No submissions yet.');
}

$bin = $pdf->render();
$fname = 'Summary-' . preg_replace('/[^A-Za-z0-9-_]+/', '_', $exam['title']) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Content-Length: ' . strlen($bin));
header('Cache-Control: private, must-revalidate');
echo $bin;
exit;
