<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/backup.php';   // pulls in includes/qimages.php
$user = require_role('teacher');
ensure_question_images();   // backup reads/writes the question image columns
// The restore carries results, so every column an attempt uses must exist
// before it is written (the same guards student_take.php relies on).
ensure_anti_cheat();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
ensure_per_student_retake();
ensure_subjects();

$sections = visible_sections((int)$user['id']);
$subjects = db()->query('SELECT id, name FROM subjects ORDER BY LOWER(name)')->fetchAll();
$subject_ids = array_map('intval', array_column($subjects, 'id'));
$show_new = isset($_GET['action']) && $_GET['action'] === 'new';
$edit = null;
if (isset($_GET['edit'])) {
    $st = db()->prepare('SELECT * FROM exams WHERE id=? AND teacher_id=?');
    $st->execute([(int)$_GET['edit'], $user['id']]); $edit = $st->fetch();
    $show_new = (bool)$edit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // post_max_size swallows $_POST AND $_FILES whole, which the CSRF check
    // below would then report as a bogus "session expired". A real form from
    // this page always carries csrf + action, so an empty body with bytes on
    // the wire can only mean the upload blew the limit.
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        set_flash('That upload is too large for the server (limit 48 MB).');
        header('Location: teacher_exams.php'); exit;
    }
    check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $sec = (int)($_POST['section_id'] ?? 0);
        $subj = (int)($_POST['subject_id'] ?? 0);
        $limit = max(1, (int)($_POST['time_limit_minutes'] ?? 60));
        $pass = min(100, max(0, (float)($_POST['passing_percent'] ?? 50)));
        $status = in_array($_POST['status'] ?? '', ['draft','published','closed'], true) ? $_POST['status'] : 'draft';
        $shuffle = 0;
        $retake = 0;
        
        // Validate section assignment - teacher can only assign exams to sections they're assigned to
        $allowed_section_ids = array_column($sections, 'id');
        if ($sec !== 0 && !in_array($sec, $allowed_section_ids, true)) {
            set_flash('You can only assign exams to sections assigned to you.');
            header('Location: teacher_exams.php'); exit;
        }
        // Subjects come from the dropdown; an id that is not on the list is
        // ignored rather than written (it would trip the foreign key).
        if ($subj !== 0 && !in_array($subj, $subject_ids, true)) $subj = 0;
        
        if ($title === '') set_flash('Exam title is required.');
        else {
            if ($id > 0) {
                $st = db()->prepare('UPDATE exams SET title=?, description=?, section_id=?, subject_id=?, time_limit_minutes=?, passing_percent=?, status=?, shuffle_questions=?, allow_retake=? WHERE id=? AND teacher_id=?');
                $st->execute([$title, $desc ?: null, $sec ?: null, $subj ?: null, $limit, $pass, $status, $shuffle, $retake, $id, $user['id']]);
                set_flash('Exam updated.');
            } else {
                $st = db()->prepare('INSERT INTO exams (title, description, teacher_id, section_id, subject_id, time_limit_minutes, passing_percent, status, shuffle_questions, allow_retake) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $st->execute([$title, $desc ?: null, $user['id'], $sec ?: null, $subj ?: null, $limit, $pass, $status, $shuffle, $retake]);
                $id = (int)db()->lastInsertId();
                set_flash('Exam created. Now add questions.');
                header("Location: teacher_questions.php?exam_id=$id"); exit;
            }
        }
        header('Location: teacher_exams.php'); exit;
    }
    if ($action === 'delete') {
        $st = db()->prepare('DELETE FROM exams WHERE id=? AND teacher_id=?');
        $st->execute([(int)$_POST['id'], $user['id']]);
        set_flash('Exam deleted.');
        header('Location: teacher_exams.php'); exit;
    }
    if ($action === 'backup_import') {
        // (An upload over post_max_size is caught before check_csrf() above.)
        $f = $_FILES['backup_file'] ?? null;
        $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) set_flash('Choose a backup (.json) file first.');
        elseif ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) set_flash('That file is too large for the server (backup limit 40 MB — if this file is smaller, PHP\'s upload_max_filesize is set lower).');
        elseif ($err !== UPLOAD_ERR_OK) set_flash('Upload failed (error ' . $err . ').');
        elseif ((int)($f['size'] ?? 0) > BACKUP_MAX_BYTES) set_flash('Backup files are limited to 40 MB.');
        elseif (!is_uploaded_file($f['tmp_name'] ?? '')) set_flash('Upload failed.');
        else {
            $json = file_get_contents($f['tmp_name']);
            [$perr, $parsed, $pstats] = backup_parse($json === false ? '' : $json);
            if ($perr !== null) {
                set_flash($perr);
            } else {
                $res = backup_import($parsed, (int)$user['id'], backup_section_map((int)$user['id']));
                if ($res['error'] !== null) {
                    set_flash($res['error']);
                } else {
                    $msg = 'Backup imported: ' . $res['exams'] . ' exam(s), ' . $res['questions']
                        . ' question(s), ' . $res['assignments'] . ' assignment(s) and '
                        . $res['results'] . ' result(s) added as NEW drafts — nothing already here was changed.';
                    if ($res['no_section']) $msg .= ' ' . $res['no_section']
                        . ' exam(s) had no matching section here and are open to all sections.';
                    if ($res['subjects_created']) $msg .= ' ' . $res['subjects_created']
                        . ' subject(s) not on this server were added to the subject list.';
                    if ($res['missing_students']) $msg .= ' ' . $res['missing_students']
                        . ' student(s) in the file do not exist here, so their assignments and results were skipped.';
                    if ($pstats['dropped_images']) $msg .= ' ' . $pstats['dropped_images']
                        . ' unreadable image(s) were skipped.';
                    set_flash($msg);
                }
            }
        }
        header('Location: teacher_exams.php'); exit;
    }
}

// Backup download: ?backup=all (every exam this teacher owns) or
// ?backup=exam&exam_id=N (just one). Read-only, so no CSRF token needed.
if (isset($_GET['backup'])) {
    $mode = (string)$_GET['backup'];
    $only = null;
    $examTitle = null;
    if ($mode === 'exam') {
        $only = (int)($_GET['exam_id'] ?? 0);
        $st = db()->prepare('SELECT title FROM exams WHERE id=? AND teacher_id=?');
        $st->execute([$only, (int)$user['id']]);
        if (!($row = $st->fetch())) {
            set_flash('Exam not found.');
            header('Location: teacher_exams.php'); exit;
        }
        $examTitle = (string)$row['title'];
    } elseif ($mode !== 'all') {
        header('Location: teacher_exams.php'); exit;
    }
    backup_stream((int)$user['id'], (string)$user['username'], $only, $examTitle);
    exit;
}

// Subject filter: 0 = all subjects, -1 = Unspecified (no subject tagged),
// >0 = that one subject. Kept server-side so the list and the printed/filtered
// view can never disagree about which exams are shown.
$subFilter = (int)($_GET['subject_id'] ?? 0);
$sql = "SELECT e.*, s.name AS section_name, sub.name AS subject_name,
    (SELECT COUNT(*) FROM questions q WHERE q.exam_id=e.id) AS qcount,
    (SELECT COUNT(DISTINCT a.student_id) FROM attempts a WHERE a.exam_id=e.id AND a.submitted_at IS NOT NULL) AS takers
    FROM exams e LEFT JOIN sections s ON s.id=e.section_id LEFT JOIN subjects sub ON sub.id=e.subject_id
    WHERE e.teacher_id=?";
$params = [$user['id']];
if ($subFilter === -1) {
    $sql .= ' AND e.subject_id IS NULL';
} elseif ($subFilter > 0) {
    $sql .= ' AND e.subject_id=?';
    $params[] = $subFilter;
}
$sql .= ' ORDER BY e.created_at DESC';
$st = db()->prepare($sql);
$st->execute($params);
$exams = $st->fetchAll();
$title = 'My Exams';
include __DIR__ . '/includes/header.php';
?>
<?php if ($show_new || $edit): ?>
<div class="card">
  <h3 style="margin-top:0"><?= $edit ? 'Edit exam' : 'Create exam' ?></h3>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <label>Title</label><input type="text" name="title" required value="<?= e($edit['title'] ?? '') ?>">
    <label>Description</label><textarea name="description"><?= e($edit['description'] ?? '') ?></textarea>
    <div class="grid two">
      <div><label>Section (blank = all sections)</label><select name="section_id">
        <option value="0">All sections</option>
        <?php foreach ($sections as $s): ?><option value="<?= $s['id'] ?>" <?= (($edit['section_id'] ?? 0) == $s['id']) ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Subject (admin's list)</label><select name="subject_id">
        <option value="0">Unspecified</option>
        <?php foreach ($subjects as $sub): ?><option value="<?= $sub['id'] ?>" <?= ((int)($edit['subject_id'] ?? 0) === (int)$sub['id']) ? 'selected' : '' ?>><?= e($sub['name']) ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Time limit (minutes)</label><input type="number" name="time_limit_minutes" min="1" value="<?= e($edit['time_limit_minutes'] ?? 60) ?>"></div>
      <div><label>Passing %</label><input type="number" name="passing_percent" min="0" max="100" step="0.01" value="<?= e($edit['passing_percent'] ?? 50) ?>"></div>
      <div><label>Status</label><select name="status">
        <?php foreach (['draft'=>'Draft (hidden)','published'=>'Published (students can take)','closed'=>'Closed'] as $k => $v): ?>
          <option value="<?= $k ?>" <?= (($edit['status'] ?? 'draft') === $k) ? 'selected' : '' ?>><?= $v ?></option>
        <?php endforeach; ?>
      </select></div>
    </div>
    <div class="btnrow"><button class="btn" type="submit">Save exam</button><a class="btn ghost" href="teacher_exams.php">Cancel</a></div>
  </form>
</div>
<?php else: ?>
<div class="card" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <a class="btn" href="teacher_exams.php?action=new">+ Create Exam</a>
  <a class="btn ghost" href="teacher_exams.php?backup=all" title="Download every exam you own — questions, images and results — as one .json file">⬇ Backup all</a>
  <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0"
        onsubmit="return backupImportCheck(this)">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="backup_import">
    <input type="file" name="backup_file" accept=".json,application/json" required title="A .json file exported from this page">
    <button class="btn ghost" type="submit" title="Adds every exam in the file as NEW drafts — nothing already here is changed">Import backup</button>
  </form>
  <input type="text" id="exam-search" placeholder="Search exams (title, section, subject, status)..." style="flex:1;min-width:200px" autocomplete="off">
  <form method="get" style="display:flex;gap:6px;align-items:center;margin:0" title="Show only exams in one subject">
    <select name="subject_id">
      <option value="0">All subjects</option>
      <option value="-1" <?= $subFilter === -1 ? 'selected' : '' ?>>Unspecified</option>
      <?php foreach ($subjects as $sub): ?><option value="<?= $sub['id'] ?>" <?= $subFilter === (int)$sub['id'] ? 'selected' : '' ?>><?= e($sub['name']) ?></option><?php endforeach; ?>
    </select>
    <button class="btn ghost small" type="submit">Filter</button>
  </form>
</div>
<?php endif; ?>

<div class="card"><div class="table-wrap"><table>
  <tr><th>Exam</th><th>Section</th><th>Subject</th><th>Qs</th><th>Takers</th><th>Status</th><th>Actions</th></tr>
  <tbody id="exams-tbody">
  <?php foreach ($exams as $x): ?>
  <tr class="exam-row">
    <td><b><?= e($x['title']) ?></b><br><small class="hint"><?= e(mb_strimwidth($x['description'] ?? '', 0, 80, '…')) ?> · <?= $x['time_limit_minutes'] ?> min</small></td>
    <td><?= e($x['section_name'] ?? 'All') ?></td>
    <td><?= e($x['subject_name'] ?? 'Unspecified') ?></td><td><?= $x['qcount'] ?></td><td><?= $x['takers'] ?></td>
    <td><span class="badge b-<?= e($x['status']) ?>"><?= e($x['status']) ?></span></td>
    <td><div class="btnrow" style="margin:0">
      <a class="btn small" href="teacher_questions.php?exam_id=<?= $x['id'] ?>">Questions</a>
      <a class="btn small ghost" href="teacher_import.php?exam_id=<?= $x['id'] ?>">Import Word</a>
      <a class="btn small ghost" href="teacher_exams.php?edit=<?= $x['id'] ?>">Edit</a>
      <a class="btn small ghost" href="teacher_results.php?exam_id=<?= $x['id'] ?>">Results</a>
      <a class="btn small ghost" href="teacher_exams.php?backup=exam&amp;exam_id=<?= $x['id'] ?>" title="Download this exam — questions, images and results — as a .json backup">Backup</a>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete this exam and all its questions/results?')">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $x['id'] ?>">
        <button class="btn small danger" type="submit">Delete</button>
      </form>
    </div></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$exams): ?><tr class="exam-empty"><td colspan="7" class="hint">No exams yet. Click Create Exam.</td></tr><?php endif; ?>
  <tr id="exams-nomatch" style="display:none"><td colspan="7" class="hint">No exams match your search.</td></tr>
  </tbody>
</table></div></div>
<script>
// Backup import: sanity-check the picked file, then confirm — the import only
// ever ADDS new draft exams, so make that promise explicit before it runs.
function backupImportCheck(form) {
  var inp = form.querySelector('input[type=file]');
  if (!inp || !inp.files.length) { alert('Choose a backup (.json) file first.'); return false; }
  if (!/\.json$/i.test(inp.files[0].name)) {
    alert('Backup files end in .json — use the Backup button to export one first.');
    return false;
  }
  return confirm('Import this backup?\n\nEvery exam in the file is added as a NEW draft exam, with all of its questions, images, assignments and results.\n\nResults for students who do not exist on this server are skipped and counted.\n\nNothing already here is changed.');
}

// Live search: filter exam rows while typing
(function () {
  var input = document.getElementById('exam-search');
  var rows = document.querySelectorAll('#exams-tbody tr.exam-row');
  var nomatch = document.getElementById('exams-nomatch');
  if (!input || !rows.length) return;
  var timer;
  input.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(function () {
      var term = input.value.toLowerCase().trim();
      var shown = 0;
      rows.forEach(function (tr) {
        // Cell indexes: 0 Exam, 1 Section, 2 Subject, 3 Qs, 4 Takers, 5 Status.
        var text = ((tr.cells[0].textContent || '') + ' ' + (tr.cells[1].textContent || '') + ' ' + (tr.cells[2].textContent || '') + ' ' + (tr.cells[5].textContent || '')).toLowerCase();
        var match = term === '' || text.indexOf(term) !== -1;
        tr.style.display = match ? '' : 'none';
        if (match) shown++;
      });
      if (nomatch) nomatch.style.display = (term !== '' && shown === 0) ? '' : 'none';
    }, 120);
  });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
