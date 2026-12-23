<?php
// Teacher review of ONE student's submitted attempt.
// Unlike the student view, the correct answer IS shown here.
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/qimages.php';
ensure_anti_cheat();
ensure_question_images();
$user = require_role('teacher');

$attempt_id = (int)($_GET['attempt_id'] ?? 0);
$st = db()->prepare("SELECT a.*, e.title, e.teacher_id, u.fullname AS student_name, s.name AS section_name
    FROM attempts a JOIN exams e ON e.id=a.exam_id
    JOIN users u ON u.id=a.student_id LEFT JOIN sections s ON s.id=u.section_id
    WHERE a.id=? AND e.teacher_id=? AND a.submitted_at IS NOT NULL");
$st->execute([$attempt_id, $user['id']]);
$attempt = $st->fetch();
if (!$attempt) { set_flash('Review not available.'); header('Location: teacher_results.php'); exit; }

$st = db()->prepare("SELECT q.*, an.student_answer, an.is_correct, an.points_earned
    FROM questions q LEFT JOIN answers an ON an.question_id=q.id AND an.attempt_id=?
    WHERE q.exam_id=? ORDER BY q.sort_order, q.id");
$st->execute([$attempt_id, $attempt['exam_id']]);
$items = $st->fetchAll();

// Respect shuffle_seed for consistent review ordering
if (!empty($attempt['shuffle_seed'])) {
    mt_srand((int)$attempt['shuffle_seed']);
    shuffle($items);
}

$title = 'Review: ' . $attempt['student_name'];
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <p style="margin:0"><b><?= e($attempt['title']) ?></b> — <?= e($attempt['student_name']) ?>
    <small class="hint">(<?= e($attempt['section_name'] ?? '—') ?>)</small><br>
    Score: <b><?= e($attempt['score']) ?>/<?= e($attempt['total']) ?> (<?= e($attempt['percentage']) ?>%)</b>
    · submitted <?= e(date('m-d-Y H:i:s', strtotime($attempt['submitted_at']))) ?>
    <?php if (!empty($attempt['auto_submitted'])): ?>
      <br><span class="badge b-closed" style="margin-top:6px">🚫 AUTO-SUBMITTED (<?= (int)$attempt['tab_violations'] ?> tab switch<?= (int)$attempt['tab_violations'] === 1 ? '' : 'es' ?>)</span>
    <?php elseif (!empty($attempt['tab_violations'])): ?>
      <br><span class="badge b-draft" style="margin-top:6px">⚠ <?= (int)$attempt['tab_violations'] ?> tab switch<?= (int)$attempt['tab_violations'] === 1 ? '' : 'es' ?> (finished normally)</span>
    <?php endif; ?>
  </p>
  <div class="btnrow">
    <a class="btn" href="teacher_download.php?attempt_id=<?= $attempt_id ?>">⬇ Download as PDF</a>
    <a class="btn ghost" href="teacher_download.php?attempt_id=<?= $attempt_id ?>&amp;format=docx" title="Word file — keeps every symbol (π, √, ≤) and can be edited">⬇ Download as Word</a>
    <?php
    $backQs = [];
    if (!empty($_GET['q'])) $backQs['q'] = $_GET['q'];
    if (!empty($_GET['student_id'])) $backQs['student_id'] = $_GET['student_id'];
    if (!empty($backQs)) {
        $backUrl = 'teacher_student_results.php?' . http_build_query($backQs);
    } else {
        $backUrl = 'teacher_results.php?exam_id=' . (int)$attempt['exam_id'];
    }
    ?>
    <a class="btn ghost" href="<?= $backUrl ?>">Back</a>
  </div>
</div>
<?php $i = 1; foreach ($items as $q):
  $ok = !empty($q['is_correct']);
  $mine = $q['student_answer'] ?? '';
?>
<div class="q">
  <h3><?= $i++ ?>. <?= ebr($q['question_text']) ?>
    <?= $ok ? '<span class="badge b-published">✓ Correct</span>' : '<span class="badge b-closed">✗ Incorrect</span>' ?>
    <small class="hint"><?= e($q['points_earned']) ?>/<?= e($q['points']) ?> pt(s)</small></h3>
  <?= qimg_html($q['question_image'] ?? null, 'Question illustration') ?>
  <?php if ($q['qtype'] === 'mcq'): ?>
    <?php foreach (['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'] as $L => $ok_):
      $opt = $q['option_' . $ok_];
      $oimg = $q['option_' . $ok_ . '_image'] ?? null;
      if (($opt === null || $opt === '') && qimg_uri($oimg) === null) continue; ?>
      <div class="opt">
        <b><?= $L ?>.</b> <?= ebr($opt) ?><?= qimg_html($oimg, 'Option ' . $L, 'opt-img') ?>
        <?php if (strtoupper($q['correct_answer']) === $L): ?><span class="badge b-published">correct answer</span><?php endif; ?>
        <?php if (strtoupper(substr($mine, 0, 1)) === $L): ?><small class="hint">— student's answer</small><?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php elseif ($q['qtype'] === 'arrangingsteps'):
    $steps = json_decode($q['steps_data'] ?? '[]', true);
    if (!is_array($steps)) $steps = [];
    $step_label = function($num) use ($steps) {
      $num = trim((string)$num);
      foreach ($steps as $s) {
        if ((string)($s['step'] ?? '') === $num || ($s['text'] ?? '') === $num) return (string)($s['text'] ?? $num);
      }
      return $num;
    };
    // Same position-by-position check the grader used.
    $correct_seq = array_values(array_filter(array_map('trim', explode('-', trim((string)$q['correct_answer'])))));
    $student_order = array_values(array_filter(array_map('trim', explode('-', (string)$mine))));
  ?>
    <p style="margin:6px 0"><b>Student's answer (in the order placed):</b></p>
    <?php foreach ($student_order as $index => $step_num):
      $step_ok = isset($correct_seq[$index]) && $correct_seq[$index] === $step_num;
    ?>
      <div class="opt" style="border-width:2px;<?= $step_ok ? 'border-color:#16a34a;background:#f0fdf4' : 'border-color:#dc2626;background:#fef2f2' ?>">
        <b><?= $index + 1 ?>.</b> <?= e($step_label($step_num)) ?>
        <?= $step_ok ? '<span class="badge b-published">✓ Correct</span>' : '<span class="badge b-closed">✗ Incorrect</span>' ?>
      </div>
    <?php endforeach; ?>
    <?php if (empty($student_order)): ?><div class="opt"><i>No answer provided</i></div><?php endif; ?>
    <p style="margin:6px 0"><b>Correct order:</b></p>
    <?php foreach ($correct_seq as $index => $step_num): ?>
      <div class="opt"><b><?= $index + 1 ?>.</b> <?= e($step_label($step_num)) ?></div>
    <?php endforeach; ?>
  <?php else: ?>
    <p style="margin:6px 0">Correct answer: <b><?= e($q['correct_answer']) ?></b><br>
    Student's answer: <b><?= e($mine !== '' && $mine !== null ? $mine : '(blank)') ?></b></p>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
