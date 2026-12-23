<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/student_import.php';
$user = require_role('admin');

// CSV template: the exact headers (and order) the import expects — the same
// columns admin_students_download.php exports, so export → edit → re-import works.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['import'] ?? '') === 'template') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="students_template.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");                 // BOM so Excel reads the accents
    fputcsv($out, ['Fullname', 'Gender', 'Section', 'Username']);
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    // Preserve current page state for redirect back
    $back = 'admin_students.php';
    $qs = [];
    if (!empty($_GET['q'])) $qs['q'] = $_GET['q'];
    if (!empty($_GET['section'])) $qs['section'] = $_GET['section'];
    if (!empty($_GET['sort'])) $qs['sort'] = $_GET['sort'];
    if (!empty($_GET['dir'])) $qs['dir'] = $_GET['dir'];
    if ($action === 'save' && !empty($_POST['id'])) $qs['scrollto'] = (int)$_POST['id'];
    if (strpos($action, 'import_') === 0) $qs['import'] = 1;   // land back on the import panel
    if ($qs) $back .= '?' . http_build_query($qs);
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        // Names are stored UPPERCASE regardless of how they were typed.
        $last = to_upper_name(trim($_POST['lastname'] ?? ''));
        $first = to_upper_name(trim($_POST['firstname'] ?? ''));
        $mi_raw = to_upper_name(trim($_POST['mi'] ?? ''));
        $mi = $mi_raw !== '' ? rtrim($mi_raw, '.') . '.' : null;
        $gender = $_POST['gender'] ?? '';
        if (!in_array($gender, ['Male', 'Female'], true)) $gender = '';
        $section = (int)($_POST['section_id'] ?? 0);
        $username = trim($_POST['username'] ?? '');
        if (strlen($last) < 2 || strlen($first) < 2 || strlen($username) < 3 || $gender === '') {
            set_flash('Last name, first name (min 2 chars), username (min 3 chars) and gender (Male/Female) are required.');
        } else {
            if (username_taken($username, $id)) {
                set_flash('Username already taken. Choose another.');
            } else {
                try {
                    $fullname = $last . ', ' . $first . ($mi ? ' ' . $mi : '');
                    $st = db()->prepare("UPDATE users SET fullname=?, lastname=?, firstname=?, mi=?, gender=?, section_id=?, username=? WHERE id=? AND role='student'");
                    $st->execute([$fullname, $last, $first, $mi, $gender, $section ?: null, $username, $id]);
                    set_flash('Student details updated.');
                } catch (PDOException $ex) { set_flash('Save failed: ' . $ex->getMessage()); }
            }
        }
        header('Location: ' . $back); exit;
    }
    if ($action === 'add') {
        $last = to_upper_name(trim($_POST['lastname'] ?? ''));
        $first = to_upper_name(trim($_POST['firstname'] ?? ''));
        $mi_raw = to_upper_name(trim($_POST['mi'] ?? ''));
        $mi = $mi_raw !== '' ? rtrim($mi_raw, '.') . '.' : null;
        $gender = $_POST['gender'] ?? '';
        if (!in_array($gender, ['Male', 'Female'], true)) $gender = '';
        $section = (int)($_POST['section_id'] ?? 0);
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['new_password'] ?? '';
        if (strlen($last) < 2 || strlen($first) < 2 || strlen($username) < 3 || strlen($password) < 6 || $gender === '') {
            set_flash('Last name, first name (min 2 chars), username (min 3 chars), password (min 6 chars) and gender (Male/Female) are required.');
        } elseif (username_taken($username)) {
            set_flash('Username already taken. Choose another.');
        } else {
            try {
                $fullname = $last . ', ' . $first . ($mi ? ' ' . $mi : '');
                $st = db()->prepare("INSERT INTO users (role, fullname, lastname, firstname, mi, gender, section_id, username, password_hash) VALUES ('student', ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->execute([$fullname, $last, $first, $mi, $gender, $section ?: null, $username, password_hash($password, PASSWORD_DEFAULT)]);
                set_flash('Student added: ' . $fullname);
            } catch (PDOException $ex) { set_flash('Add failed: ' . $ex->getMessage()); }
        }
        $qs['add'] = 1; // keep the Add form open so the admin can fix and retry
        header('Location: admin_students.php?' . http_build_query($qs)); exit;
    }
    if ($action === 'reset') {
        $new = $_POST['new_password'] ?? '';
        if (strlen($new) < 6) set_flash('Reset password must be min 6 chars.');
        else {
            $st = db()->prepare("UPDATE users SET password_hash=? WHERE id=? AND role='student'");
            $st->execute([password_hash($new, PASSWORD_DEFAULT), (int)$_POST['id']]);
            set_flash('Student password has been reset.');
        }
    } elseif ($action === 'delete') {
        $st = db()->prepare("DELETE FROM users WHERE id=? AND role='student'");
        $st->execute([(int)$_POST['id']]);
        set_flash('Student deleted.');
    }

    // ---- bulk import: parse + validate, park the rows in the session ----
    // Nothing is written to the database here — only import_commit does that,
    // after the admin has seen the preview and pressed "Create".
    if ($action === 'import_preview') {
        $password = (string)($_POST['default_password'] ?? '');
        $file = $_FILES['csv_file'] ?? null;
        $err = null;
        if (strlen($password) < 6) {
            $err = 'The default password for imported students must be at least 6 characters.';
        } elseif (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = 'Choose a CSV file to import.';
        } elseif ($file['size'] > STUDENT_IMPORT_MAX_BYTES) {
            $err = 'The file is larger than 2 MB. Split it and import it in batches.';
        } else {
            $csv = file_get_contents($file['tmp_name']);
            $secRows = db()->query('SELECT id, name FROM sections ORDER BY name')->fetchAll();
            $parsed = student_import_parse($csv === false ? '' : $csv, $secRows);
            if ($parsed['fatal'] !== null) {
                $err = $parsed['fatal'];
            } else {
                $rows = $parsed['rows'];
                // Usernames must be unique against the whole user table, not
                // just this file (username_taken is case-insensitive).
                foreach ($rows as &$pr) {
                    if ($pr['error'] === null && username_taken($pr['username'])) {
                        $pr['error'] = 'Username already exists';
                    }
                }
                unset($pr);
                $_SESSION['import_pending'] = ['rows' => $rows, 'password' => $password, 'ts' => time()];
            }
        }
        if ($err !== null) set_flash($err);
    }

    // ---- bulk import: the confirmed INSERTs, one transaction ------------
    if ($action === 'import_commit') {
        $pend = $_SESSION['import_pending'] ?? null;
        if (!$pend || time() - (int)($pend['ts'] ?? 0) > 1800) {
            unset($_SESSION['import_pending']);
            set_flash('The import preview has expired (30 minutes). Upload the file again.');
        } else {
            $created = 0;
            $skipped = [];
            $hash = password_hash($pend['password'], PASSWORD_DEFAULT);
            try {
                db()->beginTransaction();
                $st = db()->prepare("INSERT INTO users (role, fullname, lastname, firstname, mi, gender, section_id, username, password_hash) VALUES ('student', ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($pend['rows'] as $pr) {
                    if ($pr['error'] !== null) {
                        $skipped[] = 'row ' . $pr['row'] . ': ' . $pr['error'];
                        continue;
                    }
                    // Re-check: someone may have been added since the preview.
                    if (username_taken($pr['username'])) {
                        $skipped[] = 'row ' . $pr['row'] . ': username already exists';
                        continue;
                    }
                    $st->execute([$pr['fullname'], $pr['lastname'], $pr['firstname'], $pr['mi'],
                                  $pr['gender'], $pr['section_id'], $pr['username'], $hash]);
                    $created++;
                }
                db()->commit();
            } catch (PDOException $ex) {
                if (db()->inTransaction()) db()->rollBack();
                set_flash('Import failed, no students were created: ' . $ex->getMessage());
                header('Location: ' . $back); exit;
            }
            unset($_SESSION['import_pending']);
            $msg = 'Imported ' . $created . ' student(s).';
            if ($skipped) {
                $msg .= ' Skipped ' . count($skipped) . ': ' . implode(' | ', array_slice($skipped, 0, 3));
                if (count($skipped) > 3) $msg .= ' | …';
            }
            set_flash($msg);
        }
    }
    if ($action === 'import_cancel') {
        unset($_SESSION['import_pending']);
        set_flash('Import cancelled — no students were created.');
    }
    header('Location: ' . $back); exit;
}

$q = trim($_GET['q'] ?? '');
$section_filter = trim($_GET['section'] ?? '');
$sort = $_GET['sort'] ?? 'name';
if (!in_array($sort, ['name', 'gender', 'section', 'username', 'created'], true)) $sort = 'name';
$sdir = ($_GET['dir'] ?? 'asc') === 'asc' ? 'asc' : 'desc';

$order_map = [
    'name' => '(u.lastname IS NULL), u.lastname, u.firstname, u.fullname',
    'gender' => 'u.gender',
    'section' => 's.name',
    'username' => 'u.username',
    'created' => 'u.created_at'
];
$order_sql = $order_map[$sort] . ' ' . strtoupper($sdir);

$where = "u.role='student'";
$params = [];
$likeOp = (db_driver() === 'pgsql') ? 'ILIKE' : 'LIKE';
if ($q !== '') {
    $where .= " AND (u.fullname $likeOp ? OR u.username $likeOp ? OR LOWER(u.gender) = LOWER(?) OR COALESCE(u.lastname, '') $likeOp ? OR COALESCE(u.firstname, '') $likeOp ?)";
    $params = ["%$q%", "%$q%", $q, "%$q%", "%$q%"];
}
if ($section_filter !== '') {
    $where .= " AND s.name $likeOp ?";
    $params[] = "%$section_filter%";
}

$st = db()->prepare("SELECT u.*, s.name AS section_name FROM users u LEFT JOIN sections s ON s.id=u.section_id
                     WHERE $where ORDER BY $order_sql");
$st->execute($params);
$students = $st->fetchAll();
$sections = db()->query('SELECT * FROM sections ORDER BY name')->fetchAll();
$edit = null;
if (isset($_GET['edit'])) {
    $st = db()->prepare("SELECT * FROM users WHERE id=? AND role='student'");
    $st->execute([(int)$_GET['edit']]); $edit = $st->fetch();
}

// AJAX handler for live search
if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
    ob_start();
    include __DIR__ . '/includes/partial_students_table.php';
    $tbody = ob_get_clean();
    echo json_encode(['tbody' => $tbody, 'count' => count($students)]);
    exit;
}

// Pending bulk-import preview, parked in the session by import_preview.
// 30-minute expiry: an abandoned preview must not be committable hours later.
$import_pending = $_SESSION['import_pending'] ?? null;
if ($import_pending !== null) {
    if (time() - (int)($import_pending['ts'] ?? 0) > 1800) {
        unset($_SESSION['import_pending']);
        $import_pending = null;
        set_flash('The import preview has expired (30 minutes). Upload the file again.');
    } else {
        $import_ready = 0;
        foreach ($import_pending['rows'] as $pr) if ($pr['error'] === null) $import_ready++;
        $import_pending['ready'] = $import_ready;
    }
}

$title = 'Manage Students';
$filter_qs = http_build_query(array_filter(['q' => $q ?: null, 'section' => $section_filter ?: null, 'sort' => $sort !== 'name' ? $sort : null, 'dir' => $sdir !== 'asc' ? $sdir : null]));
include __DIR__ . '/includes/header.php';

function sort_link($label, $key) {
    global $q, $sort, $sdir, $section_filter;
    $nd = ($sort === $key && $sdir === 'desc') ? 'asc' : 'desc';
    $arrow = $sort === $key ? ($sdir === 'desc' ? ' ▼' : ' ▲') : '';
    $qs = http_build_query(array_filter([
        'sort' => $key, 'dir' => $nd,
        'q' => $q !== '' ? $q : null,
        'section' => $section_filter !== '' ? $section_filter : null,
    ]));
    return '<a href="admin_students.php?' . $qs . '">' . e($label) . $arrow . '</a>';
}
?>
<div class="card">
  <details <?= isset($_GET['add']) ? 'open' : '' ?> style="margin:0">
    <summary style="cursor:pointer;font-weight:700;font-size:1.05rem;list-style:none">➕ Add student</summary>
    <form method="post" style="margin-top:14px;border-top:1px solid var(--line);padding-top:14px">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="add">
      <div class="grid two">
        <div><label>Last name</label><input type="text" name="lastname" required placeholder="e.g. CRUZ"></div>
        <div><label>First name</label><input type="text" name="firstname" required placeholder="e.g. JUAN"></div>
      </div>
      <label>Middle initial (optional)</label>
      <input type="text" name="mi" maxlength="3" placeholder="e.g. D.">
      <div class="grid two">
        <div><label>Gender</label><select name="gender" required>
          <?php foreach (['Male', 'Female'] as $g): ?><option><?= $g ?></option><?php endforeach; ?>
        </select></div>
        <div><label>Section</label><select name="section_id">
          <option value="0">— none —</option>
          <?php foreach ($sections as $sec): ?><option value="<?= $sec['id'] ?>"><?= e($sec['name']) ?></option><?php endforeach; ?>
        </select></div>
      </div>
      <div class="grid two">
        <div><label>Username</label><input type="text" name="username" required minlength="3" autocomplete="off"></div>
        <div><label>Password</label><input type="text" name="new_password" required minlength="6" autocomplete="off"></div>
      </div>
      <p class="hint">Names are stored UPPERCASE automatically. Username is case-insensitive (JOHN and john can't both exist).</p>
      <div class="btnrow"><button class="btn ok" type="submit">Add student</button></div>
    </form>
  </details>
</div>
<div class="card">
  <details <?= (isset($_GET['import']) || $import_pending) ? 'open' : '' ?> style="margin:0">
    <summary style="cursor:pointer;font-weight:700;font-size:1.05rem;list-style:none">📥 Import students (CSV)</summary>
    <div style="margin-top:14px;border-top:1px solid var(--line);padding-top:14px">
    <?php if ($import_pending): ?>
      <p class="hint" style="margin-top:0">
        <b>Preview — nothing has been created yet.</b>
        <?= count($import_pending['rows']) ?> row(s) read:
        <b style="color:var(--ok,#1a7f37)"><?= $import_pending['ready'] ?> ready</b>,
        <b style="color:var(--danger,#c0392b)"><?= count($import_pending['rows']) - $import_pending['ready'] ?> with problems</b>.
        Every imported student receives the default password you entered.
      </p>
      <div class="table-wrap" style="max-height:420px">
      <table>
        <thead><tr><th>Row</th><th>Fullname</th><th>Gender</th><th>Section</th><th>Username</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($import_pending['rows'] as $pr): ?>
          <tr>
            <td><?= (int)$pr['row'] ?></td>
            <td><?= e($pr['fullname']) ?></td>
            <td><?= $pr['gender'] !== '' ? e($pr['gender']) : '—' ?></td>
            <td><?= $pr['section_name'] !== '' ? e($pr['section_name']) : '—' ?></td>
            <td><?= e($pr['username']) ?></td>
            <td><?= $pr['error'] === null
                ? '<span style="color:var(--ok,#1a7f37)">✓ ready</span>'
                : '<span style="color:var(--danger,#c0392b)">✗ ' . e($pr['error']) . '</span>' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <div class="btnrow" style="margin-top:12px">
        <?php if ($import_pending['ready'] > 0): ?>
        <form method="post" style="margin:0" onsubmit="return confirm('Create <?= (int)$import_pending['ready'] ?> student account(s)?')">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <button class="btn ok" type="submit" name="action" value="import_commit">Create <?= (int)$import_pending['ready'] ?> student(s)</button>
        </form>
        <?php endif; ?>
        <form method="post" style="margin:0" onsubmit="return confirm('Discard this preview? No students will be created.')">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <button class="btn ghost" type="submit" name="action" value="import_cancel">Cancel</button>
        </form>
      </div>
      <?php if ($import_pending['ready'] === 0): ?>
      <p class="hint">No row can be imported yet — fix the file and upload it again.</p>
      <?php else: ?>
      <p class="hint">Rows with problems are skipped automatically. Fix the file and re-import to add them.</p>
      <?php endif; ?>
    <?php else: ?>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="import_preview">
        <p class="hint" style="margin-top:0">
          One CSV file, up to <?= STUDENT_IMPORT_MAX_ROWS ?> rows / 2 MB.
          Columns: <code>Fullname, Gender, Section, Username</code> —
          <a href="admin_students.php?import=template">⬇ Download template</a>
          (same columns as ⬇ Download (Excel), so you can export → edit → re-import).
        </p>
        <div class="grid two">
          <div><label>CSV file</label><input type="file" name="csv_file" accept=".csv,.txt,text/csv" required></div>
          <div><label>Password for every imported student</label><input type="text" name="default_password" required minlength="6" autocomplete="off" placeholder="min 6 characters"></div>
        </div>
        <p class="hint">Each row looks like <code>"CRUZ, JUAN D.",Male,10 AI,juancruz</code> — Fullname is <b>LAST, FIRST [M.]</b>, Gender is Male/Female (or M/F), Section must already exist (blank = none). You will see a preview before anything is created.</p>
        <div class="btnrow"><button class="btn" type="submit">Preview import</button></div>
      </form>
    <?php endif; ?>
    </div>
  </details>
</div>
<?php if ($edit): ?>
<div class="card">
  <h3 style="margin-top:0">Edit student</h3>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $edit['id'] ?>">
    <div class="grid two">
      <div><label>Last name</label><input type="text" name="lastname" required value="<?= e($edit['lastname'] ?? '') ?>"></div>
      <div><label>First name</label><input type="text" name="firstname" required value="<?= e($edit['firstname'] ?? '') ?>"></div>
    </div>
    <label>Middle initial (optional)</label>
    <input type="text" name="mi" maxlength="3" value="<?= e($edit['mi'] ?? '') ?>">
    <div class="grid two">
      <div><label>Gender</label><select name="gender" required>
        <?php if (!in_array($edit['gender'] ?? '', ['Male', 'Female'], true)): ?><option value="" disabled selected>— select gender —</option><?php endif; ?>
        <?php foreach (['Male', 'Female'] as $g): ?><option <?= (($edit['gender'] ?? '') === $g) ? 'selected' : '' ?>><?= $g ?></option><?php endforeach; ?>
      </select></div>
      <div><label>Section</label><select name="section_id">
        <option value="0">— none —</option>
        <?php foreach ($sections as $sec): ?><option value="<?= $sec['id'] ?>" <?= ((int)($edit['section_id'] ?? 0) === (int)$sec['id']) ? 'selected' : '' ?>><?= e($sec['name']) ?></option><?php endforeach; ?>
      </select></div>
    </div>
    <label>Username</label>
    <input type="text" name="username" required value="<?= e($edit['username']) ?>">
    <p class="hint">Password: use Reset PW below to change it.</p>
    <div class="btnrow"><button class="btn" type="submit">Save changes</button>
    <a class="btn ghost" href="admin_students.php<?= $filter_qs ? '?' . $filter_qs : '' ?>">Cancel</a></div>
  </form>
</div>
<?php endif; ?>
<div class="card">
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <input type="text" id="search-input" placeholder="Search name, username, gender..." value="<?= e($q) ?>" style="flex:1;min-width:200px" autocomplete="off">
    <select id="section-filter" style="min-width:150px">
      <option value="">All Sections</option>
      <?php foreach ($sections as $sec): ?>
        <option value="<?= e($sec['name']) ?>" <?= ($section_filter === $sec['name']) ? 'selected' : '' ?>><?= e($sec['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-top:8px">
    <p class="hint" style="margin:0">Total: <span id="student-count"><?= count($students) ?></span> student(s). Admin can reset any student password or delete accounts.</p>
    <a class="btn small ghost" id="download-link" href="admin_students_download.php<?= $filter_qs ? '?' . $filter_qs : '' ?>">⬇ Download (Excel)</a>
  </div>
</div>
<div class="card"><div class="table-wrap"><table id="students-table">
  <thead>
    <tr>
      <th><?= sort_link('Fullname', 'name') ?></th>
      <th><?= sort_link('Gender', 'gender') ?></th>
      <th><?= sort_link('Section', 'section') ?></th>
      <th><?= sort_link('Username', 'username') ?></th>
      <th>Actions</th>
    </tr>
  </thead>
  <tbody id="students-tbody">
    <?php foreach ($students as $s): ?>
    <tr id="student-<?= $s['id'] ?>">
      <td><?= e($s['fullname']) ?></td><td><?= e($s['gender']) ?></td>
      <td><?= e($s['section_name'] ?? '—') ?></td><td><?= e($s['username']) ?></td>
      <td>
        <div class="btnrow" style="margin:0">
          <a class="btn small ghost" href="admin_students.php?edit=<?= $s['id'] ?><?= $filter_qs ? '&' . $filter_qs : '' ?>">Edit</a>
          <form method="post" style="display:inline" onsubmit="return confirm('Reset password for <?= e($s['username']) ?>?')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= $s['id'] ?>">
            <input type="text" name="new_password" placeholder="new pass" required style="width:110px;display:inline-block" minlength="6">
            <button class="btn small ok" type="submit">Reset PW</button>
          </form>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this student and all their attempts?')">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $s['id'] ?>">
            <button class="btn small danger" type="submit">Delete</button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$students): ?><tr><td colspan="5" class="hint">No students found.</td></tr><?php endif; ?>
  </tbody>
</table></div></div>
<script>
(function () {
  var input = document.getElementById('search-input');
  var sectionFilter = document.getElementById('section-filter');
  var tbody = document.getElementById('students-tbody');
  var countEl = document.getElementById('student-count');
  var debounceTimer;

  function doSearch() {
    var params = new URLSearchParams();
    if (input.value) params.set('q', input.value);
    if (sectionFilter.value) params.set('section', sectionFilter.value);
    var cur = new URLSearchParams(window.location.search);
    if (cur.get('sort')) params.set('sort', cur.get('sort'));
    if (cur.get('dir')) params.set('dir', cur.get('dir'));
    var qs = params.toString();
    var url = 'admin_students.php' + (qs ? '?' + qs : '');
    history.replaceState(null, '', url);
    var dl = document.getElementById('download-link');
    if (dl) dl.href = 'admin_students_download.php' + (qs ? '?' + qs : '');
    fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.tbody) tbody.innerHTML = data.tbody;
        if (data.count !== undefined) countEl.textContent = data.count;
      });
  }

  if (input) {
    input.addEventListener('input', function () {
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(doSearch, 300);
    });
  }
  if (sectionFilter) {
    sectionFilter.addEventListener('change', doSearch);
  }
})();
</script>
<script>
// After save: land on the student's row in the grid (no manual scrolling)
(function () {
  var params = new URLSearchParams(window.location.search);
  var id = params.get('scrollto');
  if (!id) return;
  function go(instant) {
    var row = document.getElementById('student-' + id);
    if (!row) return;
    row.scrollIntoView(instant ? { block: 'center' } : { behavior: 'smooth', block: 'center' });
    row.style.background = 'var(--warn-bg, #fef3cd)';
    setTimeout(function () { row.style.background = ''; }, 2500);
  }
  go(false);
  window.addEventListener('load', function () { go(true); });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
