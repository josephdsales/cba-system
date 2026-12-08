<?php
// Teacher download: exam summary as Excel (CSV) — same content as
// teacher_summary_download.php (stats, MPL/MPS, gender-grouped student list).
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
$user = require_role('teacher');

$exam_id = (int)($_GET['exam_id'] ?? 0);
$st = db()->prepare('SELECT * FROM exams WHERE id=? AND teacher_id=?');
$st->execute([$exam_id, $user['id']]);
$exam = $st->fetch();
if (!$exam) { http_response_code(404); exit('Exam not found.'); }

// Same best-attempt query as teacher_summary_download.php
// (highest percentage; ties keep the REMEDIAL attempt, then the latest)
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

// Same case-insensitive sort as the PDF version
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

$filename = 'Summary-' . preg_replace('/[^A-Za-z0-9-_]+/', '_', $exam['title']) . '-' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, must-revalidate');

$out = fopen('php://output', 'w');

// UTF-8 BOM for Excel
fwrite($out, "\xEF\xBB\xBF");

// Header block (mirrors the PDF's title lines)
fputcsv($out, ['Exam:', $exam['title']]);
fputcsv($out, ['Teacher:', $user['fullname']]);
fputcsv($out, ['Summary of scores']);
fputcsv($out, ['Date Generated:', date('m-d-Y H:i:s')]);
fputcsv($out, []);

if ($rows) {
    // Same stats block as the PDF
    $perc = array_column($rows, 'percentage');
    $hi = (float)max($perc); $lo = (float)min($perc);
    $topNames = [];
    $lowNames = [];
    foreach ($rows as $r) {
        if ((float)$r['percentage'] == $hi) $topNames[] = $r['fullname'];
        if ((float)$r['percentage'] == $lo) $lowNames[] = $r['fullname'];
    }
    fputcsv($out, ['Takers:', count($rows)]);
    fputcsv($out, ['Average:', round(array_sum($perc) / count($perc), 2) . '%']);
    fputcsv($out, ['Highest:', $hi . '% (' . implode(', ', $topNames) . ')']);
    fputcsv($out, ['Lowest:', $lo . '% (' . implode(', ', $lowNames) . ')']);
    fputcsv($out, []);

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
    fputcsv($out, ['MPL (60% of ' . $total . '): at least ' . $cut . ' pts']);
    fputcsv($out, ['Male reached:', $gM['reach'] . '/' . $gM['n'],
        'Female reached:', $gF['reach'] . '/' . $gF['n'],
        'All reached:', $gAll['reach'] . '/' . $gAll['n']]);
    fputcsv($out, ['MPS - Male:', $gM['mps'] === null ? '-' : $gM['mps'] . '%',
        'Female:', $gF['mps'] === null ? '-' : $gF['mps'] . '%',
        'All:', $gAll['mps'] . '%']);
    fputcsv($out, []);

    // Gender-grouped student list (same groups/ordering as the PDF)
    // Gender domain is Male/Female only: list just these two groups —
    // students without a gender are not listed.
    $groups = ['Male' => [], 'Female' => []];
    foreach ($rows as $r) {
        if (in_array($r['gender'] ?? '', ['Male', 'Female'], true)) $groups[$r['gender']][] = $r;
    }
    $i = 1;
    foreach (['Male' => 'MALE', 'Female' => 'FEMALE'] as $g => $label) {
        if (empty($groups[$g])) continue;
        fputcsv($out, [$label]);
        fputcsv($out, ['#', 'Student', 'Section', 'Score', '%', 'Submitted']);
        foreach ($groups[$g] as $r) {
            fputcsv($out, [$i++, $r['fullname'], ($r['section_name'] ?? '-'),
                $r['score'], $r['percentage'] . '%',
                date('m-d-Y H:i:s', strtotime($r['submitted_at']))]);
        }
        fputcsv($out, []);
    }
} else {
    fputcsv($out, ['No submissions yet.']);
}

fclose($out);
exit;
