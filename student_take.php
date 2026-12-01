<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
ensure_anti_cheat();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
$flag_ok = function_exists('has_remedial_flag') && has_remedial_flag();
require_once __DIR__ . '/includes/settings.php';
ensure_per_student_retake();
$user = require_role('student');

$exam_id = (int)($_GET['exam_id'] ?? $_POST['exam_id'] ?? 0);
if (has_per_student_retake()) {
    $st = db()->prepare("SELECT * FROM exams WHERE id=? AND status='published' AND ((section_id IS NULL AND NOT EXISTS (SELECT 1 FROM exam_students es2 WHERE es2.exam_id=exams.id)) OR section_id=? OR EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=exams.id AND es.student_id=?))");
} else {
    $st = db()->prepare("SELECT * FROM exams WHERE id=? AND status='published' AND (section_id IS NULL OR section_id=? OR EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=exams.id AND es.student_id=?))");
}
$st->execute([$exam_id, $user['section_id'], $user['id']]);
$exam = $st->fetch();
if (!$exam) { set_flash('Exam not available.'); header('Location: student_exams.php'); exit; }

$st = db()->prepare('SELECT * FROM questions WHERE exam_id=? ORDER BY sort_order, id');
$st->execute([$exam_id]); $questions = $st->fetchAll();
if (!$questions) { set_flash('This exam has no questions yet.'); header('Location: student_exams.php'); exit; }

// Latest attempt first: resume in-progress retake instead of spawning duplicates.
$st = db()->prepare('SELECT * FROM attempts WHERE exam_id=? AND student_id=? ORDER BY id DESC');
$st->execute([$exam_id, $user['id']]);
$attempt = $st->fetch();

// Retake permission: global legacy flag OR per-student remedial grant.
// Only students on the teacher's remedial list (exam_students.allow_retake=1)
// may retake; others are blocked even if they guess the URL.
$assigned_retake = 0;
if (has_per_student_retake()) {
    try {
        $rst = db()->prepare('SELECT MAX(allow_retake) FROM exam_students WHERE exam_id=? AND student_id=?');
        $rst->execute([$exam_id, $user['id']]);
        $assigned_retake = (int)($rst->fetchColumn() ?? 0);
    } catch (Throwable $e) { $assigned_retake = 0; }
}
$allow_retake = !empty($exam['allow_retake']) || !empty($assigned_retake);
$shuffle = !empty($exam['shuffle_questions']);
$is_remedial_view = is_remedial_assignee($exam_id, (int)$user['id']);
// Anti-cheat: admin-switchable (Admin → Settings). OFF = no tracking at all.
$anti_cheat = anti_cheat_tab_switch();

if ($attempt && $attempt['submitted_at'] !== null) {
    if (!$allow_retake) {
        set_flash('You already submitted this exam.'); header('Location: student_scores.php'); exit;
    }
    // Remedial is one-sitting only: once a remedial attempt has been
    // submitted, no further attempt is allowed on this exam — even when a
    // retake grant is still in place.
    if ($flag_ok) {
        try {
            $rst = db()->prepare('SELECT 1 FROM attempts WHERE exam_id=? AND student_id=? AND submitted_at IS NOT NULL AND is_remedial=1');
            $rst->execute([$exam_id, $user['id']]);
            $remedial_done = (bool)$rst->fetchColumn();
        } catch (Throwable $e) { $remedial_done = false; }
        if ($remedial_done) {
            set_flash('You have already taken the remedial for this exam. Only one remedial is allowed.');
            header('Location: student_scores.php'); exit;
        }
    }
    // Retake allowed: create NEW attempt, keep old one intact
    $total = array_sum(array_column($questions, 'points'));
    $seed = $shuffle ? mt_rand(1, 2147483647) : null;
    $st = db()->prepare('INSERT INTO attempts (exam_id, student_id, total, shuffle_seed) VALUES (?, ?, ?, ?)');
    $st->execute([$exam_id, $user['id'], $total, $seed]);
    $attempt_id = (int)db()->lastInsertId();
    $started = time();
} else {
    if (!$attempt) {
        $total = array_sum(array_column($questions, 'points'));
        $seed = $shuffle ? mt_rand(1, 2147483647) : null;
        $st = db()->prepare('INSERT INTO attempts (exam_id, student_id, total, shuffle_seed) VALUES (?, ?, ?, ?)');
        $st->execute([$exam_id, $user['id'], $total, $seed]);
        $attempt_id = (int)db()->lastInsertId();
        $started = time();
    } else {
        $attempt_id = (int)$attempt['id'];
        $started = strtotime($attempt['started_at']);
        if ($shuffle && empty($attempt['shuffle_seed'])) {
            $seed = mt_rand(1, 2147483647);
            db()->prepare('UPDATE attempts SET shuffle_seed=? WHERE id=?')->execute([$seed, $attempt_id]);
        }
    }
}

$elapsed = time() - $started;
$time_limit_seconds = $exam['time_limit_minutes'] * 60;
$remain = max(0, $time_limit_seconds - $elapsed);

// Auto-submit if time expired (server-side)
if ($elapsed >= $time_limit_seconds && empty($attempt['submitted_at'])) {
    // Auto-submit with empty answers
    $score = 0; $total = array_sum(array_column($questions, 'points'));
    $needs_grading = 0;
    $ins = db()->prepare('INSERT INTO answers (attempt_id, question_id, student_answer, is_correct, points_earned) VALUES (?, ?, ?, ?, ?)');
    foreach ($questions as $q) {
        $ins->execute([$attempt_id, $q['id'], null, 0, 0]);
    }
    if ($flag_ok) {
        $st = db()->prepare('UPDATE attempts SET score=?, total=?, percentage=?, submitted_at=NOW(), needs_grading=?, is_remedial=? WHERE id=?');
        $st->execute([0, $total, 0, 0, is_remedial_assignee($exam_id, (int)$user['id']) ? 1 : 0, $attempt_id]);
    } else {
        $st = db()->prepare('UPDATE attempts SET score=?, total=?, percentage=?, submitted_at=NOW(), needs_grading=? WHERE id=?');
        $st->execute([0, $total, 0, 0, $attempt_id]);
    }
    set_flash('Time limit exceeded. Your exam has been auto-submitted.');
    header('Location: student_scores.php'); exit;
}

if ($shuffle) {
    // Use the current attempt's shuffle_seed (new attempt for retakes)
    $current_attempt = db()->prepare('SELECT shuffle_seed FROM attempts WHERE id=?');
    $current_attempt->execute([$attempt_id]);
    $seed = $current_attempt->fetchColumn() ?? mt_rand(1, 2147483647);
    mt_srand($seed);
    shuffle($questions);
}

// Keep session alive during exam
if (session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION['last_activity'] = time();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    
    // Rate limiting: max 1 submit per 10 seconds per student
    $rate_key = 'exam_submit_' . $user['id'] . '_' . $exam_id;
    $last_submit = (int)($_SESSION[$rate_key] ?? 0);
    if (time() - $last_submit < 10) {
        set_flash('Please wait before submitting again.');
        header('Location: student_take.php?exam_id=' . $exam_id); exit;
    }
    $_SESSION[$rate_key] = time();
    
    // Check if time exceeded (still save answers — don't throw away student work)
    $elapsed = time() - $started;
    $time_limit_seconds = $exam['time_limit_minutes'] * 60;
    $late = $elapsed > $time_limit_seconds;
    
    $score = 0; $total = array_sum(array_column($questions, 'points'));
    $needs_grading = 0;
    $ins = db()->prepare('INSERT INTO answers (attempt_id, question_id, student_answer, is_correct, points_earned) VALUES (?, ?, ?, ?, ?)');
    db()->prepare('DELETE FROM answers WHERE attempt_id=?')->execute([$attempt_id]);
    foreach ($questions as $q) {
        $ans = trim($_POST['q_' . $q['id']] ?? '');
        $correct = false;
        if ($q['qtype'] === 'essay') {
            $needs_grading = 1;
            $earned = 0; // Essays get 0 until teacher grades
        } elseif ($q['qtype'] === 'mcq') {
            $correct = (strtoupper(substr($ans, 0, 1)) === strtoupper($q['correct_answer']));
            $earned = $correct ? $q['points'] : 0;
        } elseif ($q['qtype'] === 'truefalse') {
            $correct = (strtolower($ans) === strtolower($q['correct_answer']));
            $earned = $correct ? $q['points'] : 0;
        } elseif ($q['qtype'] === 'arrangingsteps') {
            $submitted = array_values(array_filter(array_map('trim', explode('-', $ans))));
            $correct_seq = array_values(array_filter(array_map('trim', explode('-', trim($q['correct_answer'])))));
            $matches = 0;
            $total_steps = count($correct_seq);
            for ($i = 0; $i < min(count($submitted), $total_steps); $i++) {
                if ($submitted[$i] === $correct_seq[$i]) $matches++;
            }
            $correct = $total_steps > 0 && $matches === $total_steps;
            $earned = $total_steps > 0 ? round($q['points'] * ($matches / $total_steps), 2) : 0;
        } else { // identification
            $correct = (strtolower($ans) === strtolower(trim($q['correct_answer'])));
            $earned = $correct ? $q['points'] : 0;
        }
        $score += $earned;
        $ins->execute([$attempt_id, $q['id'], $ans !== '' ? $ans : null, $correct ? 1 : 0, $earned]);
    }
    // Fairness: remedial assignees are capped at the passing score.
    // E.g. passing 12/20, remedial raw 17/20 -> stored 12/20.
    $is_remedial = is_remedial_assignee($exam_id, (int)$user['id']);
    [$score, $pct, $capped] = apply_remedial_cap((float)$score, (float)$total, (float)$exam['passing_percent'], $is_remedial);
    // One remedial sitting only: use up the retake grant, so the Retake
    // button disappears and a second remedial cannot be started.
    if ($is_remedial && has_per_student_retake()) {
        try {
            db()->prepare('UPDATE exam_students SET allow_retake=0 WHERE exam_id=? AND student_id=?')
                ->execute([$exam_id, (int)$user['id']]);
        } catch (Throwable $e) { /* best-effort */ }
    }
    // Anti-cheat: store the tab-switch count reported by the exam page JS.
    $tab_violations = $anti_cheat ? max(0, (int)($_POST['tab_violations'] ?? 0)) : 0;
    $auto_submitted = $anti_cheat && !empty($_POST['auto_submitted']) ? 1 : 0;
    if ($flag_ok) {
        $st = db()->prepare('UPDATE attempts SET score=?, total=?, percentage=?, submitted_at=NOW(), needs_grading=?, tab_violations=?, auto_submitted=?, is_remedial=? WHERE id=?');
        $st->execute([$score, $total, $pct, $needs_grading, $tab_violations, $auto_submitted, $is_remedial ? 1 : 0, $attempt_id]);
    } else {
        $st = db()->prepare('UPDATE attempts SET score=?, total=?, percentage=?, submitted_at=NOW(), needs_grading=?, tab_violations=?, auto_submitted=? WHERE id=?');
        $st->execute([$score, $total, $pct, $needs_grading, $tab_violations, $auto_submitted, $attempt_id]);
    }
    if ($auto_submitted) {
        set_flash("Exam auto-submitted: the student switched tabs/apps $tab_violations time(s). Score: $score/$total ($pct%)." . ($capped ? ' Remedial capped at passing score.' : ''));
    } elseif ($late) {
        set_flash("Exam submitted (late). Your score: $score/$total ($pct%)." . ($capped ? ' Remedial capped at passing score.' : ''));
    } else {
        set_flash($needs_grading ? "Exam submitted. Partial score: $score/$total — essay answers are for checking." . ($capped ? ' Remedial will be capped at passing.' : '')
            : "Exam submitted. Your score: $score/$total ($pct%)." . ($capped ? ' Remedial capped at passing score.' : ''));
    }
    header('Location: student_scores.php'); exit;
}

$title = $exam['title'];
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <p class="hint"><?= e($exam['description'] ?? '') ?></p>
  <span class="timer" id="exam-timer" data-seconds="<?= $remain ?>">⏳ --:--</span>
  <p class="hint">One submission only. Timer auto-submits when time runs out.<?= $shuffle ? ' Questions are shuffled.' : '' ?><?= $allow_retake ? ' Retake allowed.' : '' ?><?= !empty($is_remedial_view) ? ' Remedial score capped at passing (' . e($exam['passing_percent']) . '%).' : '' ?><?= $anti_cheat ? ' <b style="color:var(--bad)">⚠ Anti-cheat active: switching tabs or apps 3 times will auto-submit your exam.</b>' : '' ?></p>
  <div id="cheat-warning" style="display:none;background:#fee2e2;border:2px solid #dc2626;color:#991b1b;padding:12px 16px;border-radius:8px;font-weight:700;margin-top:8px"></div>
</div>
<form method="post" id="exam-form">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="exam_id" value="<?= $exam_id ?>">
  <input type="hidden" name="tab_violations" id="tab-violations" value="0">
  <input type="hidden" name="auto_submitted" id="auto-submitted" value="0">
    <?php $i = 1; foreach ($questions as $q): ?>
  <div class="q">
    <h3><?= $i++ ?>. <?= ebr($q['question_text']) ?> <small class="hint">(<?= $q['points'] ?> pt)</small></h3>
    <?php if ($q['qtype'] === 'mcq'): ?>
      <?php foreach (['A' => $q['option_a'], 'B' => $q['option_b'], 'C' => $q['option_c'], 'D' => $q['option_d']] as $L => $opt): ?>
        <?php if ($opt !== null && $opt !== ''): ?>
        <label class="opt"><input type="radio" name="q_<?= $q['id'] ?>" value="<?= $L ?>" required> <b><?= $L ?>.</b> <?= ebr($opt) ?></label>
        <?php endif; ?>
      <?php endforeach; ?>
    <?php elseif ($q['qtype'] === 'truefalse'): ?>
      <label class="opt"><input type="radio" name="q_<?= $q['id'] ?>" value="True" required> True</label>
      <label class="opt"><input type="radio" name="q_<?= $q['id'] ?>" value="False" required> False</label>
    <?php elseif ($q['qtype'] === 'essay'): ?>
      <textarea name="q_<?= $q['id'] ?>" placeholder="Write your answer here" required rows="5"></textarea>
    <?php elseif ($q['qtype'] === 'arrangingsteps'): ?>
      <div class="hint" style="margin-bottom:10px">Steps (drag or use ▲/▼ buttons to reorder into correct sequence):</div>
      <div class="arranging-steps-container" data-question-id="<?= $q['id'] ?>" style="display:flex;flex-direction:column;gap:6px">
        <?php
        $steps = json_decode($q['steps_data'] ?? '[]', true);
        if (is_array($steps) && !empty($steps)) {
            foreach ($steps as $idx => &$s) {
                if (!isset($s['step'])) $s['step'] = $idx + 1;
            }
            unset($s);
            // Always randomize arranging steps for students (deterministic per attempt & question)
            $step_seed = (int)($attempt['shuffle_seed'] ?? mt_rand(1, 1000000)) + (int)$q['id'];
            mt_srand($step_seed);
            shuffle($steps);
        }
        $initial_order = [];
        if (is_array($steps) && !empty($steps)):
          foreach ($steps as $index => $step):
            $orig_num = $step['step'] ?? ($index + 1);
            $step_text = $step['text'] ?? '';
            $initial_order[] = (string)$orig_num;
        ?>
          <div class="step-item" data-step="<?= $orig_num ?>" draggable="true" style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#f8fafc;border:1px solid var(--line);border-radius:8px;cursor:grab;user-select:none">
            <div><span class="step-text"><b><?= e($step_text) ?></b></span></div>
            <div style="display:flex;gap:4px">
              <button type="button" class="btn small ghost step-up" style="padding:2px 8px">▲</button>
              <button type="button" class="btn small ghost step-down" style="padding:2px 8px">▼</button>
            </div>
          </div>
        <?php endforeach; endif; ?>
        <input type="hidden" name="q_<?= $q['id'] ?>" value="<?= implode('-', $initial_order) ?>" required>
      </div>
      <div class="hint" style="margin-top:5px; font-size:0.9em">Arrange steps in the correct chronological or logical order.</div>
    <?php else: ?>
      <input type="text" name="q_<?= $q['id'] ?>" placeholder="Type your answer" required>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <div class="card"><button class="btn ok" type="submit" onclick="return confirm('Submit your answers now?')">Submit Exam</button></div>
</form>
<script>
// Session heartbeat: ping server every 5 min to prevent session timeout during exam
(function() {
  setInterval(function() {
    fetch(window.location.href, { method: 'HEAD', credentials: 'same-origin' });
  }, 300000);
})();

// Arranging steps: Drag & drop + Up/Down buttons + auto-update hidden input
(function() {
  document.addEventListener('DOMContentLoaded', function() {
    function updateOrder(container) {
      const items = Array.from(container.querySelectorAll('.step-item'));
      const order = items.map(item => item.dataset.step).join('-');
      const input = container.querySelector('input[type="hidden"][name^="q_"]');
      if (input) input.value = order;
    }

    // Initialize all containers
    document.querySelectorAll('.arranging-steps-container').forEach(function(container) {
      updateOrder(container);

      // Up/Down button handlers
      container.addEventListener('click', function(e) {
        const btn = e.target.closest('button');
        if (!btn) return;
        const item = btn.closest('.step-item');
        if (!item) return;
        if (btn.classList.contains('step-up')) {
          const prev = item.previousElementSibling;
          if (prev && prev.classList.contains('step-item')) {
            item.parentNode.insertBefore(item, prev);
            updateOrder(container);
          }
        } else if (btn.classList.contains('step-down')) {
          const next = item.nextElementSibling;
          if (next && next.classList.contains('step-item')) {
            next.after(item);
            updateOrder(container);
          }
        }
      });
    });

    let draggedItem = null;
    document.addEventListener('dragstart', function(e) {
      const item = e.target.closest('.step-item');
      if (item) {
        draggedItem = item;
        item.style.opacity = '0.5';
      }
    });
    document.addEventListener('dragend', function(e) {
      const item = e.target.closest('.step-item');
      if (item) {
        item.style.opacity = '';
        draggedItem = null;
      }
    });
    document.addEventListener('dragover', function(e) {
      e.preventDefault();
    });
    document.addEventListener('drop', function(e) {
      e.preventDefault();
      if (draggedItem) {
        const target = e.target.closest('.step-item');
        if (target && draggedItem !== target) {
          const container = target.parentNode;
          const items = Array.from(container.querySelectorAll('.step-item'));
          const draggedIndex = items.indexOf(draggedItem);
          const targetIndex = items.indexOf(target);
          if (draggedIndex < targetIndex) {
            target.after(draggedItem);
          } else {
            target.before(draggedItem);
          }
          updateOrder(container);
        }
      }
    });
  });
})();

<?php if ($anti_cheat): ?>
// Anti-cheat: count tab switches / app switches / minimize. 3 strikes = auto-submit.
// Counts only actual switches (a 3-second cooldown merges blur+visibilitychange
// that fire together for a single Alt+Tab, and ignores DevTools-click blips).
(function() {
  document.addEventListener('DOMContentLoaded', function() {
    var MAX_STRIKES = 3;
    var COOLDOWN_MS = 3000;
    var strikes = 0;
    var lastStrike = 0;
    var submitting = false;
    var warnBox = document.getElementById('cheat-warning');
    var vField = document.getElementById('tab-violations');
    var aField = document.getElementById('auto-submitted');
    var form = document.getElementById('exam-form');
    if (!form) return;

    function strike(source) {
      if (submitting) return;
      var now = Date.now();
      if (now - lastStrike < COOLDOWN_MS) return; // same switch, multiple events
      lastStrike = now;
      strikes++;
      if (vField) vField.value = strikes;
      if (strikes >= MAX_STRIKES) {
        submitting = true;
        if (warnBox) {
          warnBox.style.display = 'block';
          warnBox.innerHTML = '🚫 Your exam is being submitted automatically because you switched tabs or apps ' + MAX_STRIKES + ' times.';
        }
        if (aField) aField.value = '1';
        // Bypasses the confirm() and required-field validation.
        HTMLFormElement.prototype.submit.call(form);
      } else if (warnBox) {
        warnBox.style.display = 'block';
        warnBox.innerHTML = '⚠️ Warning ' + strikes + ' of ' + MAX_STRIKES + ': Do not switch tabs, apps, or minimize the window. Your exam will auto-submit on the next violation.';
      }
    }

    document.addEventListener('visibilitychange', function() {
      if (document.visibilityState === 'hidden') strike('visibility');
    });
    window.addEventListener('blur', function() { strike('blur'); });
  });
})();
<?php endif; ?>
</script>