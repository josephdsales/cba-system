<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
ensure_per_student_retake();
ensure_subjects();
$user = require_role('student');

$subjects = db()->query('SELECT id, name FROM subjects ORDER BY LOWER(name)')->fetchAll();

// Subject filter: 0 = all subjects, -1 = Unspecified, >0 = that subject.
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
    // Private-remedial rule: open-to-all (section_id IS NULL) applies only
    // when the exam has NO per-student assignments. Exams created via
    // "Remedial > New" are therefore visible ONLY to the selected list.
    // Retake = global fallback OR per-student grant.
    $st = db()->prepare("SELECT e.*, u.fullname AS teacher_name, sub.name AS subject_name,
        (SELECT COUNT(*) FROM questions q WHERE q.exam_id=e.id) AS qcount,
        (SELECT MAX(a.id) FROM attempts a WHERE a.exam_id=e.id AND a.student_id=? AND a.submitted_at IS NOT NULL) AS done_id,
        (SELECT MAX(es.allow_retake) FROM exam_students es WHERE es.exam_id=e.id AND es.student_id=?) AS my_retake
        FROM exams e JOIN users u ON u.id=e.teacher_id LEFT JOIN subjects sub ON sub.id=e.subject_id
        WHERE e.status='published' AND ((e.section_id IS NULL AND NOT EXISTS (SELECT 1 FROM exam_students es2 WHERE es2.exam_id=e.id)) OR e.section_id=? OR EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=e.id AND es.student_id=?))" . $subSql . "
        ORDER BY e.created_at DESC");
    $st->execute(array_merge([$user['id'], $user['id'], $user['section_id'], $user['id']], $subParams));
} else {
    $st = db()->prepare("SELECT e.*, u.fullname AS teacher_name, sub.name AS subject_name,
        (SELECT COUNT(*) FROM questions q WHERE q.exam_id=e.id) AS qcount,
        (SELECT a.id FROM attempts a WHERE a.exam_id=e.id AND a.student_id=? AND a.submitted_at IS NOT NULL) AS done_id
        FROM exams e JOIN users u ON u.id=e.teacher_id LEFT JOIN subjects sub ON sub.id=e.subject_id
        WHERE e.status='published' AND (e.section_id IS NULL OR e.section_id=? OR EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=e.id AND es.student_id=?))" . $subSql . "
        ORDER BY e.created_at DESC");
    $st->execute(array_merge([$user['id'], $user['section_id'], $user['id']], $subParams));
}
$exams = $st->fetchAll();
$title = 'Available Exams';
include __DIR__ . '/includes/header.php';
?>
<div class="card" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <form method="get" style="display:flex;gap:6px;align-items:center;margin:0" title="Show only exams in one subject">
    <label class="hint" style="margin:0" for="subject-filter">Subject:</label>
    <select name="subject_id" id="subject-filter">
      <option value="0">All subjects</option>
      <option value="-1" <?= $subFilter === -1 ? 'selected' : '' ?>>Unspecified</option>
      <?php foreach ($subjects as $sub): ?>
        <option value="<?= $sub['id'] ?>" <?= $subFilter === (int)$sub['id'] ? 'selected' : '' ?>><?= e($sub['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn ghost small" type="submit">Filter</button>
    <?php if ($subFilter !== 0): ?><a class="btn small ghost" href="student_exams.php">Clear</a><?php endif; ?>
  </form>
</div>
<div class="card"><div class="table-wrap"><table>
  <tr><th>Exam</th><th>Subject</th><th>Teacher</th><th>Qs</th><th>Time</th><th>Status</th></tr>
  <?php foreach ($exams as $x): ?>
  <tr>
    <td><b><?= e($x['title']) ?></b><br><small class="hint"><?= e(mb_strimwidth($x['description'] ?? '', 0, 90, '…')) ?></small></td>
    <td><?= e($x['subject_name'] ?? 'Unspecified') ?></td>
    <td><?= e($x['teacher_name']) ?></td><td><?= $x['qcount'] ?></td><td><?= $x['time_limit_minutes'] ?> min</td>
    <td><?php if ($x['done_id']): ?>
      <span class="badge b-published">Taken ✓</span>
      <?php $can_retake = !empty($x['allow_retake']) || !empty($x['my_retake'] ?? null); ?>
      <?php if ($can_retake): ?>
        <a class="btn small ok" href="student_take.php?exam_id=<?= $x['id'] ?>">Retake</a>
      <?php endif; ?>
      <?php else: ?><a class="btn small" href="student_take.php?exam_id=<?= $x['id'] ?>">Take now</a><?php endif; ?></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$exams): ?><tr><td colspan="6" class="hint">No exams available for your section yet.</td></tr><?php endif; ?>
</table></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
