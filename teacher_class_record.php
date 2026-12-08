<?php
// Teacher: CLASS RECORD — pick a section, preview every student x every exam
// (score only, best attempt) in a gridview, then download that exact view as
// CSV. Exam columns follow the same availability rule as student_take.php:
// exams assigned to the section, open to all sections, or individually
// assigned to one of its students — never columns from other sections.
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/schema.php';
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
$user = require_role('teacher');

// Sections this teacher can see (same rule as sections_manage.php)
$vis = visible_sections($user['id']);

// Selected section (GET), default = first visible section
$secId = (int)($_GET['section_id'] ?? 0);
$section = null;
foreach ($vis as $v) {
    if ((int)$v['id'] === $secId) { $section = $v; break; }
}
if ($section === null && $vis) {
    $section = $vis[0];
    $secId = (int)$section['id'];
}

$exams = [];
$students = [];
$best = [];
$grid = ['Male' => [], 'Female' => []];

if ($section) {
    // Exam columns: this teacher's exams with >=1 submission that belong to
    // this section (assigned / open / individually assigned), chronological.
    $st = db()->prepare("SELECT e.id, e.title, e.created_at
        FROM exams e
        WHERE e.teacher_id=?
          AND EXISTS (SELECT 1 FROM attempts a WHERE a.exam_id=e.id AND a.submitted_at IS NOT NULL)
          AND (e.section_id IS NULL OR e.section_id = ?
            OR EXISTS (SELECT 1 FROM exam_students es
                JOIN users eu ON eu.id=es.student_id
                WHERE es.exam_id=e.id AND eu.section_id=? AND eu.role='student'))
        ORDER BY e.created_at, e.id");
    $st->execute([$user['id'], $secId, $secId]);
    $exams = $st->fetchAll();

    // Full roster of the section — students with no attempts are included:
    // a class record must show who hasn't taken anything yet.
    $st = db()->prepare("SELECT u.id, u.fullname, u.lastname, u.firstname, u.gender
        FROM users u WHERE u.role='student' AND u.section_id=?");
    $st->execute([$secId]);
    $students = $st->fetchAll();

    // Best attempt per student per exam (same rule everywhere: highest
    // percentage -> ties keep REMEDIAL -> latest attempt)
    $st = db()->prepare("SELECT a.student_id, a.exam_id, a.score, a.percentage
        FROM attempts a
        JOIN exams e ON e.id=a.exam_id AND e.teacher_id=?
        JOIN (
            SELECT bt.id AS best_id
            FROM attempts bt
            WHERE bt.submitted_at IS NOT NULL
              AND NOT EXISTS (
                SELECT 1 FROM attempts b2
                WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
                  AND b2.submitted_at IS NOT NULL
                  AND (b2.percentage > bt.percentage
                    OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                    OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
              )
        ) best ON best.best_id=a.id
        WHERE a.submitted_at IS NOT NULL");
    $st->execute([$user['id']]);
    foreach ($st->fetchAll() as $r) {
        $best[(int)$r['student_id']][(int)$r['exam_id']] = ['score' => $r['score'], 'percentage' => $r['percentage']];
    }

    // Case-insensitive name sort (same rule as the summary downloads)
    usort($students, function ($a, $b) {
        $an = (($a['lastname'] ?? '') !== '' ? $a['lastname'] . ' ' . $a['firstname'] : $a['fullname']);
        $bn = (($b['lastname'] ?? '') !== '' ? $b['lastname'] . ' ' . $b['firstname'] : $b['fullname']);
        $c = strnatcasecmp($an, $bn);
        if ($c === 0) $c = strnatcasecmp($a['fullname'] ?? '', $b['fullname'] ?? '');
        return $c;
    });

    // GRID ROWS: one record per student — score-only cells, Taken, Avg %.
    // Male and female are separated; students without a gender are not listed.
    foreach ($students as $s) {
        if (!in_array($s['gender'] ?? '', ['Male', 'Female'], true)) continue;
        $cells = [];
        $taken = 0;
        $pctSum = 0.0;
        foreach ($exams as $e) {
            $cell = $best[(int)$s['id']][(int)$e['id']] ?? null;
            if ($cell === null) { $cells[] = null; continue; }
            $cells[] = $cell['score'];
            $taken++;
            $pctSum += (float)$cell['percentage'];
        }
        $grid[$s['gender']][] = [
            'fullname' => $s['fullname'],
            'cells' => $cells,
            'taken' => $taken,
            'avg' => $taken > 0 ? round($pctSum / $taken, 2) . '%' : '-',
        ];
    }
}

$title = 'Class Record';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
  <h3 style="margin-top:0">📚 Class Record</h3>
  <p class="hint">Pick a section to preview every student against every exam (best attempt, score only), then download exactly this view as CSV.</p>

  <?php if ($vis): ?>
  <form method="get" style="border-top:1px solid var(--line);padding-top:16px;margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <div style="min-width:220px">
      <label style="display:block;margin-bottom:4px">Section</label>
      <select name="section_id" onchange="this.form.submit()" style="width:100%">
        <?php foreach ($vis as $v): ?>
        <option value="<?= (int)$v['id'] ?>" <?= (int)$v['id'] === $secId ? 'selected' : '' ?>><?= e($v['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn" type="submit">Show</button>
    <?php if ($exams && ($grid['Male'] || $grid['Female'])): ?>
    <a class="btn ghost" href="teacher_all_exams_download.php?section_id=<?= $secId ?>" title="Download this section's class record as CSV">⬇ Download CSV</a>
    <?php endif; ?>
  </form>
  <?php endif; ?>

  <!-- GRID:START -->
  <?php if (!$vis): ?>
    <p class="hint">No sections available yet.</p>
  <?php elseif (!$exams): ?>
    <p class="hint">No exams with submissions yet.</p>
  <?php elseif (!$grid['Male'] && !$grid['Female']): ?>
    <p class="hint">No students in this section.</p>
  <?php else: ?>
    <?php $nTotal = count($grid['Male']) + count($grid['Female']); ?>
    <h4 style="margin:16px 0 8px 0">SECTION: <?= e($section['name']) ?>
      <small class="hint">(<?= $nTotal ?> student<?= $nTotal === 1 ? '' : 's' ?> · <?= count($exams) ?> exam<?= count($exams) === 1 ? '' : 's' ?>)</small></h4>
    <?php foreach (['Male' => 'MALE', 'Female' => 'FEMALE'] as $g => $glabel): if (empty($grid[$g])) continue; ?>
    <h5 style="margin:14px 0 6px 0"><?= $glabel ?>
      <small class="hint">(<?= count($grid[$g]) ?> student<?= count($grid[$g]) === 1 ? '' : 's' ?>)</small></h5>
    <div style="overflow-x:auto">
      <table style="width:100%;border-collapse:collapse;font-size:.9rem">
        <thead>
          <tr>
            <th style="text-align:center;padding:8px">#</th>
            <th style="text-align:left;padding:8px">Student</th>
            <?php foreach ($exams as $e): ?>
            <th style="text-align:center;padding:8px;min-width:90px" title="<?= e($e['title']) ?>"><?= e($e['title']) ?></th>
            <?php endforeach; ?>
            <th style="text-align:center;padding:8px">Taken</th>
            <th style="text-align:center;padding:8px">Avg %</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($grid[$g] as $i => $rec): ?>
          <tr style="border-bottom:1px solid var(--line)">
            <td style="padding:8px;text-align:center"><?= $i + 1 ?></td>
            <td style="padding:8px;white-space:nowrap"><?= e($rec['fullname']) ?></td>
            <?php foreach ($rec['cells'] as $cell): ?>
            <td style="padding:8px;text-align:center"><?= $cell === null ? '' : e($cell) ?></td>
            <?php endforeach; ?>
            <td style="padding:8px;text-align:center"><?= (int)$rec['taken'] ?></td>
            <td style="padding:8px;text-align:center"><b><?= e($rec['avg']) ?></b></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>
  <!-- GRID:END -->
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
