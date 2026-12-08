<?php
// Teacher download: ALL exams x ALL students as one Excel (CSV) class record,
// grouped per section — one row per student, one column per exam (score only),
// plus Taken and Avg % columns. Best attempt per student per exam (same rule
// used everywhere: highest percentage -> ties keep REMEDIAL -> latest).
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
$user = require_role('teacher');

// Sections this teacher can see (same rule as sections_manage.php)
$vis = visible_sections($user['id']);

// Optional section scope (?section_id=) — must be a section this teacher can
// see; the class-record page and this CSV then show exactly the same view.
$secId = (int)($_GET['section_id'] ?? 0);
$secName = '';
if ($secId > 0) {
    $secFound = false;
    foreach ($vis as $v) {
        if ((int)$v['id'] === $secId) { $secName = $v['name']; $secFound = true; break; }
    }
    if (!$secFound) { http_response_code(403); exit('Forbidden'); }
}

// Exam columns: this teacher's exams that have at least one submission,
// chronological (left = earliest), like a printed class record.
// Scoped: only exams OF THIS SECTION — assigned to it, open to all sections,
// or individually assigned to one of its students (same availability rule as
// student_take.php). Exams of other sections never add blank columns.
$examSql = "SELECT e.id, e.title, e.created_at
    FROM exams e
    WHERE e.teacher_id=?
      AND EXISTS (SELECT 1 FROM attempts a WHERE a.exam_id=e.id AND a.submitted_at IS NOT NULL)";
$examParams = [$user['id']];
if ($secId > 0) {
    $examSql .= " AND (e.section_id IS NULL OR e.section_id = ?
        OR EXISTS (SELECT 1 FROM exam_students es
            JOIN users eu ON eu.id=es.student_id
            WHERE es.exam_id=e.id AND eu.section_id=? AND eu.role='student'))";
    $examParams[] = $secId;
    $examParams[] = $secId;
}
$examSql .= " ORDER BY e.created_at, e.id";
$st = db()->prepare($examSql);
$st->execute($examParams);
$exams = $st->fetchAll();

// Full student roster — filtered to visible sections (or anyone with an
// attempt, so no student who took a test is ever dropped) in the block below.
$st = db()->prepare("SELECT u.id, u.fullname, u.lastname, u.firstname, u.gender, u.section_id, s.name AS section_name
    FROM users u
    LEFT JOIN sections s ON s.id=u.section_id
    WHERE u.role='student'");
$st->execute();
$allStudents = $st->fetchAll();

// Best attempt per student per exam across all of this teacher's exams
$st = db()->prepare("SELECT a.student_id, a.exam_id, a.score, a.percentage
    FROM attempts a
    JOIN exams e ON e.id=a.exam_id AND e.teacher_id=?
    JOIN (
        SELECT bt.id AS best_id
        FROM attempts bt
        WHERE bt.submitted_at IS NOT NULL
          AND NOT EXISTS (
            SELECT 1 FROM attempts b2
            WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
              AND b2.submitted_at IS NOT NULL
              AND (b2.percentage > bt.percentage
                OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
          )
    ) best ON best.best_id=a.id
    WHERE a.submitted_at IS NOT NULL");
$st->execute([$user['id']]);
$best = [];
foreach ($st->fetchAll() as $r) {
    $best[(int)$r['student_id']][(int)$r['exam_id']] = ['score' => $r['score'], 'percentage' => $r['percentage']];
}

$filename = ($secId > 0
        ? 'Class-Record-' . preg_replace('/[^A-Za-z0-9-_]+/', '_', $secName)
        : 'All-Exams-Class-Record')
    . '-' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, must-revalidate');

$out = fopen('php://output', 'w');

// UTF-8 BOM for Excel
fwrite($out, "\xEF\xBB\xBF");

// --- Roster: visible sections + anyone with attempts; sorted by name ---
$visIds = array_map('intval', array_column($vis, 'id'));
$hasAttempt = [];
foreach ($best as $sid => $byExam) $hasAttempt[(int)$sid] = true;
$students = [];
foreach ($allStudents as $s) {
    // Scoped = only that section's students; otherwise visible sections +
    // anyone with attempts, so no student who took a test is ever dropped.
    $ok = $secId > 0
        ? (int)$s['section_id'] === $secId
        : (in_array((int)$s['section_id'], $visIds, true) || isset($hasAttempt[(int)$s['id']]));
    // Gender domain is Male/Female only: students without a gender are not listed.
    if ($ok && in_array($s['gender'] ?? '', ['Male', 'Female'], true)) $students[] = $s;
}
// Case-insensitive name sort (same rule as teacher_summary_download.php)
usort($students, function ($a, $b) {
    $an = (($a['lastname'] ?? '') !== '' ? $a['lastname'] . ' ' . $a['firstname'] : $a['fullname']);
    $bn = (($b['lastname'] ?? '') !== '' ? $b['lastname'] . ' ' . $b['firstname'] : $b['fullname']);
    $c = strnatcasecmp($an, $bn);
    if ($c === 0) $c = strnatcasecmp($a['fullname'] ?? '', $b['fullname'] ?? '');
    return $c;
});

// Bucket by section; order = visible sections first (their name order),
// then any other sections that have data, NO SECTION always last.
$groups = [];
foreach ($students as $s) {
    $key = ($s['section_id'] !== null && $s['section_id'] !== '') ? (int)$s['section_id'] : 0;
    $label = ($s['section_name'] ?? '') !== '' ? $s['section_name'] : 'NO SECTION';
    if (!isset($groups[$key])) $groups[$key] = ['label' => $label, 'Male' => [], 'Female' => []];
    $groups[$key][$s['gender']][] = $s;
}
$ordered = [];
foreach ($vis as $v) {
    $k = (int)$v['id'];
    if (isset($groups[$k])) { $ordered[] = $groups[$k]; unset($groups[$k]); }
}
$rest = array_keys($groups);
usort($rest, function ($a, $b) use ($groups) {
    if ($a === 0) return 1;
    if ($b === 0) return -1;
    return strcasecmp($groups[$a]['label'], $groups[$b]['label']);
});
foreach ($rest as $k) $ordered[] = $groups[$k];

// Metadata rows
fputcsv($out, ['Teacher:', $user['fullname']]);
if ($secId > 0) fputcsv($out, ['Section:', $secName]);
fputcsv($out, ['All Exams - Class Record by Section']);
fputcsv($out, ['Date Generated:', date('m-d-Y H:i:s')]);
fputcsv($out, ['Exams:', count($exams)]);
fputcsv($out, ['Students:', count($students)]);
fputcsv($out, []);

if (empty($exams)) {
    fputcsv($out, ['No exams with submissions yet.']);
} elseif (empty($ordered)) {
    fputcsv($out, [$secId > 0 ? 'No students in this section.' : 'No students found.']);
} else {
    // One header row per section block so each block sorts/filters standalone
    $header = ['#', 'Student'];
    foreach ($exams as $e) $header[] = $e['title'];
    $header[] = 'Taken';
    $header[] = 'Avg %';

    foreach ($ordered as $grp) {
        fputcsv($out, ['SECTION: ' . $grp['label']]);
        // Male and female students are listed separately (same as summary)
        foreach (['Male' => 'MALE', 'Female' => 'FEMALE'] as $g => $glabel) {
            if (empty($grp[$g])) continue;
            fputcsv($out, [$glabel]);
            fputcsv($out, $header);
            $i = 1;
            foreach ($grp[$g] as $stu) {
            $row = [$i++, $stu['fullname']];
            $taken = 0;
            $pctSum = 0.0;
            foreach ($exams as $e) {
                $cell = $best[(int)$stu['id']][(int)$e['id']] ?? null;
                if ($cell === null) { $row[] = ''; continue; }
                $row[] = $cell['score'];   // score only (no /total)
                $taken++;
                $pctSum += (float)$cell['percentage'];
            }
            $row[] = $taken;
            $row[] = $taken > 0 ? round($pctSum / $taken, 2) . '%' : '-';
                fputcsv($out, $row);
            }
            fputcsv($out, []);
        }
    }
}

fclose($out);
exit;
