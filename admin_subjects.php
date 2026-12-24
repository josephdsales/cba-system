<?php
// Admin-only subject manager. Subjects are the list a teacher picks from when
// tagging an exam (teacher_exams.php); only the admin adds, renames or removes
// them. A subject in use by exams cannot be deleted — retag those exams first —
// so no exam ever loses its tag behind the teacher's back.
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';

$user = require_role('admin');
ensure_subjects();

$edit = null;
if (isset($_GET['edit'])) {
    $st = db()->prepare('SELECT * FROM subjects WHERE id=?');
    $st->execute([(int)$_GET['edit']]);
    $edit = $st->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $desc = trim($_POST['description'] ?? '');

        if ($name === '') {
            set_flash('Subject name is required.');
        } else {
            // Case-insensitive uniqueness, same rule sections use.
            $check = db()->prepare('SELECT id, name FROM subjects WHERE LOWER(name)=LOWER(?) AND id!=?');
            $check->execute([$name, $id]);
            if ($existing = $check->fetch()) {
                set_flash('Subject name already exists: "' . $existing['name'] . '" (ID: ' . $existing['id'] . '). Please choose a different name.');
            } else {
                try {
                    if ($id > 0) {
                        $st = db()->prepare('UPDATE subjects SET name=?, description=? WHERE id=?');
                        $st->execute([$name, $desc ?: null, $id]);
                        set_flash('Subject updated.');
                    } else {
                        $st = db()->prepare('INSERT INTO subjects (name, description, created_by) VALUES (?, ?, ?)');
                        $st->execute([$name, $desc ?: null, (int)$user['id']]);
                        set_flash('Subject added.');
                    }
                } catch (PDOException $ex) {
                    set_flash('Error: ' . $ex->getMessage());
                }
            }
        }
        header('Location: admin_subjects.php'); exit;
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $used = db()->prepare('SELECT COUNT(*) FROM exams WHERE subject_id=?');
        $used->execute([$id]);
        $n = (int)$used->fetchColumn();
        if ($n > 0) {
            set_flash('Cannot delete: ' . $n . ' exam(s) still use this subject. Edit those exams and give them another subject first.');
        } else {
            db()->prepare('DELETE FROM subjects WHERE id=?')->execute([$id]);
            set_flash('Subject deleted.');
        }
        header('Location: admin_subjects.php'); exit;
    }
}

$subjects = db()->query('SELECT s.*, (SELECT COUNT(*) FROM exams e WHERE e.subject_id=s.id) AS exam_count
    FROM subjects s ORDER BY LOWER(s.name)')->fetchAll();
$title = 'Manage Subjects';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <h3 style="margin-top:0"><?= $edit ? 'Edit subject' : 'Add subject' ?></h3>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="grid two">
      <div><label>Subject name</label><input type="text" name="name" required value="<?= e($edit['name'] ?? '') ?>" placeholder="e.g. Mathematics"></div>
      <div><label>Description (optional)</label><input type="text" name="description" value="<?= e($edit['description'] ?? '') ?>"></div>
    </div>
    <div class="btnrow"><button class="btn" type="submit"><?= $edit ? 'Save' : 'Add subject' ?></button>
    <?php if ($edit): ?><a class="btn ghost" href="admin_subjects.php">Cancel</a><?php endif; ?></div>
  </form>
</div>
<div class="card"><div class="table-wrap"><table>
  <tr><th>Subject</th><th>Description</th><th>Exams</th><th>Actions</th></tr>
  <?php foreach ($subjects as $s): ?>
  <tr>
    <td><b><?= e($s['name']) ?></b></td><td><?= e($s['description'] ?? '') ?></td>
    <td><?= (int)$s['exam_count'] ?></td>
    <td><div class="btnrow" style="margin:0">
      <a class="btn small ghost" href="admin_subjects.php?edit=<?= $s['id'] ?>">Edit</a>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete subject <?= e($s['name']) ?>? Exams keep their tag only if you retag them first.')">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $s['id'] ?>">
        <button class="btn small danger" type="submit">Delete</button>
      </form>
    </div></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$subjects): ?><tr><td colspan="4" class="hint">No subjects yet. Add one — teachers pick it when creating an exam.</td></tr><?php endif; ?>
</table></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
