<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/badges.php';
require_once __DIR__ . '/includes/schema.php';
ensure_per_student_retake();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
ensure_subjects();
$user = require_role('student');

$subjects = db()->query('SELECT id, name FROM subjects ORDER BY LOWER(name)')->fetchAll();

// Subject filter: 0 = all subjects, -1 = Unspecified, >0 = that subject.
// The same value rides along on the Download All Results link, so the PDF the
// student downloads holds exactly the rows the filter shows here.
$subFilter = (int)($_GET['subject_id'] ?? 0);
$subSql = '';
$subParams = [];
if ($subFilter === -1) {
    $subSql = ' AND e.subject_id IS NULL';
} elseif ($subFilter > 0) {
    $subSql = ' AND e.subject_id=?';
    $subParams[] = $subFilter;
}

if (has_per_student_retake()) {
    $st = db()->prepare("SELECT a.*, e.title, e.passing_percent, e.allow_retake, sub.name AS subject_name,
        (SELECT MAX(es.allow_retake) FROM exam_students es WHERE es.exam_id=a.exam_id AND es.student_id=a.student_id) AS assigned_retake
        FROM attempts a JOIN exams e ON e.id=a.exam_id LEFT JOIN subjects sub ON sub.id=e.subject_id
        WHERE a.student_id=? AND a.submitted_at IS NOT NULL" . $subSql . " ORDER BY a.submitted_at DESC");
} else {
    $st = db()->prepare("SELECT a.*, e.title, e.passing_percent, e.allow_retake, sub.name AS subject_name
        FROM attempts a JOIN exams e ON e.id=a.exam_id LEFT JOIN subjects sub ON sub.id=e.subject_id
        WHERE a.student_id=? AND a.submitted_at IS NOT NULL" . $subSql . " ORDER BY a.submitted_at DESC");
}
$st->execute(array_merge([$user['id']], $subParams));
$rows = $st->fetchAll();

// Original (pre-remedial) attempts: what the student scored before a remedial
// retake — powers the clickable 🩺 badge popover (latest non-remedial attempt
// per exam).
$origByExam = [];
$st = db()->prepare("SELECT id, exam_id, score, total, percentage, submitted_at, needs_grading
    FROM attempts WHERE student_id=? AND submitted_at IS NOT NULL AND is_remedial=0
    ORDER BY submitted_at DESC, id DESC");
$st->execute([$user['id']]);
foreach ($st->fetchAll() as $o) $origByExam[(int)$o['exam_id']] = $o;
$title = 'My Scores';
include __DIR__ . '/includes/header.php';
?>
<div class="card" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <form method="get" style="display:flex;gap:6px;align-items:center;margin:0" title="Show only results from one subject">
    <label class="hint" style="margin:0" for="subject-filter">Subject:</label>
    <select name="subject_id" id="subject-filter">
      <option value="0">All subjects</option>
      <option value="-1" <?= $subFilter === -1 ? 'selected' : '' ?>>Unspecified</option>
      <?php foreach ($subjects as $sub): ?>
        <option value="<?= $sub['id'] ?>" <?= $subFilter === (int)$sub['id'] ? 'selected' : '' ?>><?= e($sub['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn ghost small" type="submit">Filter</button>
    <?php if ($subFilter !== 0): ?><a class="btn small ghost" href="student_scores.php">Clear</a><?php endif; ?>
  </form>
  <span class="hint"><?= (int)count($rows) ?> result(s)<?= $subFilter !== 0 ? ' in this subject' : '' ?></span>
</div>
<div class="card">
  <?php if ($rows): ?>
  <div class="btnrow" style="margin-top:0;justify-content:flex-end">
    <a class="btn ghost" href="student_scores_download.php<?= $subFilter !== 0 ? '?subject_id=' . (int)$subFilter : '' ?>" title="Download a PDF of the results shown above">⬇ Download All Results (PDF)</a>
  </div>
  <?php endif; ?>
  <div class="table-wrap"><table>
  <tr><th>Exam</th><th>Subject</th><th>Score</th><th>%</th><th>Result</th><th>Date</th><th></th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><?= e($r['title']) ?></td><td><?= e($r['subject_name'] ?? 'Unspecified') ?></td><td><?= e($r['score']) ?>/<?= e($r['total']) ?></td>
    <td><b><?= e($r['percentage']) ?>%</b></td>
    <td><?= !empty($r['needs_grading']) ? '<span class="badge b-draft">FOR CHECKING</span>' : ($r['percentage'] >= $r['passing_percent'] ? '<span class="badge b-published">PASSED</span>' : '<span class="badge b-closed">FAILED</span>') ?><?= !empty($r['is_remedial']) ? ' ' . remedial_badge($origByExam[(int)$r['exam_id']] ?? null, (float)$r['passing_percent'], 'student_review.php?attempt_id=' . (int)($origByExam[(int)$r['exam_id']]['id'] ?? 0)) : '' ?></td>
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
  <?php if (!$rows): ?><tr><td colspan="7" class="hint">No scores yet. <a href="student_exams.php">Take an exam</a>.</td></tr><?php endif; ?>
</table></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
