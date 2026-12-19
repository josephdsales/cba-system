<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/qimages.php';
$user = require_role('teacher');

$exam_id = (int)($_GET['exam_id'] ?? $_POST['exam_id'] ?? 0);
$st = db()->prepare('SELECT * FROM exams WHERE id=? AND teacher_id=?');
$st->execute([$exam_id, $user['id']]);
$exam = $st->fetch();
if (!$exam) { header('Location: teacher_exams.php'); exit; }

// Ensure the questions table has steps_data + the 'arrangingsteps' qtype
// (older deployments created the table before these existed).
ensure_arrangingsteps();
// Same story for the image columns (v10).
ensure_question_images();

$edit = null;
if (isset($_GET['qedit'])) {
    $st = db()->prepare('SELECT * FROM questions WHERE id=? AND exam_id=?');
    $st->execute([(int)$_GET['qedit'], $exam_id]); $edit = $st->fetch();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // PHP silently empties $_POST/$_FILES when the combined upload exceeds
    // post_max_size (48 MB here — see the uploads.ini in the Dockerfile) —
    // without this guard the teacher would only see "Session expired" and
    // lose the whole form.
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        set_flash('The upload was too large for the server limit. Try uploading fewer or smaller images at once (each image may be up to 8 MB).');
        header("Location: teacher_questions.php?exam_id=$exam_id"); exit;
    }
    check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $qid = (int)($_POST['qid'] ?? 0);
        $text = trim($_POST['question_text'] ?? '');
        $qtype = $_POST['qtype'] ?? 'mcq';
        if (!in_array($qtype, ['mcq','truefalse','identification','essay','arrangingsteps'], true)) $qtype = 'mcq';
        $oa = trim($_POST['option_a'] ?? ''); $ob = trim($_POST['option_b'] ?? '');
        $oc = trim($_POST['option_c'] ?? ''); $od = trim($_POST['option_d'] ?? '');
        $steps_data = trim($_POST['steps_data'] ?? '');
        $correct_answer = trim($_POST['correct_answer'] ?? '');
        $points = max(1, (int)($_POST['points'] ?? 1));
        // Images: only the columns collected here are written, so an untouched
        // image is never overwritten. A null value means "clear this image".
        $imgSet = []; $imgErrs = [];
        foreach (['question' => 'question_image', 'a' => 'option_a_image', 'b' => 'option_b_image', 'c' => 'option_c_image', 'd' => 'option_d_image'] as $slot => $col) {
            if (!empty($_POST['del_img_' . $slot])) { $imgSet[$col] = null; continue; }
            if (!empty($_FILES['img_' . $slot]['name'])) {
                [$uri, $imgErr] = qimg_from_upload($_FILES['img_' . $slot]);
                if ($imgErr !== null) $imgErrs[] = $imgErr;
                elseif ($uri !== null) $imgSet[$col] = $uri;
            }
        }
        $imgNote = $imgErrs ? ' ⚠ ' . implode(' ', $imgErrs) : '';
        if ($text === '' || ($correct_answer === '' && $qtype !== 'essay' && $qtype !== 'arrangingsteps')) set_flash('Question text and correct answer are required (essays and arranging steps need no answer).');
        else {
            if ($qtype === 'mcq') $correct_answer = strtoupper(substr($correct_answer, 0, 1));
            if ($qtype === 'arrangingsteps') {
                $decoded = json_decode($steps_data, true);
                if (!is_array($decoded)) {
                    $lines = array_filter(array_map('trim', explode("\n", $steps_data)));
                    $arr = [];
                    $order = [];
                    foreach ($lines as $idx => $line) {
                        $step_num = $idx + 1;
                        $clean_line = preg_replace('/^step\s*\d+\s*[:\-\.]\s*/i', '', $line);
                        $arr[] = ['step' => $step_num, 'text' => $clean_line];
                        $order[] = (string)$step_num;
                    }
                    $steps_data = json_encode($arr);
                    $correct_answer = implode('-', $order);
                    $points = count($arr);
                } else {
                    $order = [];
                    foreach ($decoded as $idx => $s) {
                        $step_num = $s['step'] ?? ($idx + 1);
                        $order[] = (string)$step_num;
                    }
                    $correct_answer = implode('-', $order);
                    $points = count($decoded);
                }
            }
            if ($qid > 0) {
                $cols = 'question_text=?, qtype=?, option_a=?, option_b=?, option_c=?, option_d=?, steps_data=?, correct_answer=?, points=?';
                $params = [$text, $qtype, $oa ?: null, $ob ?: null, $oc ?: null, $od ?: null, $steps_data ?: null, $correct_answer, $points];
                foreach ($imgSet as $col => $val) { $cols .= ", $col=?"; $params[] = $val; }
                $params[] = $qid; $params[] = $exam_id;
                $st = db()->prepare("UPDATE questions SET $cols WHERE id=? AND exam_id=?");
                $st->execute($params);

                // Always re-score the exam's submitted attempts. This is
                // idempotent — attempts whose stored marks already match are
                // not written and not counted — and it also self-heals scores
                // left stale by edits made before this feature existed (or by
                // an answer that was already the stored value).
                $regraded = regrade_exam_attempts($exam_id);
                set_flash('Question updated.' . ($regraded ? " Scores recalculated for $regraded submitted attempt(s)." : '') . $imgNote);
            } else {
                $st = db()->prepare('SELECT COALESCE(MAX(sort_order),0)+1 n FROM questions WHERE exam_id=?');
                $st->execute([$exam_id]); $n = $st->fetch()['n'];
                $cols = 'exam_id, question_text, qtype, option_a, option_b, option_c, option_d, steps_data, correct_answer, points, sort_order';
                $marks = '?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?';
                $params = [$exam_id, $text, $qtype, $oa ?: null, $ob ?: null, $oc ?: null, $od ?: null, $steps_data ?: null, $correct_answer, $points, $n];
                foreach ($imgSet as $col => $val) { $cols .= ", $col"; $marks .= ', ?'; $params[] = $val; }
                $st = db()->prepare("INSERT INTO questions ($cols) VALUES ($marks)");
                $st->execute($params);
                set_flash('Question added.' . $imgNote);
            }
        }
        header("Location: teacher_questions.php?exam_id=$exam_id"); exit;
    }
    if ($action === 'delete') {
        $st = db()->prepare('DELETE FROM questions WHERE id=? AND exam_id=?');
        $st->execute([(int)$_POST['qid'], $exam_id]);
        $regraded = regrade_exam_attempts($exam_id);
        set_flash('Question deleted.' . ($regraded ? " Scores recalculated for $regraded submitted attempt(s)." : ''));
        header("Location: teacher_questions.php?exam_id=$exam_id"); exit;
    }
    if ($action === 'regrade') {
        // One-click repair: re-score every submitted attempt of this exam
        // (idempotent — already-correct attempts are left untouched).
        $regraded = regrade_exam_attempts($exam_id);
        set_flash($regraded
            ? "Scores recalculated for $regraded submitted attempt(s)."
            : 'Scores were already up to date — nothing to recalculate.');
        header("Location: teacher_questions.php?exam_id=$exam_id"); exit;
    }
}

$st = db()->prepare('SELECT * FROM questions WHERE exam_id=? ORDER BY sort_order, id');
$st->execute([$exam_id]); $questions = $st->fetchAll();
$title = 'Questions: ' . $exam['title'];
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <p class="hint">Exam: <b><?= e($exam['title']) ?></b> · <?= count($questions) ?> question(s) ·
  <a href="teacher_import.php?exam_id=<?= $exam_id ?>">Import from Word (.docx)</a> ·
  <a href="teacher_exams.php">Back to exams</a></p>
  <form method="post" style="margin:8px 0 0" onsubmit="return confirm('Recalculate all student scores for this exam now?')">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="regrade">
    <input type="hidden" name="exam_id" value="<?= $exam_id ?>">
    <button class="btn small" type="submit">↻ Recalculate student scores</button>
    <small class="hint">Re-scores every submitted attempt against the current correct answers (safe to run any time; already-correct scores are untouched).</small>
  </form>
</div>
<div class="card">
  <h3 style="margin-top:0"><?= $edit ? 'Edit question #' . $edit['id'] : 'Add question' ?></h3>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="exam_id" value="<?= $exam_id ?>">
    <input type="hidden" name="qid" value="<?= (int)($edit['id'] ?? 0) ?>">
    <label>Question</label><textarea name="question_text" required><?= e($edit['question_text'] ?? '') ?></textarea>
    <label>Question image <small class="hint">(optional — diagram, chart, photo; JPEG/PNG/GIF/WebP up to 8 MB, automatically compressed to fit 2 MB)</small></label>
    <input type="file" name="img_question" accept="image/*">
    <?php if (!empty($edit['question_image'])): ?>
    <div class="img-current"><?= qimg_html($edit['question_image'], 'Question image') ?>
      <label><input type="checkbox" name="del_img_question" value="1"> Remove image</label></div>
    <?php endif; ?>
    <div class="grid two">
      <div><label>Type</label><select name="qtype" id="qtype">
        <?php foreach (['mcq'=>'Multiple choice (A–D)','truefalse'=>'True / False','identification'=>'Identification (typed answer)','essay'=>'Essay (manual grading)','arrangingsteps'=>'Arranging Steps'] as $k => $v): ?>
          <option value="<?= $k ?>" <?= (($edit['qtype'] ?? 'mcq') === $k) ? 'selected' : '' ?>><?= $v ?></option>
        <?php endforeach; ?>
      </select></div>
      <div><label>Points</label><input type="number" name="points" min="1" value="<?= e($edit['points'] ?? 1) ?>"></div>
    </div>
    <div id="mcq-opts">
      <div class="grid two">
        <?php foreach (['a', 'b', 'c', 'd'] as $ok_): ?>
        <div>
          <label>Option <?= strtoupper($ok_) ?></label>
          <input type="text" name="option_<?= $ok_ ?>" value="<?= e($edit['option_' . $ok_] ?? '') ?>">
          <input type="file" name="img_<?= $ok_ ?>" accept="image/*" title="Optional image for this choice">
          <?php if (!empty($edit['option_' . $ok_ . '_image'])): ?>
          <div class="img-current"><?= qimg_html($edit['option_' . $ok_ . '_image'], 'Option ' . strtoupper($ok_), 'opt-img') ?>
            <label><input type="checkbox" name="del_img_<?= $ok_ ?>" value="1"> Remove image</label></div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div id="correct_row">
    <label>Correct answer <small class="hint">(mcq: A/B/C/D · truefalse: True/False · identification: exact text · essays need none · arrangingsteps: JSON sequence)</small></label>
    <input type="text" name="correct_answer" id="correct_answer" value="<?= e($edit['correct_answer'] ?? '') ?>">
    </div>
    <div id="arrangingsteps-steps" style="display:none;">
      <label>Steps <small class="hint">(JSON array of step objects with "text" field, e.g. [{"text": "Step 1"}, {"text": "Step 2"}]</small></label>
      <textarea name="steps_data" id="steps_data" rows="8" placeholder='{"text": "Step 1", ...}'><?= e($edit['steps_data'] ?? '') ?></textarea>
    </div>
    <div class="btnrow"><button class="btn" type="submit"><?= $edit ? 'Save' : 'Add' ?></button>
    <?php if ($edit): ?><a class="btn ghost" href="teacher_questions.php?exam_id=<?= $exam_id ?>">Cancel</a><?php endif; ?></div>
  </form>
</div>
<?php     $i = 1; foreach ($questions as $q): ?>
<div class="q">
  <h3><?= $i++ ?>. <?= ebr($q['question_text']) ?> <small class="hint">[<?= e($q['qtype']) ?> · <?= $q['points'] ?> pt(s)]</small></h3>
  <?= qimg_html($q['question_image'] ?? null, 'Question image') ?>
  <?php if ($q['qtype'] === 'mcq'): ?>
    <div class="hint">
      <?php foreach (['a', 'b', 'c', 'd'] as $ok_): $ov = $q['option_' . $ok_]; $oimg = $q['option_' . $ok_ . '_image'] ?? null; if (($ov === null || $ov === '') && qimg_uri($oimg) === null) continue; ?>
      <div><?= strtoupper($ok_) ?>. <?= ebr($ov) ?><?= qimg_html($oimg, 'Option ' . strtoupper($ok_), 'opt-img') ?></div>
      <?php endforeach; ?>
      <div><b>Answer: <?= e($q['correct_answer']) ?></b></div>
    </div>
  <?php elseif ($q['qtype'] === 'arrangingsteps'): ?>
    <div class="hint">Steps:<br>
      <?php
      $steps = json_decode($q['steps_data'] ?? '[]', true);
      if (is_array($steps) && !empty($steps)):
        foreach ($steps as $index => $step):
          $step_num = $index + 1;
          $step_text = $step['text'] ?? '';
          echo "Step {$step_num}: " . e($step_text) . "<br>";
        endforeach;
      endif;
      ?>
      <b>Correct order: <?= e($q['correct_answer']) ?></b>
    </div>
  <?php else: ?>
    <div class="hint">Answer: <b><?= e($q['correct_answer']) ?></b></div>
  <?php endif; ?>
  <div class="btnrow">
    <a class="btn small ghost" href="teacher_questions.php?exam_id=<?= $exam_id ?>&qedit=<?= $q['id'] ?>">Edit</a>
    <form method="post" style="display:inline" onsubmit="return confirm('Delete this question?')">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="exam_id" value="<?= $exam_id ?>">
      <input type="hidden" name="qid" value="<?= $q['id'] ?>">
      <button class="btn small danger" type="submit">Delete</button>
    </form>
  </div>
</div>
<?php endforeach; ?>
<script>
(function () {
  var t = document.getElementById('qtype'), row = document.getElementById('correct_row'),
      inp = document.getElementById('correct_answer'), stepsDiv = document.getElementById('arrangingsteps-steps');
  function sync() {
    var essay = t.value === 'essay';
    var arranging = t.value === 'arrangingsteps';
    row.style.display = (essay || arranging) ? 'none' : '';
    if (stepsDiv) stepsDiv.style.display = arranging ? '' : 'none';
    inp.required = !essay && !arranging;
    if (essay) inp.value = '';
  }
  t.addEventListener('change', sync); sync();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
