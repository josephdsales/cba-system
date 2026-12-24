<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/backup.php';   // pulls in includes/qimages.php
$user = require_role('admin');
// The restore carries results, so every column an attempt uses must exist
// before it is written (the same guards teacher_exams.php relies on).
ensure_question_images();
ensure_anti_cheat();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
ensure_per_student_retake();
ensure_subjects();

$edit = null;
if (isset($_GET['edit'])) {
    $st = db()->prepare("SELECT * FROM users WHERE id=? AND role='teacher'");
    $st->execute([(int)$_GET['edit']]); $edit = $st->fetch();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // post_max_size swallows $_POST AND $_FILES whole, which the CSRF check
    // below would then report as a bogus "session expired". A real form from
    // this page always carries csrf + action, so an empty body with bytes on
    // the wire can only mean the upload blew the limit (same guard as
    // teacher_exams.php).
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        set_flash('That upload is too large for the server (limit 48 MB).');
        header('Location: admin_teachers.php'); exit;
    }
    check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        // Names are stored UPPERCASE regardless of how they were typed.
        $last = to_upper_name(trim($_POST['lastname'] ?? ''));
        $first = to_upper_name(trim($_POST['firstname'] ?? ''));
        $mi_raw = to_upper_name(trim($_POST['mi'] ?? ''));
        $mi = $mi_raw !== '' ? rtrim($mi_raw, '.') . '.' : null;
        $fullname = $last . ', ' . $first . ($mi ? ' ' . $mi : '');
        $gender = $_POST['gender'] ?? '';
        if (!in_array($gender, ['Male', 'Female'], true)) $gender = '';
        $username = trim($_POST['username'] ?? '');
        $pass = $_POST['password'] ?? '';
        if (strlen($last) < 2 || strlen($first) < 2 || strlen($username) < 3 || $gender === '') set_flash('Last name, first name (min 2 chars), username (min 3 chars) and gender (Male/Female) required.');
        else {
            if (username_taken($username, $id)) {
                set_flash('Username already taken. Choose another.');
            } else {
                try {
                    if ($id > 0) {
                        if ($pass !== '') {
                            $st = db()->prepare("UPDATE users SET fullname=?, lastname=?, firstname=?, mi=?, gender=?, username=?, password_hash=? WHERE id=? AND role='teacher'");
                            $st->execute([$fullname, $last, $first, $mi, $gender, $username, password_hash($pass, PASSWORD_DEFAULT), $id]);
                        } else {
                            $st = db()->prepare("UPDATE users SET fullname=?, lastname=?, firstname=?, mi=?, gender=?, username=? WHERE id=? AND role='teacher'");
                            $st->execute([$fullname, $last, $first, $mi, $gender, $username, $id]);
                        }
                        set_flash('Teacher updated.');
                    } else {
                        if (strlen($pass) < 6) set_flash('New teacher needs a password (min 6 chars).');
                        else {
                            $st = db()->prepare("INSERT INTO users (fullname, lastname, firstname, mi, gender, username, password_hash, role) VALUES (?, ?, ?, ?, ?, ?, ?, 'teacher')");
                            $st->execute([$fullname, $last, $first, $mi, $gender, $username, password_hash($pass, PASSWORD_DEFAULT)]);
                            set_flash('Teacher added.');
                        }
                    }
                } catch (PDOException $ex) { set_flash('Save failed: ' . $ex->getMessage()); }
            }
        }
        header('Location: admin_teachers.php'); exit;
    }
    if ($action === 'delete') {
        $st = db()->prepare("DELETE FROM users WHERE id=? AND role='teacher'");
        $st->execute([(int)$_POST['id']]);
        set_flash('Teacher deleted.');
        header('Location: admin_teachers.php'); exit;
    }
    if ($action === 'reset') {
        $new = $_POST['new_password'] ?? '';
        if (strlen($new) < 6) set_flash('Reset password must be min 6 chars.');
        else {
            $st = db()->prepare("UPDATE users SET password_hash=? WHERE id=? AND role='teacher'");
            $st->execute([password_hash($new, PASSWORD_DEFAULT), (int)$_POST['id']]);
            set_flash('Teacher password has been reset.');
        }
        header('Location: admin_teachers.php'); exit;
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
                // Admin restore: sections match against the FULL list, and
                // each exam goes back to the teacher named in the file
                // (unknown name -> this admin's account).
                $res = backup_import($parsed, (int)$user['id'], backup_section_map_all(), backup_teacher_map());
                if ($res['error'] !== null) {
                    set_flash($res['error']);
                } else {
                    $msg = 'Backup imported: ' . $res['exams'] . ' exam(s), ' . $res['questions']
                        . ' question(s), ' . $res['assignments'] . ' assignment(s) and '
                        . $res['results'] . ' result(s) added as NEW drafts — nothing already here was changed.';
                    if ($res['reassigned']) $msg .= ' ' . $res['reassigned']
                        . ' exam(s) went back to the teacher named in the file.';
                    $own = $res['exams'] - $res['reassigned'];
                    if ($own > 0) $msg .= ' ' . $own
                        . ' exam(s) are now under your account (the file did not name a teacher that exists here).';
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
        header('Location: admin_teachers.php'); exit;
    }
}

// Backup download: ?backup=all (every teacher's exams, one file) or
// ?backup=teacher&teacher_id=N (just that teacher). Read-only, so no CSRF
// token needed — same pattern as teacher_exams.php.
if (isset($_GET['backup'])) {
    $mode = (string)$_GET['backup'];
    if ($mode === 'all') {
        backup_stream(null, 'all');
        exit;
    }
    if ($mode === 'teacher') {
        $tid = (int)($_GET['teacher_id'] ?? 0);
        $st = db()->prepare("SELECT username FROM users WHERE id=? AND role='teacher'");
        $st->execute([$tid]);
        if (!($row = $st->fetch())) {
            set_flash('Teacher not found.');
            header('Location: admin_teachers.php'); exit;
        }
        backup_stream($tid, (string)$row['username']);
        exit;
    }
    header('Location: admin_teachers.php'); exit;
}

$teachers = db()->query("SELECT * FROM users WHERE role='teacher' ORDER BY (lastname IS NULL), lastname, firstname, fullname")->fetchAll();
$title = 'Manage Teachers';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <h3 style="margin-top:0"><?= $edit ? 'Edit teacher' : 'Add teacher' ?></h3>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="grid two">
      <div><label>Last name</label><input type="text" name="lastname" required value="<?= e($edit['lastname'] ?? '') ?>"></div>
      <div><label>First name</label><input type="text" name="firstname" required value="<?= e($edit['firstname'] ?? '') ?>"></div>
      <div><label>Middle initial (optional)</label><input type="text" name="mi" maxlength="3" value="<?= e($edit['mi'] ?? '') ?>"></div>
      <div><label>Gender</label><select name="gender" required>
        <?php if ($edit && !in_array($edit['gender'] ?? '', ['Male', 'Female'], true)): ?><option value="" disabled selected>— select gender —</option><?php endif; ?>
        <?php foreach (['Male','Female'] as $g): ?><option <?= (($edit['gender'] ?? 'Male') === $g) ? 'selected' : '' ?>><?= $g ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Username</label><input type="text" name="username" required value="<?= e($edit['username'] ?? '') ?>"></div>
      <div><label>Password <?= $edit ? '(leave blank to keep)' : '' ?></label><input type="password" name="password" <?= $edit ? '' : 'required' ?>></div>
    </div>
    <div class="btnrow"><button class="btn" type="submit"><?= $edit ? 'Save changes' : 'Add teacher' ?></button>
    <?php if ($edit): ?><a class="btn ghost" href="admin_teachers.php">Cancel</a><?php endif; ?></div>
  </form>
</div>
<div class="card" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <b style="margin-right:4px">Backup &amp; restore</b>
  <a class="btn ghost" href="admin_teachers.php?backup=all" title="Download every teacher's exams — questions, images and results — as one .json file">⬇ Backup all teachers</a>
  <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0"
        onsubmit="return adminBackupImportCheck(this)">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="backup_import">
    <input type="file" name="backup_file" accept=".json,application/json" required title="A .json file exported from this page or from a teacher's Exams page">
    <button class="btn ghost" type="submit" title="Adds every exam in the file as NEW drafts; each exam goes back to the teacher named in the file">Import backup</button>
  </form>
</div>
<div class="card"><div class="table-wrap"><table>
  <tr><th>Fullname</th><th>Gender</th><th>Username</th><th>Created</th><th>Actions</th></tr>
  <?php foreach ($teachers as $t): ?>
  <tr>
    <td><?= e($t['fullname']) ?></td><td><?= e($t['gender']) ?></td><td><?= e($t['username']) ?></td><td><?= e($t['created_at']) ?></td>
    <td>
      <div class="btnrow" style="margin:0">
        <a class="btn small ghost" href="admin_teachers.php?edit=<?= $t['id'] ?>">Edit</a>
        <a class="btn small ghost" href="admin_teachers.php?backup=teacher&amp;teacher_id=<?= $t['id'] ?>" title="Download this teacher's exams — questions, images and results — as a .json backup">Backup</a>
        <form method="post" style="display:inline" onsubmit="return confirm('Reset password for <?= e($t['username']) ?>?')">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= $t['id'] ?>">
          <input type="text" name="new_password" placeholder="new pass" required style="width:110px;display:inline-block" minlength="6">
          <button class="btn small ok" type="submit">Reset</button>
        </form>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete this teacher?')">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $t['id'] ?>">
          <button class="btn small danger" type="submit">Delete</button>
        </form>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$teachers): ?><tr><td colspan="5" class="hint">No teachers yet. Add one above.</td></tr><?php endif; ?>
</table></div></div>
<script>
// Backup import: sanity-check the picked file, then confirm — the import only
// ever ADDS new draft exams (each back under its original teacher when the
// file names one), so make that promise explicit before it runs.
function adminBackupImportCheck(form) {
  var inp = form.querySelector('input[type=file]');
  if (!inp || !inp.files.length) { alert('Choose a backup (.json) file first.'); return false; }
  if (!/\.json$/i.test(inp.files[0].name)) {
    alert('Backup files end in .json — use a Backup button to export one first.');
    return false;
  }
  return confirm('Import this backup?\n\nEvery exam in the file is added as a NEW draft exam, with all of its questions, images, assignments and results.\n\nExams whose file names a teacher on this system are restored under that teacher; the rest are placed under your account.\n\nNothing already here is changed.');
}
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
