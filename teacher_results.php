<?php
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/attempts.php';
require_once __DIR__ . '/includes/badges.php';
require_once __DIR__ . '/includes/schema.php';
ensure_per_student_retake();
if (function_exists('ensure_remedial_flag')) ensure_remedial_flag();
$flag_ok = function_exists('has_remedial_flag') && has_remedial_flag();
$user = require_role('teacher');

$st = db()->prepare('SELECT * FROM exams WHERE teacher_id=? ORDER BY created_at DESC');
$st->execute([$user['id']]);
$exams = $st->fetchAll();
$sel = isset($_GET['exam_id']) ? (int)$_GET['exam_id'] : (int)($exams[0]['id'] ?? 0);
$mine = array_filter($exams, fn($x) => (int)$x['id'] === $sel);
if ($sel && !$mine) { http_response_code(403); exit('Forbidden'); }

$rows = []; $best_rows = []; $summary = null;
if ($sel) {
    // ALL attempts for table display (teacher sees original + retake)
    $st = db()->prepare("SELECT a.*, u.fullname, u.username, u.gender, u.lastname, u.firstname, s.name AS section_name
        FROM attempts a
        JOIN users u ON u.id=a.student_id
        LEFT JOIN sections s ON s.id=u.section_id
        WHERE a.exam_id=? AND a.submitted_at IS NOT NULL
        ORDER BY a.submitted_at DESC");
    $st->execute([$sel]); $rows = $st->fetchAll();

    // Best attempt per student for summary/analysis (highest percentage;
    // ties keep the REMEDIAL attempt, then the latest attempt)
    $st = db()->prepare("SELECT a.*, u.fullname, u.username, u.gender, u.lastname, u.firstname, s.name AS section_name
        FROM attempts a
        JOIN users u ON u.id=a.student_id
        LEFT JOIN sections s ON s.id=u.section_id
        JOIN (
            SELECT bt.id AS best_id
            FROM attempts bt
            WHERE bt.exam_id=? AND bt.submitted_at IS NOT NULL
              AND NOT EXISTS (
                SELECT 1 FROM attempts b2
                WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
                  AND b2.submitted_at IS NOT NULL
                  AND (b2.percentage > bt.percentage
                    OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                    OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
              )
        ) best ON best.best_id=a.id
        WHERE a.exam_id=? AND a.submitted_at IS NOT NULL
        ORDER BY a.percentage DESC");
    $st->execute([$sel, $sel]); $best_rows = $st->fetchAll();

    // Original (pre-remedial) attempts: what a remedial student scored before
    // the retake — powers the clickable 🩺 badge popover (latest non-remedial
    // attempt per student; skipped if the is_remedial column is missing).
    $origByStudent = [];
    $passing = (float)(reset($mine)['passing_percent'] ?? 50);
    if ($flag_ok) {
        $st = db()->prepare("SELECT id, student_id, score, total, percentage, submitted_at, needs_grading
            FROM attempts WHERE exam_id=? AND submitted_at IS NOT NULL AND is_remedial=0
            ORDER BY submitted_at DESC, id DESC");
        $st->execute([$sel]);
        foreach ($st->fetchAll() as $o) $origByStudent[(int)$o['student_id']] = $o;
    }
    if ($best_rows) {
        $perc = array_column($best_rows, 'percentage');
        $summary = ['takers' => count($best_rows), 'average' => round(array_sum($perc) / count($perc), 2),
            'highest' => max($perc), 'lowest' => min($perc),
            'top' => implode(', ', array_column(array_filter($best_rows, function ($r) use ($perc) { return (float)$r['percentage'] == (float)max($perc); }), 'fullname')),
            'low' => implode(', ', array_column(array_filter($best_rows, function ($r) use ($perc) { return (float)$r['percentage'] == (float)min($perc); }), 'fullname'))];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_attempt') {
    check_csrf();
    $attempt_id = (int)($_POST['attempt_id'] ?? 0);
    // Shared helper: also restores the retake grant when a REMEDIAL result is
    // deleted, so the student can retake the remedial (one sitting still
    // applies — the grant comes back only when no other remedial remains).
    [$ok, $msg] = delete_attempt_as_teacher($attempt_id, (int)$user['id']);
    set_flash($msg);
    header('Location: teacher_results.php?exam_id=' . $sel); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'retake_access') {
    check_csrf();
    $op = $_POST['op'] ?? '';
    $target_exam_id = (int)($_POST['target_exam_id'] ?? $sel);
    $sid = (int)($_POST['student_id'] ?? 0);
    // Verify this teacher owns the exam.
    $st = db()->prepare('SELECT id FROM exams WHERE id=? AND teacher_id=?');
    $st->execute([$target_exam_id, $user['id']]);
    if (!$st->fetch()) {
        set_flash('Exam not found.');
    } else {
        $use_col = has_per_student_retake();
        try {
            if ($op === 'revoke_one' && $sid) {
                if ($use_col) db()->prepare('UPDATE exam_students SET allow_retake=0 WHERE exam_id=? AND student_id=?')->execute([$target_exam_id, $sid]);
                else db()->prepare('UPDATE exams SET allow_retake=0 WHERE id=?')->execute([$target_exam_id]);
                set_flash('Retake cancelled for that student. The Retake button is now hidden on their side.');
            } elseif ($op === 'grant_one' && $sid) {
                if ($use_col) {
                    if (db_driver() === 'pgsql') {
                        db()->prepare('INSERT INTO exam_students (exam_id, student_id, allow_retake) VALUES (?, ?, 1) ON CONFLICT (exam_id, student_id) DO UPDATE SET allow_retake=1')->execute([$target_exam_id, $sid]);
                    } else {
                        db()->prepare('INSERT INTO exam_students (exam_id, student_id, allow_retake) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE allow_retake=1')->execute([$target_exam_id, $sid]);
                    }
                } else {
                    db()->prepare('UPDATE exams SET allow_retake=1 WHERE id=?')->execute([$target_exam_id]);
                }
                set_flash('Retake re-allowed for that student.');
            } elseif ($op === 'remove_one' && $sid) {
                db()->prepare('DELETE FROM exam_students WHERE exam_id=? AND student_id=?')->execute([$target_exam_id, $sid]);
                set_flash('Student removed from remedial list. They lose access to this private exam / retake.');
            } elseif ($op === 'revoke_all') {
                if ($use_col) db()->prepare('UPDATE exam_students SET allow_retake=0 WHERE exam_id=?')->execute([$target_exam_id]);
                db()->prepare('UPDATE exams SET allow_retake=0 WHERE id=?')->execute([$target_exam_id]);
                set_flash('All retakes cancelled for this exam. No student sees Retake now.');
            } elseif ($op === 'cap_existing') {
                // One-click fairness fix: cap already-stored remedial scores at passing.
                // Only touches assignees scoring above passing; normal students untouched.
                $est = db()->prepare('SELECT passing_percent FROM exams WHERE id=?');
                $est->execute([$target_exam_id]);
                $pass = (float)($est->fetchColumn() ?? 50);
                $lst = db()->prepare("SELECT a.id, a.total FROM attempts a
                    WHERE a.exam_id=? AND a.submitted_at IS NOT NULL AND a.percentage > ?
                    AND EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=a.exam_id AND es.student_id=a.student_id)");
                $lst->execute([$target_exam_id, $pass]);
                $over = $lst->fetchAll();
                $n = 0;
                if ($over) {
                    $upd = $flag_ok
                        ? db()->prepare('UPDATE attempts SET score=?, percentage=?, is_remedial=1 WHERE id=?')
                        : db()->prepare('UPDATE attempts SET score=?, percentage=? WHERE id=?');
                    foreach ($over as $o) {
                        $total = (float)$o['total'];
                        $ns = round($total * $pass / 100, 2);
                        if ((float)$ns == (int)$ns) $ns = (float)(int)$ns;
                        $upd->execute([$ns, round($pass, 2), $o['id']]);
                        $n++;
                    }
                }
                set_flash($n ? "Capped $n remedial score(s) at passing ($pass%)." : 'Nothing to cap — no remedial scores above passing.');
            } else {
                set_flash('Invalid request.');
            }
        } catch (Throwable $ex) {
            set_flash('Failed: ' . $ex->getMessage());
        }
    }
    header('Location: teacher_results.php?exam_id=' . $sel); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'remedial') {
    check_csrf();
    $mode = $_POST['remedial_mode'] ?? '';
    $target_exam_id = (int)($_POST['target_exam_id'] ?? 0);
    $student_ids = array_map('intval', $_POST['student_ids'] ?? []);
    $shuffle = !empty($_POST['shuffle_questions']);
    $allow_retake = !empty($_POST['allow_retake']);

    // Filter student_ids to only include existing users (prevent FK violation)
    if ($student_ids) {
        $placeholders = implode(',', array_fill(0, count($student_ids), '?'));
        $st = db()->prepare("SELECT id FROM users WHERE id IN ($placeholders)");
        $st->execute($student_ids);
        $valid_students = array_column($st->fetchAll(), 'id');
    } else {
        $valid_students = [];
    }

    // Per-student assignment: allow_retake applies ONLY to the selected list.
    // Never set exams.allow_retake globally here (that leaked Retake to all).
    $use_per_student = has_per_student_retake();
    $assign_students = function ($exam_id, $student_ids, $retake_flag = 0) use ($use_per_student) {
        $retake_flag = $retake_flag ? 1 : 0;
        if ($use_per_student) {
            if (db_driver() === 'pgsql') {
                $st = db()->prepare('INSERT INTO exam_students (exam_id, student_id, allow_retake) VALUES (?, ?, ?) ON CONFLICT (exam_id, student_id) DO UPDATE SET allow_retake=EXCLUDED.allow_retake');
            } else {
                $st = db()->prepare('INSERT INTO exam_students (exam_id, student_id, allow_retake) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE allow_retake=VALUES(allow_retake)');
            }
            foreach ($student_ids as $sid) { $st->execute([$exam_id, $sid, $retake_flag]); }
        } else {
            // Fallback for DBs where the v5h migration hasn't run yet.
            if (db_driver() === 'pgsql') {
                $st = db()->prepare('INSERT INTO exam_students (exam_id, student_id) VALUES (?, ?) ON CONFLICT DO NOTHING');
            } else {
                $st = db()->prepare('INSERT IGNORE INTO exam_students (exam_id, student_id) VALUES (?, ?)');
            }
            foreach ($student_ids as $sid) { $st->execute([$exam_id, $sid]); }
        }
    };

    if ($mode === 'existing' && $target_exam_id && $valid_students) {
        $st = db()->prepare('SELECT * FROM exams WHERE id=? AND teacher_id=?');
        $st->execute([$target_exam_id, $user['id']]);
        $target_exam = $st->fetch();
        if (!$target_exam) { set_flash('Target exam not found.'); }
        else {
            // Shuffle is exam-wide presentation; retake is per-student permission.
            db()->prepare("UPDATE exams SET shuffle_questions=?, status='published' WHERE id=?")
                ->execute([$shuffle ? 1 : 0, $target_exam_id]);
            $assign_students($target_exam_id, $valid_students, $allow_retake ? 1 : 0);
            set_flash('Assigned ' . count($valid_students) . ' student(s) to "' . $target_exam['title'] . '".' . ($shuffle ? ' Shuffle enabled.' : '') . ($allow_retake ? ' Retake allowed (selected students only).' : ''));
        }
    } elseif ($mode === 'new' && $valid_students) {
        $title = trim($_POST['new_title'] ?? '');
        $desc = trim($_POST['new_description'] ?? '');
        $time_limit = max(1, (int)($_POST['new_time_limit'] ?? 60));
        $passing = min(100, max(0, (float)($_POST['new_passing'] ?? 50)));
        if ($title === '') { set_flash('New exam title is required.'); }
        else {
            db()->beginTransaction();
            try {
                // NOTE: section_id=NULL + private-visibility rule in student
                // pages means this exam is visible ONLY to assigned students.
                // exams.allow_retake stays 0; per-student flag carries permission.
                if (db_driver() === 'pgsql') {
                    $st = db()->prepare("INSERT INTO exams (title, description, teacher_id, section_id, time_limit_minutes, passing_percent, status, shuffle_questions, allow_retake) VALUES (?, ?, ?, NULL, ?, ?, 'published', ?, 0) RETURNING id");
                    $st->execute([$title, $desc ?: null, $user['id'], $time_limit, $passing, $shuffle ? 1 : 0]);
                    $new_exam_id = (int)$st->fetchColumn();
                } else {
                    $st = db()->prepare('INSERT INTO exams (title, description, teacher_id, section_id, time_limit_minutes, passing_percent, status, shuffle_questions, allow_retake) VALUES (?, ?, ?, NULL, ?, ?, "published", ?, 0)');
                    $st->execute([$title, $desc ?: null, $user['id'], $time_limit, $passing, $shuffle ? 1 : 0]);
                    $new_exam_id = (int)db()->lastInsertId();
                }

                $st = db()->prepare('SELECT * FROM questions WHERE exam_id=? ORDER BY sort_order, id');
                $st->execute([$sel]); $src_questions = $st->fetchAll();
                // Carry images along when the source rows have them (the
                // columns only exist after ensure_question_images() has run).
                $imgCols = array_values(array_intersect(
                    ['question_image', 'option_a_image', 'option_b_image', 'option_c_image', 'option_d_image'],
                    $src_questions ? array_keys($src_questions[0]) : []
                ));
                $ins = db()->prepare('INSERT INTO questions (exam_id, question_text, qtype, option_a, option_b, option_c, option_d, steps_data, correct_answer, points, sort_order'
                    . ($imgCols ? ', ' . implode(', ', $imgCols) : '') . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?'
                    . str_repeat(', ?', count($imgCols)) . ')');
                foreach ($src_questions as $q) {
                    $vals = [$new_exam_id, $q['question_text'], $q['qtype'], $q['option_a'], $q['option_b'], $q['option_c'], $q['option_d'], $q['steps_data'] ?? null, $q['correct_answer'], $q['points'], $q['sort_order']];
                    foreach ($imgCols as $c) $vals[] = $q[$c] ?? null;
                    $ins->execute($vals);
                }

                $assign_students($new_exam_id, $valid_students, $allow_retake ? 1 : 0);

                db()->commit();
                set_flash('Created remedial exam "' . $title . '" with ' . count($src_questions) . ' questions, assigned to ' . count($valid_students) . ' student(s).' . ($shuffle ? ' Shuffle enabled.' : '') . ($allow_retake ? ' Retake allowed (selected students only).' : ''));
            } catch (Throwable $ex) {
                db()->rollBack();
                set_flash('Failed to create remedial exam: ' . $ex->getMessage());
            }
        }
    } else {
        set_flash('Invalid remedial request.');
    }
    header('Location: teacher_results.php?exam_id=' . $sel); exit;
}

$failed_students = [];
if ($sel && $best_rows) {
    $passing = null;
    foreach ($exams as $x) { if ((int)$x['id'] === $sel) { $passing = (float)$x['passing_percent']; break; } }
    if ($passing !== null) {
        $failed_students = array_filter($best_rows, fn($r) => (float)$r['percentage'] < $passing);
        // Deduplicate by student_id (in case same student has multiple best attempts with same score)
        $failed_students = array_values(array_unique($failed_students, SORT_REGULAR));
    }
}

$other_exams = array_filter($exams, fn($x) => (int)$x['id'] !== $sel);

// Remedial / retake access list for the selected exam (per-student grants).
$assigned_list = [];
$sel_allow_global = 0;
if ($sel) {
    foreach ($exams as $x) { if ((int)$x['id'] === $sel) { $sel_allow_global = !empty($x['allow_retake']); break; } }
    try {
        if (has_per_student_retake()) {
            $st = db()->prepare("SELECT es.exam_id, es.student_id, es.allow_retake, u.fullname, s.name AS section_name,
                (SELECT MAX(a.id) FROM attempts a WHERE a.exam_id=es.exam_id AND a.student_id=es.student_id AND a.submitted_at IS NOT NULL) AS done_id
                FROM exam_students es JOIN users u ON u.id=es.student_id
                LEFT JOIN sections s ON s.id=u.section_id
                WHERE es.exam_id=? ORDER BY u.fullname");
            $st->execute([$sel]);
        } else {
            $st = db()->prepare("SELECT es.exam_id, es.student_id, 0 AS allow_retake, u.fullname, s.name AS section_name,
                (SELECT MAX(a.id) FROM attempts a WHERE a.exam_id=es.exam_id AND a.student_id=es.student_id AND a.submitted_at IS NOT NULL) AS done_id
                FROM exam_students es JOIN users u ON u.id=es.student_id
                LEFT JOIN sections s ON s.id=u.section_id
                WHERE es.exam_id=? ORDER BY u.fullname");
            $st->execute([$sel]);
        }
        $assigned_list = $st->fetchAll();
    } catch (Throwable $e) { $assigned_list = []; }
}

$title = 'Exam Results';
$mpl = null;
if ($best_rows) {
    $total = (float)$best_rows[0]['total'];
    $cut = round($total * 0.6, 2);
    $grp = function ($list) use ($cut, $total) {
        $reach = 0; $sum = 0;
        foreach ($list as $r) { $sum += (float)$r['score']; if ((float)$r['score'] >= $cut) $reach++; }
        $n = count($list);
        return ['n' => $n, 'reach' => $reach,
            // % that reached the MPL: passers / total number of takers
            // (male/female are re-based on all takers right after $mpl is built)
            'pct' => ($n > 0) ? round($reach / $n * 100, 2) : 0,
            'mps' => ($n > 0 && $total > 0) ? round($sum / $n / $total * 100, 2) : null];
    };
    $male = array_values(array_filter($best_rows, function ($r) { return ($r['gender'] ?? '') === 'Male'; }));
    $female = array_values(array_filter($best_rows, function ($r) { return ($r['gender'] ?? '') === 'Female'; }));
    $mpl = ['cut' => $cut, 'pct' => ($total > 0) ? round($cut / $total * 100, 1) : 0, 'total' => $best_rows[0]['total'],
        'all' => $grp($best_rows), 'male' => $grp($male), 'female' => $grp($female)];

    // Passer = learner who obtained the MPL. Denominator is the TOTAL number
    // of takers for every row:
    //   Male   = male passers / total takers
    //   Female = female passers / total takers
    //   All    = total passers / total takers  (already how 'all' is computed)
    $total_takers = count($best_rows);
    $mpl['male']['pct']   = ($total_takers > 0) ? round($mpl['male']['reach'] / $total_takers * 100, 2) : 0;
    $mpl['female']['pct'] = ($total_takers > 0) ? round($mpl['female']['reach'] / $total_takers * 100, 2) : 0;
}
$topn = isset($_GET['topn']) ? max(1, min(20, (int)$_GET['topn'])) : 5;
// Actual item numbers (1..N) as the exam lists them, by sort_order.
$item_no_map = [];
if ($sel) {
    $st = db()->prepare('SELECT id FROM questions WHERE exam_id=? ORDER BY sort_order, id');
    $st->execute([$sel]);
    $n = 0;
    foreach ($st->fetchAll() as $qr) { $item_no_map[$qr['id']] = ++$n; }
}
$analysis = [];
$item_analysis = [];
if ($sel && $best_rows) {
    $st = db()->prepare("SELECT q.id, q.question_text, q.qtype, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, q.steps_data, q.points,
        COUNT(an.id) AS tries, COALESCE(SUM(an.is_correct),0) AS got
        FROM questions q LEFT JOIN answers an ON an.question_id=q.id
        LEFT JOIN attempts t ON t.id=an.attempt_id AND t.submitted_at IS NOT NULL
        JOIN (
            SELECT bt.id AS best_id
            FROM attempts bt
            WHERE bt.exam_id=? AND bt.submitted_at IS NOT NULL
              AND NOT EXISTS (
                SELECT 1 FROM attempts b2
                WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
                  AND b2.submitted_at IS NOT NULL
                  AND (b2.percentage > bt.percentage
                    OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                    OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
              )
        ) best ON best.best_id=t.id
        WHERE q.exam_id=? AND (an.id IS NULL OR t.id IS NOT NULL)
        GROUP BY q.id, q.question_text, q.qtype, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_answer, q.steps_data, q.points
        ORDER BY MIN(q.sort_order), MIN(q.id)");
    $st->execute([$sel, $sel]);
    foreach ($st->fetchAll() as $r) {
        $tries = (int)$r['tries'];
        if ($tries > 0) {
            $pct = round($r['got'] / $tries * 100, 1);
            $item_no = $item_no_map[$r['id']] ?? 0;
            $analysis[] = ['text' => $r['question_text'], 'item_no' => $item_no, 'pct' => $pct, 'got' => $r['got'], 'tries' => $tries];
            
            // Item analysis for each question
            $item = [
                'id' => $r['id'],
                'item_no' => $item_no,
                'text' => $r['question_text'],
                'qtype' => $r['qtype'],
                'pct' => $pct,
                'tries' => $tries,
                'got' => $r['got'],
                'points' => $r['points'],
            ];
            
            if ($r['qtype'] === 'mcq') {
                // Distractor analysis
                $st2 = db()->prepare("SELECT an.student_answer, COUNT(*) as cnt,
                    COALESCE(SUM(an.is_correct),0) as correct_cnt
                    FROM answers an
                    LEFT JOIN attempts t ON t.id=an.attempt_id AND t.submitted_at IS NOT NULL
                    JOIN (
                        SELECT bt.id AS best_id
                        FROM attempts bt
                        WHERE bt.exam_id=? AND bt.submitted_at IS NOT NULL
                          AND NOT EXISTS (
                            SELECT 1 FROM attempts b2
                            WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
                              AND b2.submitted_at IS NOT NULL
                              AND (b2.percentage > bt.percentage
                                OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                                OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
                          )
                    ) best ON best.best_id=t.id
                    WHERE an.question_id=? AND t.id IS NOT NULL
                    GROUP BY an.student_answer");
                $st2->execute([$sel, $r['id']]);
                $distractors = [];
                foreach ($st2->fetchAll() as $d) {
                    $ans = $d['student_answer'] ?? '';
                    $distractors[strtoupper(substr($ans, 0, 1))] = [
                        'count' => (int)$d['cnt'],
                        'pct' => round($d['cnt'] / $tries * 100, 1),
                        'is_correct' => (strtoupper(substr($ans, 0, 1)) === strtoupper($r['correct_answer'])),
                    ];
                }
                $item['distractors'] = $distractors;
            } elseif ($r['qtype'] === 'arrangingsteps') {
                // Per-step breakdown: at each position, how many students
                // placed the correct step there (mirrors the position-by-position grader).
                $correct_seq = array_values(array_filter(array_map('trim', explode('-', trim((string)$r['correct_answer'])))));
                $steps_meta = json_decode($r['steps_data'] ?? '[]', true);
                $step_text = [];
                if (is_array($steps_meta)) {
                    foreach ($steps_meta as $sm) {
                        $step_text[(string)($sm['step'] ?? '')] = $sm['text'] ?? '';
                    }
                }
                // All best-attempt submitted orders for this question
                $st2 = db()->prepare("SELECT an.student_answer
                    FROM answers an
                    LEFT JOIN attempts t ON t.id=an.attempt_id AND t.submitted_at IS NOT NULL
                    JOIN (
                        SELECT bt.id AS best_id
                        FROM attempts bt
                        WHERE bt.exam_id=? AND bt.submitted_at IS NOT NULL
                          AND NOT EXISTS (
                            SELECT 1 FROM attempts b2
                            WHERE b2.exam_id=bt.exam_id AND b2.student_id=bt.student_id
                              AND b2.submitted_at IS NOT NULL
                              AND (b2.percentage > bt.percentage
                                OR (b2.percentage = bt.percentage AND b2.is_remedial > bt.is_remedial)
                                OR (b2.percentage = bt.percentage AND b2.is_remedial = bt.is_remedial AND b2.id > bt.id))
                          )
                    ) best ON best.best_id=t.id
                    WHERE an.question_id=? AND t.id IS NOT NULL AND an.student_answer IS NOT NULL");
                $st2->execute([$sel, $r['id']]);
                $orders = $st2->fetchAll();

                $total_steps = count($correct_seq);
                $pos_counts = array_fill(0, $total_steps, 0);
                foreach ($orders as $o) {
                    $sub = array_values(array_filter(array_map('trim', explode('-', (string)$o['student_answer']))));
                    for ($i = 0; $i < $total_steps; $i++) {
                        if (isset($sub[$i]) && $sub[$i] === $correct_seq[$i]) $pos_counts[$i]++;
                    }
                }
                $n_ans = count($orders);
                $step_breakdown = [];
                for ($i = 0; $i < $total_steps; $i++) {
                    $cstep = $correct_seq[$i];
                    $step_breakdown[] = [
                        'pos'        => $i + 1,
                        'step_no'    => $cstep,
                        'text'       => $step_text[$cstep] ?? ('Step ' . $cstep),
                        'got'        => $pos_counts[$i],
                        'answers'    => $n_ans,
                        'pct'        => $n_ans > 0 ? round($pos_counts[$i] / $n_ans * 100, 1) : 0,
                    ];
                }
                $item['steps'] = $step_breakdown;
            }
            $item_analysis[] = $item;
        }
    }
    usort($analysis, function ($a, $b) { return $b['pct'] <=> $a['pct']; });
}
$sort = $_GET['sort'] ?? 'score';
if (!in_array($sort, ['score', 'date', 'name'], true)) $sort = 'score';
$sdir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$cmp = function ($a, $b) use ($sort, $sdir) {
    switch ($sort) {
        case 'date': $c = strcmp($a['submitted_at'], $b['submitted_at']); break;
        case 'name':
            $an = ($a['lastname'] ?? '') !== '' ? $a['lastname'] . ' ' . $a['firstname'] : $a['fullname'];
            $bn = ($b['lastname'] ?? '') !== '' ? $b['lastname'] . ' ' . $b['firstname'] : $b['fullname'];
            $c = strnatcasecmp($an, $bn); break;
        default: $c = (float)$a['percentage'] <=> (float)$b['percentage'];
    }
    return $sdir === 'asc' ? $c : -$c;
};
if ($rows) usort($rows, $cmp);
if ($best_rows) usort($best_rows, $cmp);
function sort_link($label, $key) {
    global $sel, $topn, $sort, $sdir;
    if ($sort === $key) {
        $nd = $sdir === 'desc' ? 'asc' : 'desc';
    } else {
        $nd = $key === 'name' ? 'asc' : 'desc';
    }
    $arrow = $sort === $key ? ($sdir === 'desc' ? ' ▼' : ' ▲') : '';
    return '<a href="teacher_results.php?exam_id=' . $sel . '&topn=' . $topn . '&sort=' . $key . '&dir=' . $nd . '">' . e($label) . $arrow . '</a>';
}
include __DIR__ . '/includes/header.php';
$selTitle = '';
foreach ($exams as $x) { if ((int)$x['id'] === $sel) { $selTitle = $x['title']; break; } }
?>
<div class="card print-only" style="text-align:center">
  <h2 style="margin:0"><?= e($selTitle !== '' ? $selTitle : 'Exam Results') ?></h2>
  <p class="hint" style="margin:4px 0">Summary of scores · generated <?= date('Y-m-d H:i') ?></p>
</div>
<div class="card no-print toolbar">
  <form method="get" class="tb-form">
    <?php if ($exams): ?>
    <div class="tb-field">
      <span class="tb-cap">Exam</span>
      <div class="tb-join">
        <select name="exam_id" aria-label="Select exam">
          <?php foreach ($exams as $x): ?><option value="<?= $x['id'] ?>" <?= $sel === (int)$x['id'] ? 'selected' : '' ?>><?= e($x['title']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn tb-go" type="submit">View</button>
      </div>
    </div>
    <div class="tb-sep" aria-hidden="true"></div>
    <?php endif; ?>

    <?php if ($best_rows || $failed_students || !empty($assigned_list) || !empty($sel_allow_global)): ?>
    <div class="tb-field">
      <span class="tb-cap">Actions</span>
      <div class="tb-btns">
        <?php if ($best_rows): ?>
        <a class="btn ghost tb-btn" href="teacher_summary_download.php?exam_id=<?= $sel ?>" title="Download summary of scores as PDF">⬇ Summary PDF</a>
        <a class="btn ghost tb-btn" href="teacher_summary_excel.php?exam_id=<?= $sel ?>" title="Download summary of scores as Excel">⬇ Summary Excel</a>
        <button type="button" class="btn ghost tb-btn" onclick="openMplReportModal()" title="Statistical report: MPL + score summary">📈 Statistical Report</button>
        <button type="button" class="btn ghost tb-btn" onclick="openItemAnalysisModal()" title="Per-question difficulty">📊 Item Analysis</button>
        <?php endif; ?>
        <?php if ($failed_students || !empty($assigned_list) || !empty($sel_allow_global)): ?>
        <button type="button" class="btn ok tb-btn" onclick="openRemedialModal()" title="Create remedial / manage retakes">🩺 Remedial<?= count($failed_students) ? ' <span class="tb-count">' . (int)count($failed_students) . '</span>' : '' ?></button>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </form>
</div>
<?php if ($sel && $summary): ?>
<div class="stats">
  <div class="grid two stats-top">
    <div class="card stat"><div class="n"><?= $summary['takers'] ?></div><div class="l">Takers</div></div>
    <div class="card stat"><div class="n"><?= $summary['average'] ?>%</div><div class="l">Average (summary)</div></div>
    <div class="card stat"><div class="n n-ok">🏆 <?= $summary['highest'] ?>%</div><div class="l">Highest</div><div class="l names" title="<?= e($summary['top']) ?>"><?= e($summary['top']) ?></div></div>
    <div class="card stat"><div class="n n-bad"><?= $summary['lowest'] ?>%</div><div class="l">Lowest</div><div class="l names" title="<?= e($summary['low']) ?>"><?= e($summary['low']) ?></div></div>
  </div>
  <?php if ($mpl !== null): ?>
  <div class="grid two stats-mpl">
    <div class="card stat">
      <div class="n"><?= $mpl['cut'] ?> pts</div>
      <div class="l">MPL — minimum proficiency level</div>
      <div class="l sub"><?= $mpl['pct'] ?>% of <?= e($mpl['total']) ?> points</div>
      <div class="split">
        <div class="row"><span>Male MPL</span><b><?= $mpl['male']['reach'] ?>/<?= $mpl['male']['n'] ?> (<?= $mpl['male']['pct'] ?>%)</b></div>
        <div class="row"><span>Female MPL</span><b><?= $mpl['female']['reach'] ?>/<?= $mpl['female']['n'] ?> (<?= $mpl['female']['pct'] ?>%)</b></div>
        <div class="row row-all"><span>All MPL</span><b><?= $mpl['all']['reach'] ?>/<?= $mpl['all']['n'] ?> (<?= $mpl['all']['pct'] ?>%)</b></div>
      </div>
    </div>
    <div class="card stat">
      <div class="n"><?= $mpl['all']['mps'] ?>%</div>
      <div class="l">MPS — mean percentage score</div>
      <div class="l sub">Average of best scores</div>
      <div class="split">
        <div class="row"><span>Male MPS</span><b><?= $mpl['male']['mps'] === null ? '—' : $mpl['male']['mps'] . '%' ?></b></div>
        <div class="row"><span>Female MPS</span><b><?= $mpl['female']['mps'] === null ? '—' : $mpl['female']['mps'] . '%' ?></b></div>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($analysis): ?>
<div class="card no-print">
  <h3 style="margin-top:0">Question analysis
    <small class="hint">Top
      <?php foreach ([3, 5, 10] as $n): ?><a href="teacher_results.php?exam_id=<?= $sel ?>&topn=<?= $n ?>&sort=<?= $sort ?>&dir=<?= $sdir ?>"><?= $n ?></a><?= $n !== 10 ? ' · ' : '' ?><?php endforeach; ?>
    </small>
    <a class="btn small ghost" style="float:right;margin-top:4px" href="teacher_analysis_download.php?exam_id=<?= $sel ?>&topn=<?= $topn ?>">⬇ Download (Excel)</a>
  </h3>
  <div class="grid two">
    <div><h4 style="color:var(--ok)">✓ Easiest <?= $topn ?></h4>
      <ol><?php foreach (array_slice($analysis, 0, $topn) as $a): ?>
        <li>Item <?= (int)$a['item_no'] ?>: <?= e(mb_strimwidth($a['text'], 0, 90, '…')) ?> — <b><?= $a['pct'] ?>%</b> <small class="hint">(<?= $a['got'] ?>/<?= $a['tries'] ?> correct)</small></li>
      <?php endforeach; ?></ol></div>
    <div><h4 style="color:var(--bad)">✗ Hardest <?= $topn ?></h4>
      <ol><?php foreach (array_slice(array_reverse($analysis), 0, $topn) as $a): ?>
        <li>Item <?= (int)$a['item_no'] ?>: <?= e(mb_strimwidth($a['text'], 0, 90, '…')) ?> — <b><?= $a['pct'] ?>%</b> <small class="hint">(<?= $a['got'] ?>/<?= $a['tries'] ?> correct)</small></li>
      <?php endforeach; ?></ol></div>
  </div>
</div>
<?php endif; ?>
<?php if ($best_rows): ?>
<div class="card">
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
    <input type="text" id="result-search" placeholder="🔍 Search student name..." style="flex:1;min-width:220px" oninput="filterResultRows()">
    <small class="hint" id="result-count"><?= count($best_rows) ?> student(s)</small>
  </div>
  <div class="table-wrap"><table id="results-table">
  <tr><th>#</th><th><?= sort_link('Student', 'name') ?></th><th>Section</th><th><?= sort_link('Score', 'score') ?></th><th><?= sort_link('%', 'score') ?></th><th><?= sort_link('Submitted', 'date') ?></th><th></th></tr>
  <?php $i = 1; foreach ($best_rows as $r): ?>
  <tr><td><?= $i++ ?></td><td class="student-name"><?= e($r['fullname']) ?></td><td><?= e($r['section_name'] ?? '—') ?></td>
  <td><?= e($r['score']) ?>/<?= e($r['total']) ?></td><td><b><?= e($r['percentage']) ?>%</b><?= !empty($r['is_remedial']) ? ' ' . remedial_badge($origByStudent[(int)$r['student_id']] ?? null, $passing, 'teacher_review.php?attempt_id=' . (int)($origByStudent[(int)$r['student_id']]['id'] ?? 0)) : '' ?></td><td><?= e(date('m-d-Y H:i:s', strtotime($r['submitted_at']))) ?></td>
  <td><div class="btnrow" style="margin:0;gap:4px">
    <a class="btn small ghost" href="teacher_review.php?attempt_id=<?= $r['id'] ?>">Review</a>
    <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0" onsubmit="return confirm('<?= e(!empty($r['is_remedial'])
        ? 'Delete this REMEDIAL result? The student will be able to retake the remedial.'
        : 'Delete this attempt? The student will be able to retake the exam.') ?>');">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="delete_attempt">
      <input type="hidden" name="attempt_id" value="<?= (int)$r['id'] ?>">
      <button class="btn small danger" type="submit">Delete</button>
    </form>
  </div></td></tr>
  <?php endforeach; ?>
  </table></div>
  <p class="hint" id="no-results" style="display:none;text-align:center;padding:12px">No students match your search.</p>
</div>
<script>
function filterResultRows() {
  var q = document.getElementById('result-search').value.toLowerCase().trim();
  var rows = document.querySelectorAll('#results-table tr:not(:first-child)');
  var shown = 0;
  rows.forEach(function (row) {
    var name = (row.querySelector('.student-name')?.textContent || '').toLowerCase();
    var match = name.indexOf(q) !== -1;
    row.style.display = match ? '' : 'none';
    if (match) shown++;
  });
  document.getElementById('result-count').textContent = shown + ' student(s)';
  document.getElementById('no-results').style.display = shown === 0 ? 'block' : 'none';
}
</script>
<?php endif; ?>
<div id="remedial-modal" class="modal" style="display:none">
  <div class="modal-backdrop" onclick="closeRemedialModal()"></div>
  <div class="modal-content card" style="max-width:700px;width:90%;max-height:90vh;overflow:auto" onclick="event.stopPropagation()">
    <h3 style="margin-top:0">🩺 Create Remedial</h3>
    <p class="hint">Exam: <b><?= e($selTitle) ?></b> · <b><?= count($failed_students) ?></b> student(s) below passing</p>
    <form method="post" id="remedial-form" action="teacher_results.php?exam_id=<?= $sel ?>">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="remedial">
      <input type="hidden" name="remedial_mode" value="existing">
      <label>Select Exam</label>
      <select name="target_exam_id" required>
        <?php foreach ($exams as $x): if ((int)$x['id'] === $sel): ?><option value="<?= $x['id'] ?>" selected><?= e($x['title']) ?></option><?php endif; endforeach; ?>
      </select>
      <div class="grid two" style="margin-top:12px">
        <div><label><input type="checkbox" name="shuffle_questions" value="1"> Shuffle questions</label></div>
        <div><label><input type="checkbox" name="allow_retake" value="1"> Allow retake <small class="hint">(selected students only)</small></label></div>
      </div>
      <label>Assign to Students</label>
      <div style="max-height:200px;overflow:auto;border:1px solid var(--line);border-radius:8px;padding:8px">
        <?php foreach ($failed_students as $fs): ?>
        <label style="display:flex;align-items:center;gap:8px;padding:4px 0">
          <input type="checkbox" name="student_ids[]" value="<?= $fs['student_id'] ?>" checked>
          <span><?= e($fs['fullname']) ?> <small class="hint">(<?= e($fs['section_name'] ?? '—') ?> · <?= e($fs['percentage']) ?>%)</small></span>
        </label>
        <?php endforeach; ?>
      </div>
      <div class="btnrow">
        <button class="btn ok" type="submit">Assign Remedial</button>
        <button type="button" class="btn ghost" onclick="closeRemedialModal()">Cancel</button>
      </div>
    </form>
    <hr style="margin:16px 0;border:none;border-top:1px solid var(--line)">
    <div id="retake-access">
      <h3 style="margin:0">🛑 Remedial / Retake access <small class="hint">— cancel to remove the Retake button on student side</small></h3>
      <?php if ($sel_allow_global): ?>
        <p class="hint" style="color:var(--bad)">⚠️ This exam still allows retake <b>for everyone</b> (legacy global flag). Cancel it below so only your selected list can retake.</p>
      <?php endif; ?>
      <?php if ($assigned_list): ?>
      <p class="hint" style="margin:4px 0">Only students below with <b>Retake: Yes</b> see the Retake button. Cancelling hides it immediately.</p>
      <div style="max-height:220px;overflow:auto;border:1px solid var(--line);border-radius:8px">
      <table style="width:100%;font-size:.85rem">
        <tr><th style="text-align:left;padding:6px">Student</th><th style="padding:6px">Retake?</th><th style="padding:6px"></th></tr>
        <?php foreach ($assigned_list as $al): ?>
        <tr style="border-top:1px solid var(--line)">
          <td style="padding:6px"><?= e($al['fullname']) ?> <small class="hint">(<?= e($al['section_name'] ?? '—') ?> · <?= $al['done_id'] ? 'Taken ✓' : 'Not yet' ?>)</small></td>
          <td style="padding:6px;text-align:center"><?= !empty($al['allow_retake']) ? '<span class="badge b-published">Yes</span>' : '<span class="hint">No</span>' ?></td>
          <td style="padding:6px"><div class="btnrow" style="margin:0;gap:4px;justify-content:flex-end">
            <?php if (!empty($al['allow_retake'])): ?>
            <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0" onsubmit="return confirm('Cancel retake for this student? The Retake button will disappear on their side.');">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="retake_access">
              <input type="hidden" name="op" value="revoke_one">
              <input type="hidden" name="target_exam_id" value="<?= $sel ?>">
              <input type="hidden" name="student_id" value="<?= (int)$al['student_id'] ?>">
              <button class="btn small danger" type="submit">Cancel retake</button>
            </form>
            <?php else: ?>
            <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="retake_access">
              <input type="hidden" name="op" value="grant_one">
              <input type="hidden" name="target_exam_id" value="<?= $sel ?>">
              <input type="hidden" name="student_id" value="<?= (int)$al['student_id'] ?>">
              <button class="btn small ok" type="submit">Allow retake</button>
            </form>
            <?php endif; ?>
            <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0" onsubmit="return confirm('Remove this student from the remedial list entirely?');">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="retake_access">
              <input type="hidden" name="op" value="remove_one">
              <input type="hidden" name="target_exam_id" value="<?= $sel ?>">
              <input type="hidden" name="student_id" value="<?= (int)$al['student_id'] ?>">
              <button class="btn small ghost" type="submit">Remove</button>
            </form>
          </div></td>
        </tr>
        <?php endforeach; ?>
      </table>
      </div>
      <div class="btnrow">
        <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0" onsubmit="return confirm('Cancel ALL retakes for this exam? No student will see Retake.');">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="retake_access">
          <input type="hidden" name="op" value="revoke_all">
          <input type="hidden" name="target_exam_id" value="<?= $sel ?>">
          <button class="btn small danger" type="submit">Cancel all retakes</button>
        </form>
        <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0" onsubmit="return confirm('Cap all existing remedial scores above passing down to passing? E.g. 17/20 -> 12/20. Normal students untouched.');">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="retake_access">
          <input type="hidden" name="op" value="cap_existing">
          <input type="hidden" name="target_exam_id" value="<?= $sel ?>">
          <button class="btn small ok" type="submit">Cap old scores at passing</button>
        </form>
      </div>
      <?php else: ?>
      <p class="hint">No students on the remedial list yet — assign above. <?php if ($sel_allow_global): ?>Global retake is ON — use below to turn it off.<?php endif; ?></p>
      <?php if ($sel_allow_global): ?>
      <div class="btnrow">
        <form method="post" action="teacher_results.php?exam_id=<?= $sel ?>" style="margin:0" onsubmit="return confirm('Turn off global retake? No student will see Retake.');">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="retake_access">
          <input type="hidden" name="op" value="revoke_all">
          <input type="hidden" name="target_exam_id" value="<?= $sel ?>">
          <button class="btn small danger" type="submit">Turn off retake for all</button>
        </form>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

<div id="item-analysis-modal" class="modal" style="display:none">
  <div class="modal-backdrop" onclick="closeItemAnalysisModal()"></div>
  <div class="modal-content card" style="max-width:900px;width:95%;max-height:90vh;overflow:auto" onclick="event.stopPropagation()">
    <h3 style="margin-top:0">📊 Item Analysis: <?= e($selTitle) ?></h3>
    <p class="hint">Based on best attempt per student (<?= count($best_rows) ?> students)</p>
    <div style="max-height:60vh;overflow:auto">
      <table style="width:100%;border-collapse:collapse;font-size:.85rem">
        <thead style="position:sticky;top:0;background:var(--card);z-index:1">
          <tr style="border-bottom:2px solid var(--line)">
            <th style="text-align:left;padding:8px">#</th>
            <th style="text-align:left;padding:8px">Question</th>
            <th style="text-align:center;padding:8px">Type</th>
            <th style="text-align:center;padding:8px">Correct</th>
            <th style="text-align:center;padding:8px">Total</th>
            <th style="text-align:center;padding:8px">P-value</th>
            <th style="text-align:center;padding:8px">Discrim.</th>
            <th style="text-align:center;padding:8px">Distractors</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($item_analysis as $ia): ?>
          <tr style="border-bottom:1px solid var(--line)">
            <td style="padding:8px;font-weight:600"><?= (int)$ia['item_no'] ?></td>
            <td style="padding:8px;max-width:300px"><?= e(mb_strimwidth($ia['text'], 0, 120, '…')) ?></td>
            <td style="text-align:center;padding:8px"><span class="badge b-<?= $ia['qtype'] === 'mcq' ? 'draft' : ($ia['qtype'] === 'truefalse' ? 'published' : 'closed') ?>"><?= e($ia['qtype']) ?></span></td>
            <td style="text-align:center;padding:8px;color:var(--ok);font-weight:600"><?= $ia['got'] ?></td>
            <td style="text-align:center;padding:8px;color:var(--ink);font-weight:600"><?= $ia['tries'] ?></td>
            <td style="text-align:center;padding:8px">
              <span style="color:<?= $ia['pct'] < 30 ? 'var(--bad)' : ($ia['pct'] > 90 ? 'var(--warn)' : 'var(--ok)') ?>;font-weight:600"><?= $ia['pct'] ?>%</span>
            </td>
            <td style="text-align:center;padding:8px">
              <span style="color:var(--muted)">—</span>
              <small class="hint">Point-biserial</small>
            </td>
            <td style="padding:8px">
              <?php if ($ia['qtype'] === 'mcq' && !empty($ia['distractors'])): ?>
                <div style="font-size:.75rem;line-height:1.4">
                  <?php foreach (['A','B','C','D'] as $opt): if (!empty($ia['distractors'][$opt])): $d = $ia['distractors'][$opt]; ?>
                    <div style="display:flex;gap:4px;align-items:center">
                      <span style="font-weight:<?= $d['is_correct'] ? '700' : '400' ?>;color:<?= $d['is_correct'] ? 'var(--ok)' : 'var(--ink)' ?>"><?= $opt ?>.</span>
                      <span style="color:var(--muted)"><?= $d['pct'] ?>%</span>
                      <?= $d['is_correct'] ? '<span class="badge b-published" style="font-size:.6rem">key</span>' : '' ?>
                    </div>
                  <?php endif; endforeach; ?>
                </div>
              <?php else: ?>
                <span class="hint">—</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php if ($ia['qtype'] === 'arrangingsteps' && !empty($ia['steps'])): ?>
            <?php foreach ($ia['steps'] as $s): ?>
            <tr style="border-bottom:1px solid var(--line);background:rgba(0,0,0,.02)">
              <td style="padding:6px 8px 6px 26px;color:var(--muted);font-weight:400"><?= (int)$ia['item_no'] ?>.<?= (int)$s['pos'] ?></td>
              <td style="padding:6px 8px;color:var(--muted)">
                <small class="hint">Step <?= (int)$s['pos'] ?> should be:</small>
                <?= e(mb_strimwidth($s['text'], 0, 110, '…')) ?>
              </td>
              <td style="text-align:center;padding:6px 8px"><span class="badge b-closed" style="font-size:.6rem">step</span></td>
              <td style="text-align:center;padding:6px 8px;color:var(--ok);font-weight:600"><?= (int)$s['got'] ?></td>
              <td style="text-align:center;padding:6px 8px;color:var(--ink);font-weight:600"><?= (int)$s['answers'] ?></td>
              <td style="text-align:center;padding:6px 8px">
                <span style="color:<?= $s['pct'] < 30 ? 'var(--bad)' : ($s['pct'] > 90 ? 'var(--warn)' : 'var(--ok)') ?>;font-weight:600"><?= $s['pct'] ?>%</span>
              </td>
              <td style="text-align:center;padding:6px 8px"><span class="hint">—</span></td>
              <td style="padding:6px 8px"><span class="hint">—</span></td>
            </tr>
            <?php endforeach; ?>
          <?php endif; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="btnrow" style="margin-top:12px">
      <a class="btn" href="teacher_item_analysis_download.php?exam_id=<?= $sel ?>">⬇ Download Excel</a>
      <button class="btn ghost" onclick="closeItemAnalysisModal()">Close</button>
    </div>
  </div>
</div>

<?php if ($best_rows): ?>
<?php
// Same figures as teacher_mpl_report.php, rendered as an in-page modal.
$r_total_takers = count($best_rows);
$r_male_n    = (int)$mpl['male']['n'];
$r_male_pass = (int)$mpl['male']['reach'];
$r_female_n    = (int)$mpl['female']['n'];
$r_female_pass = (int)$mpl['female']['reach'];
$r_all_pass    = (int)$mpl['all']['reach']; // learners who obtained the MPL, all genders
$r_male_pct   = $mpl['male']['pct'];
$r_female_pct = $mpl['female']['pct'];
$r_weighted   = round($r_male_pct + $r_female_pct, 2);
$r_label = ($selTitle !== '') ? $selTitle : 'EXAM';
$r_title = 'INDIVIDUAL REPORT ON THE RESULTS OF '
    . (function_exists('mb_strtoupper') ? mb_strtoupper($r_label, 'UTF-8') : strtoupper($r_label))
    . ' - MPL';
// Same heading for the summary-statistics table, but flagged as the MPS report.
$r_title_mps = 'INDIVIDUAL REPORT ON THE RESULTS OF '
    . (function_exists('mb_strtoupper') ? mb_strtoupper($r_label, 'UTF-8') : strtoupper($r_label))
    . ' - MPS';
// Summary statistics table: takers, items, highest, lowest, mean, MPS.
$r_items  = count($item_no_map);
$r_pts    = (float)$mpl['total'];
$r_scores = array_map(function ($r) { return (float)$r['score']; }, $best_rows);
$r_high   = max($r_scores);
$r_low    = min($r_scores);
$r_sum    = array_sum($r_scores);
$r_mean   = round($r_sum / count($r_scores), 2);
$r_mps    = $mpl['all']['mps'];
$r_fmt    = function ($n) { return rtrim(rtrim(number_format((float)$n, 2, '.', ','), '0'), '.'); };
?>
<div id="mpl-report-modal" class="modal" style="display:none">
  <div class="modal-backdrop" onclick="closeMplReportModal()"></div>
  <div class="modal-content card" style="max-width:1000px;width:96%;max-height:90vh;overflow:auto" onclick="event.stopPropagation()">
    <div style="text-align:center">
      <p style="margin:0;font-weight:700">DOÑA JUANA CHIOCO NATIONAL HIGH SCHOOL</p>
      <h3 style="margin:6px 0 2px"><?= e($r_title) ?></h3>
      <p class="hint" style="margin:0">Exam: <b><?= e($r_label) ?></b> · MPL: <b><?= $mpl['cut'] ?> points</b> (60% of <?= e($mpl['total']) ?>) · Best attempt per student</p>
    </div>

    <div class="table-wrap" style="margin-top:14px">
      <table style="min-width:940px">
        <tr>
          <th>Number of Male Takers</th>
          <th>Number of Female Takers</th>
          <th>Total Number of Takers</th>
          <th>Number of Male learners who obtained the MPL</th>
          <th>Number of Female learners who obtained the MPL</th>
          <th>Total Number of learners who obtained the MPL</th>
          <th>MPL of Male Takers</th>
          <th>MPL of Female Takers</th>
          <th>Weighted MPL</th>
        </tr>
        <tr style="text-align:center">
          <td><?= $r_male_n ?></td>
          <td><?= $r_female_n ?></td>
          <td><b><?= $r_total_takers ?></b></td>
          <td><?= $r_male_pass ?></td>
          <td><?= $r_female_pass ?></td>
          <td><b><?= $r_all_pass ?></b></td>
          <td><b><?= $r_male_pct ?>%</b></td>
          <td><b><?= $r_female_pct ?>%</b></td>
          <td><b><?= $r_weighted ?>%</b></td>
        </tr>
      </table>
    </div>

    <h3 style="margin:16px 0 6px;text-align:center"><?= e($r_title_mps) ?></h3>
    <div class="table-wrap">
      <table>
        <tr>
          <th>Total No. of Takers</th>
          <th>No. of Items</th>
          <th>Total Points</th>
          <th>Highest Score</th>
          <th>Lowest Score</th>
          <th>Mean</th>
          <th>MPS</th>
        </tr>
        <tr style="text-align:center">
          <td><b><?= $r_total_takers ?></b></td>
          <td><?= $r_items ?></td>
          <td><?= $r_fmt($r_pts) ?></td>
          <td><?= $r_fmt($r_high) ?></td>
          <td><?= $r_fmt($r_low) ?></td>
          <td><?= $r_fmt($r_mean) ?></td>
          <td><b><?= $r_fmt($r_mps) ?>%</b></td>
        </tr>
      </table>
      <p class="hint" style="margin:6px 0 0">Highest Score, Lowest Score and Mean are in points (out of the Total Points) · MPS = Mean ÷ Total Points × 100 · Best attempt per student</p>
    </div>

    <h4 style="margin:14px 0 4px">Computation</h4>
    <div class="hint" style="line-height:1.9">
      Mean = Σ scores ÷ No. of Takers = <?= $r_fmt($r_sum) ?> ÷ <?= $r_total_takers ?> = <b><?= $r_fmt($r_mean) ?></b><br>
      MPS = Mean ÷ Total Points × 100 = (<?= $r_fmt($r_sum) ?> ÷ <?= $r_total_takers ?>) ÷ <?= $r_fmt($r_pts) ?> × 100 = <b><?= $r_fmt($r_mps) ?>%</b><br>
      MPL of Male Takers = <?= $r_male_pass ?> ÷ <?= $r_total_takers ?> × 100 = <b><?= $r_male_pct ?>%</b><br>
      MPL of Female Takers = <?= $r_female_pass ?> ÷ <?= $r_total_takers ?> × 100 = <b><?= $r_female_pct ?>%</b><br>
      Weighted MPL = <?= $r_male_pct ?>% + <?= $r_female_pct ?>% = <b><?= $r_weighted ?>%</b>
    </div>

    <div class="btnrow" style="margin-top:14px">
      <button class="btn" type="button" onclick="printMplReport()">🖨 Print / Save as PDF</button>
      <a class="btn ghost" href="teacher_mpl_report.php?exam_id=<?= $sel ?>">Open full report page</a>
      <button class="btn ghost" type="button" onclick="closeMplReportModal()">Close</button>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  var modal = document.getElementById('remedial-modal');
  window.openRemedialModal = function () { modal.style.display = 'block'; document.body.style.overflow = 'hidden'; };
  window.closeRemedialModal = function () { modal.style.display = 'none'; document.body.style.overflow = ''; };
})();
(function () {
  var modal = document.getElementById('item-analysis-modal');
  window.openItemAnalysisModal = function () { modal.style.display = 'block'; document.body.style.overflow = 'hidden'; };
  window.closeItemAnalysisModal = function () { modal.style.display = 'none'; document.body.style.overflow = ''; };
})();
<?php if ($best_rows): ?>
(function () {
  var modal = document.getElementById('mpl-report-modal');
  if (!modal) return;
  window.openMplReportModal = function () { modal.style.display = 'block'; document.body.style.overflow = 'hidden'; };
  window.closeMplReportModal = function () { modal.style.display = 'none'; document.body.style.overflow = ''; };
  // Print ONLY the report: the body class switches on the print-only CSS below.
  window.printMplReport = function () {
    document.body.classList.add('print-mpl');
    var done = function () { document.body.classList.remove('print-mpl'); window.removeEventListener('afterprint', done); };
    window.addEventListener('afterprint', done);
    window.print();
    setTimeout(done, 2000); // fallback for browsers that never fire afterprint
  };
})();
<?php endif; ?>
</script>
<style>
.modal { position:fixed; top:0; left:0; right:0; bottom:0; z-index:100; display:flex; align-items:center; justify-content:center; padding:20px; }
.modal-backdrop { position:absolute; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,.5); }
.modal-content { position:relative; background:var(--card); border-radius:var(--radius); box-shadow:0 20px 40px rgba(0,0,0,.2); }

/* Results toolbar: exam picker left, grouped actions right */
.toolbar { padding: 12px 14px; }
.tb-form { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 14px 16px; }
.tb-field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.tb-cap { font-size: .66rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); }
.tb-join { display: flex; align-items: stretch; }
.tb-join select {
  width: auto; min-width: 240px; max-width: 330px; padding: 8px 10px; font-size: .95rem;
  border-radius: 8px 0 0 8px; border-right: 0;
}
.tb-join .tb-go { border-radius: 0 8px 8px 0; padding: 8px 18px; font-size: .95rem; }
.tb-btns { display: flex; flex-wrap: wrap; gap: 8px; }
.tb-btn { padding: 8px 13px; font-size: .92rem; border: 1px solid transparent; }
.tb-btn.ghost { background: #f2f4f7; color: #344054; border-color: var(--line); }
.tb-btn.ghost:hover { background: #e4e7ec; color: var(--ink); }
.tb-btn .tb-count {
  display: inline-block; min-width: 18px; padding: 0 5px; margin-left: 5px;
  background: rgba(255,255,255,.25); border-radius: 999px; font-size: .74rem; font-weight: 700;
}
.tb-sep { width: 1px; align-self: stretch; background: var(--line); }
@media (max-width: 680px) {
  .tb-sep { display: none; }
  .tb-join { width: 100%; }
  .tb-join select { min-width: 0; max-width: none; flex: 1; }
}

/* Summary stats: 4 KPI tiles on top, MPL / MPS breakdown cards below */
.stats { display: flex; flex-direction: column; gap: 12px; margin: 12px 0; }
.stats .card { margin: 0; }
.stats .stats-top { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.stats .card.stat {
  display: flex; flex-direction: column; justify-content: flex-start;
  padding: 14px 14px 13px; text-align: center;
}
.stats .stat .n { font-size: 1.7rem; line-height: 1.15; letter-spacing: -.01em; }
.stats .stat .n-ok { color: var(--ok); }
.stats .stat .n-bad { color: var(--bad); }
.stats .stat .l { font-size: .83rem; }
.stats .stat .l.names { font-size: .76rem; color: #98a2b3; margin-top: 4px; line-height: 1.4; word-break: break-word; }
.stats .stat .l.sub { font-size: .78rem; color: #98a2b3; margin-top: 2px; }
/* MPL / MPS cards: left-aligned with a divider before the gender rows */
.stats-mpl .card.stat { text-align: left; }
.stats-mpl .stat .n { font-size: 1.55rem; }
.stats .split {
  margin-top: 11px; padding-top: 9px; border-top: 1px solid var(--line);
  display: flex; flex-direction: column; gap: 6px;
}
.stats .split .row {
  display: flex; justify-content: space-between; align-items: baseline; gap: 12px;
  font-size: .84rem; color: var(--muted);
}
.stats .split .row b { color: var(--ink); font-variant-numeric: tabular-nums; white-space: nowrap; }
.stats .split .row-all { padding-top: 6px; border-top: 1px dashed var(--line); }
.stats .split .row-all span, .stats .split .row-all b { font-weight: 700; color: var(--ink); }
@media (max-width: 540px) { .stats .stats-top { grid-template-columns: 1fr; } }
@media (min-width: 900px) { .stats .stats-top { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
@media print {
  /* While body.print-mpl is on (Print button in the MPL report modal),
     print the report only — everything else on the page is hidden. */
  body.print-mpl main > *:not(#mpl-report-modal) { display:none !important; }
  body.print-mpl #mpl-report-modal { display:block !important; position:static !important; padding:0; }
  body.print-mpl #mpl-report-modal .modal-backdrop { display:none !important; }
  body.print-mpl #mpl-report-modal .modal-content {
    max-width:none !important; width:100% !important; max-height:none !important;
    overflow:visible !important; box-shadow:none !important; border-radius:0 !important;
    background:#fff !important;
  }
  body.print-mpl .table-wrap { overflow:visible !important; }
  body.print-mpl #mpl-report-modal table { font-size:.74rem; min-width:0 !important; }
  body.print-mpl #mpl-report-modal th,
  body.print-mpl #mpl-report-modal td { padding:6px 4px; }
}
</style>
<?php include __DIR__ . '/includes/footer.php'; ?>