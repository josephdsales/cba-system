<?php
// Teacher: search a student by name and view all their submitted attempts
// across this teacher's own exams. Click "Review" to see the per-item
// breakdown, or "PDF" to download a single-attempt report.
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/attempts.php';
require_once __DIR__ . '/includes/badges.php';
require_once __DIR__ . '/includes/schema.php';
ensure_anti_cheat();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
ensure_per_student_retake();
$user = require_role('teacher');

// Delete an attempt (e.g. a REMEDIAL result) from the attempts table below.
// The shared helper restores the retake grant for a deleted remedial, so the
// student can retake it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_attempt') {
    check_csrf();
    $attempt_id = (int)($_POST['attempt_id'] ?? 0);
    [$ok, $msg] = delete_attempt_as_teacher($attempt_id, (int)$user['id']);
    set_flash($msg);
    $back_q = trim($_POST['q'] ?? '');
    $back_sid = (int)($_POST['student_id'] ?? 0);
    header('Location: teacher_student_results.php?q=' . urlencode($back_q) . ($back_sid ? '&student_id=' . $back_sid : ''));
    exit;
}

$q = trim($_GET['q'] ?? '');
$students = [];
$attempts = [];
$selStudent = null;

if ($q !== '') {
    // Find students matching last name OR first name (case-insensitive),
    // but only if they have at least one submitted attempt in this
    // teacher's own exams.
    $st = db()->prepare("SELECT u.id, u.fullname, u.username, u.lastname, u.firstname,
        s.name AS section_name, COUNT(a.id) AS attempt_count
        FROM users u
        LEFT JOIN sections s ON s.id = u.section_id
        LEFT JOIN attempts a ON a.student_id = u.id AND a.submitted_at IS NOT NULL
        LEFT JOIN exams e ON e.id = a.exam_id
        WHERE u.role = 'student'
          AND e.teacher_id = ?
          AND (LOWER(u.lastname) LIKE LOWER(?) OR LOWER(u.firstname) LIKE LOWER(?))
        GROUP BY u.id, u.fullname, u.username, u.lastname, u.firstname, s.name
        ORDER BY u.lastname, u.firstname");
    $st->execute([$user['id'], '%' . $q . '%', '%' . $q . '%']);
    $students = $st->fetchAll();

    // If a student is selected, load their attempts for this teacher's exams.
    $student_id = (int)($_GET['student_id'] ?? 0);
    if ($student_id > 0) {
        $st = db()->prepare("SELECT u.id, u.fullname, u.username, u.lastname, u.firstname,
            s.name AS section_name FROM users u
            LEFT JOIN sections s ON s.id = u.section_id
            WHERE u.id = ? AND u.role = 'student'");
        $st->execute([$student_id]);
        $selStudent = $st->fetch();
        if ($selStudent) {
            // a.* keeps this working when the is_remedial column is missing
            // (stale includes/schema.php on a partial deploy).
            $st = db()->prepare("SELECT a.*, e.title AS exam_title, e.id AS exam_id, e.passing_percent
                FROM attempts a
                JOIN exams e ON e.id = a.exam_id
                WHERE a.student_id = ? AND e.teacher_id = ? AND a.submitted_at IS NOT NULL
                ORDER BY a.submitted_at DESC");
            $st->execute([$student_id, $user['id']]);
            $attempts = $st->fetchAll();

            // Original (pre-remedial) attempts: what the student scored before
            // a remedial retake — powers the clickable 🩺 badge popover
            // (latest non-remedial attempt per exam).
            $origByExam = [];
            $st = db()->prepare("SELECT id, exam_id, score, total, percentage, submitted_at, needs_grading
                FROM attempts WHERE student_id=? AND submitted_at IS NOT NULL AND is_remedial=0
                ORDER BY submitted_at DESC, id DESC");
            $st->execute([$student_id]);
            foreach ($st->fetchAll() as $o) $origByExam[(int)$o['exam_id']] = $o;
        }
    }
}

$title = 'Individual Student Results';
include __DIR__ . '/includes/header.php';
?>
<div class="card" style="max-width:860px">
  <h3 style="margin-top:0">👤 Individual Student Results</h3>
  <p class="hint">Search a student by last name or first name, then view all their submitted attempts for your exams.</p>

  <form method="get" style="border-top:1px solid var(--line);padding-top:16px;margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <div style="flex:1;min-width:240px">
      <label style="display:block;margin-bottom:4px">Student name (last or first)</label>
      <input type="text" name="q" value="<?= e($q) ?>" placeholder="e.g. cruz or juan" required>
    </div>
    <button class="btn" type="submit">Search</button>
  </form>

  <?php if ($q !== '' && !$students): ?>
    <p class="hint">No students found matching "<?= e($q) ?>" who have submitted attempts for your exams.</p>
  <?php endif; ?>

  <?php if ($students): ?>
    <div style="margin-top:12px">
      <h4 style="margin:0 0 8px 0">Matching students (<?= count($students) ?>)</h4>
      <table style="width:100%;border-collapse:collapse;font-size:.9rem">
        <thead>
          <tr><th style="text-align:left;padding:8px">Name</th><th style="text-align:left;padding:8px">Username</th><th style="text-align:center;padding:8px">Section</th><th style="text-align:center;padding:8px">Attempts</th><th style="text-align:left;padding:8px">Action</th></tr>
        </thead>
        <tbody>
          <?php foreach ($students as $s): ?>
          <tr style="border-bottom:1px solid var(--line)">
            <td style="padding:8px"><?= e($s['fullname']) ?></td>
            <td style="padding:8px"><?= e($s['username']) ?></td>
            <td style="text-align:center;padding:8px"><?= e($s['section_name'] ?? '—') ?></td>
            <td style="text-align:center;padding:8px"><b><?= (int)$s['attempt_count'] ?></b></td>
            <td style="padding:8px">
              <a class="btn small" href="teacher_student_results.php?q=<?= urlencode($q) ?>&student_id=<?= $s['id'] ?>">View attempts</a>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if ($selStudent && $attempts !== null): ?>
    <div class="card" style="margin-top:20px">
      <h3 style="margin-top:0">Attempts: <?= e($selStudent['fullname']) ?>
        <small class="hint">(<?= e($selStudent['username']) ?> · <?= e($selStudent['section_name'] ?? '—') ?>)</small></h3>
      <table style="width:100%;border-collapse:collapse;font-size:.9rem;margin-top:10px">
        <thead>
          <tr><th style="text-align:left;padding:8px">Exam</th><th style="text-align:center;padding:8px">Score</th><th style="text-align:center;padding:8px">Passing</th><th style="text-align:center;padding:8px">Status</th><th style="text-align:center;padding:8px">Submitted</th><th style="text-align:left;padding:8px">Action</th></tr>
        </thead>
        <tbody>
          <?php foreach ($attempts as $a): ?>
          <?php
            $statusBadge = !empty($a['needs_grading'])
              ? '<span class="badge b-draft">FOR CHECKING</span>'
              : ((float)$a['percentage'] >= (float)($a['passing_percent'] ?? 50)
                ? '<span class="badge b-published">PASSED</span>'
                : '<span class="badge b-closed">FAILED</span>');
            if (!empty($a['auto_submitted'])) {
                $statusBadge .= ' <span class="badge b-closed" title="Exam auto-submitted after 3 tab switches">🚫 AUTO-SUBMITTED</span>';
            } elseif (!empty($a['tab_violations'])) {
                $statusBadge .= ' <span class="badge b-draft" title="Tab switches during the exam (finished normally)">⚠ ' . (int)$a['tab_violations'] . ' tab switch' . ((int)$a['tab_violations'] === 1 ? '' : 'es') . '</span>';
            }
            if (!empty($a['is_remedial'])) {
                $orig = $origByExam[(int)$a['exam_id']] ?? null;
                $statusBadge .= ' ' . remedial_badge($orig, (float)($a['passing_percent'] ?? 50),
                    'teacher_review.php?attempt_id=' . (int)($orig['id'] ?? 0) . '&q=' . urlencode($q) . '&student_id=' . (int)$selStudent['id']);
            }
          ?>
          <tr style="border-bottom:1px solid var(--line)">
            <td style="padding:8px"><?= e($a['exam_title']) ?></td>
            <td style="text-align:center;padding:8px"><b><?= e($a['score']) ?>/<?= e($a['total']) ?></b></td>
            <td style="text-align:center;padding:8px"><?= e($a['passing_percent'] ?? 50) ?>%</td>
            <td style="text-align:center;padding:8px"><?= $statusBadge ?></td>
            <td style="text-align:center;padding:8px"><?= e(date('m-d-Y H:i:s', strtotime($a['submitted_at']))) ?></td>
            <td style="padding:8px">
              <a class="btn small" href="teacher_review.php?attempt_id=<?= $a['id'] ?>&q=<?= urlencode($q) ?>&student_id=<?= $selStudent['id'] ?>">🔍 Review</a>
              <a class="btn small ghost" href="teacher_download.php?attempt_id=<?= $a['id'] ?>">📄 PDF</a>
              <?php if (!empty($a['is_remedial'])): ?>
              <form method="post" action="teacher_student_results.php" style="display:inline;margin:0" onsubmit="return confirm('Delete this REMEDIAL result? The student will be able to retake the remedial.');">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="delete_attempt">
                <input type="hidden" name="attempt_id" value="<?= (int)$a['id'] ?>">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <input type="hidden" name="student_id" value="<?= (int)$selStudent['id'] ?>">
                <button class="btn small danger" type="submit" title="Delete this remedial result so the student can retake the remedial">🗑 Delete remedial</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$attempts): ?>
          <tr><td colspan="6" class="hint" style="padding:16px;text-align:center">No submitted attempts yet.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
      <div class="btnrow" style="margin-top:10px">
        <a class="btn ghost" href="teacher_student_results.php?q=<?= urlencode($q) ?>">← Back to search results</a>
      </div>
    </div>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
