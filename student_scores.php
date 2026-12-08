<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
ensure_per_student_retake();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
$user = require_role('student');

if (has_per_student_retake()) {
    $st = db()->prepare("SELECT a.*, e.title, e.passing_percent, e.allow_retake,
        (SELECT MAX(es.allow_retake) FROM exam_students es WHERE es.exam_id=a.exam_id AND es.student_id=a.student_id) AS assigned_retake
        FROM attempts a JOIN exams e ON e.id=a.exam_id
        WHERE a.student_id=? AND a.submitted_at IS NOT NULL ORDER BY a.submitted_at DESC");
} else {
    $st = db()->prepare("SELECT a.*, e.title, e.passing_percent, e.allow_retake FROM attempts a JOIN exams e ON e.id=a.exam_id
        WHERE a.student_id=? AND a.submitted_at IS NOT NULL ORDER BY a.submitted_at DESC");
}
$st->execute([$user['id']]);
$rows = $st->fetchAll();
$title = 'My Scores';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <?php if ($rows): ?>
  <div class="btnrow" style="margin-top:0;justify-content:flex-end">
    <a class="btn ghost" href="student_scores_download.php" title="Download a PDF of all your results">⬇ Download All Results (PDF)</a>
  </div>
  <?php endif; ?>
  <div class="table-wrap"><table>
  <tr><th>Exam</th><th>Score</th><th>%</th><th>Result</th><th>Date</th><th></th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><?= e($r['title']) ?></td><td><?= e($r['score']) ?>/<?= e($r['total']) ?></td>
    <td><b><?= e($r['percentage']) ?>%</b></td>
    <td><?= !empty($r['needs_grading']) ? '<span class="badge b-draft">FOR CHECKING</span>' : ($r['percentage'] >= $r['passing_percent'] ? '<span class="badge b-published">PASSED</span>' : '<span class="badge b-closed">FAILED</span>') ?><?= !empty($r['is_remedial']) ? ' <span class="badge b-draft" title="Score produced under remedial rules (capped at passing)">🩺 REMEDIAL</span>' : '' ?></td>
    <td><?= e($r['submitted_at']) ?></td>
    <td>
      <div class="btnrow" style="margin:0;gap:4px">
        <a class="btn small ghost" href="student_review.php?attempt_id=<?= $r['id'] ?>">Review</a>
        <?php $can_retake = !empty($r['allow_retake']) || !empty($r['assigned_retake'] ?? null); ?>
        <?php if ($can_retake): ?>
        <a class="btn small ok" href="student_take.php?exam_id=<?= $r['exam_id'] ?>">Retake</a>
        <?php endif; ?>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="hint">No scores yet. <a href="student_exams.php">Take an exam</a>.</td></tr><?php endif; ?>
</table></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
