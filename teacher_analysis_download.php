<?php
// Teacher download: Question analysis (ranked by % correct) as Excel (CSV)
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

$st = db()->prepare('SELECT COUNT(DISTINCT a.student_id) FROM attempts a WHERE a.exam_id=? AND a.submitted_at IS NOT NULL');
$st->execute([$exam_id]);
$takers = (int)$st->fetchColumn();

// Same Top-N setting as the page (teacher_results.php line 171)
$topn = isset($_GET['topn']) ? max(1, min(20, (int)$_GET['topn'])) : 5;

// Actual item numbers (1..N) by sort_order — same numbering as teacher_results.php.
$item_no_map = [];
$st = db()->prepare('SELECT id FROM questions WHERE exam_id=? ORDER BY sort_order, id');
$st->execute([$exam_id]);
$n = 0;
foreach ($st->fetchAll() as $qr) { $item_no_map[$qr['id']] = ++$n; }

// Same query as the Question analysis block on teacher_results.php,
// so the download always matches what the page shows.
$st = db()->prepare("SELECT q.id, q.question_text, q.qtype, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, q.points,
    COUNT(an.id) AS tries, COALESCE(SUM(an.is_correct),0) AS got
    FROM questions q LEFT JOIN answers an ON an.question_id=q.id
    LEFT JOIN attempts t ON t.id=an.attempt_id AND t.submitted_at IS NOT NULL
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
    ) best ON best.best_id=t.id
    WHERE q.exam_id=? AND (an.id IS NULL OR t.id IS NOT NULL)
    GROUP BY q.id, q.question_text, q.qtype, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, q.points
    ORDER BY MIN(q.sort_order), MIN(q.id)");
$st->execute([$exam_id, $exam_id]);

$analysis = [];
foreach ($st->fetchAll() as $r) {
    $tries = (int)$r['tries'];
    if ($tries > 0) {
        $analysis[] = ['text' => $r['question_text'], 'item_no' => $item_no_map[$r['id']] ?? 0,
            'qtype' => $r['qtype'], 'got' => (int)$r['got'], 'tries' => $tries,
            'pct' => round($r['got'] / $tries * 100, 1)];
    }
}
usort($analysis, function ($a, $b) { return $b['pct'] <=> $a['pct']; });

// Exactly what the page shows
$easiest = array_slice($analysis, 0, $topn);
$hardest = array_slice(array_reverse($analysis), 0, $topn);

$filename = 'QuestionAnalysis-' . preg_replace('/[^A-Za-z0-9-_]+/', '_', $exam['title']) . '-' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, must-revalidate');

$out = fopen('php://output', 'w');

// UTF-8 BOM for Excel
fwrite($out, "\xEF\xBB\xBF");

// Metadata rows
fputcsv($out, ['Exam:', $exam['title']]);
fputcsv($out, ['Teacher:', $user['fullname']]);
fputcsv($out, ['Students:', $takers]);
fputcsv($out, ['Top N:', $topn]);
fputcsv($out, ['Date Generated:', date('Y-m-d H:i:s')]);

$section = function (string $label, string $rankLabel, array $rows) use ($out) {
    fputcsv($out, []);
    fputcsv($out, [$label]);
    fputcsv($out, [$rankLabel, 'Item', 'Question', 'Type', 'Correct', 'Total', '% Correct']);
    $rank = 1;
    foreach ($rows as $a) {
        fputcsv($out, [$rank++, $a['item_no'], $a['text'], $a['qtype'], $a['got'], $a['tries'], $a['pct'] . '%']);
    }
};

$section('Easiest (Top ' . $topn . ')', 'Rank (Easiest First)', $easiest);
$section('Hardest (Top ' . $topn . ')', 'Rank (Hardest First)', $hardest);

fclose($out);
exit;
