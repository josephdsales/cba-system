<?php
// =============================================
// What a result document contains — shared by student_download.php and
// teacher_download.php.
//
// Both files used to duplicate the query, the shuffle and the rendering
// loop. Now they ask review_load() for the data and review_blocks() for the
// content, and each exporter just walks the same block list. That is what
// keeps the PDF and the Word download from drifting apart — and it keeps the
// one rule that matters most in a single place:
//
//   THE STUDENT VERSION NEVER CARRIES THE ANSWER KEY.
//
// review_load() therefore selects a different column list for a student than
// for a teacher: correct_answer is not queried at all, so it cannot leak into
// the document by accident.
//
// Include AFTER includes/config.php, includes/auth.php and includes/qimages.php.
// =============================================

require_once __DIR__ . '/qimages.php';

// One attempt + its items, shuffled exactly as the student saw them.
// $user is the logged-in row; $role is 'student' or 'teacher'.
// Returns null when this user may not see the attempt (caller sends 404).
function review_load(string $role, int $attemptId, array $user): ?array {
    $db = db();
    $teacher = ($role === 'teacher');

    if ($teacher) {
        $st = $db->prepare("SELECT a.*, e.title, e.passing_percent, u.fullname AS student_name, sub.name AS subject_name
            FROM attempts a JOIN exams e ON e.id=a.exam_id JOIN users u ON u.id=a.student_id
            LEFT JOIN subjects sub ON sub.id=e.subject_id
            WHERE a.id=? AND e.teacher_id=? AND a.submitted_at IS NOT NULL");
        $st->execute([$attemptId, (int)$user['id']]);
        $attempt = $st->fetch();
        if (!$attempt) return null;

        // The teacher sees everything, answer key included.
        $st = $db->prepare("SELECT q.*, an.student_answer, an.is_correct, an.points_earned
            FROM questions q LEFT JOIN answers an ON an.question_id=q.id AND an.attempt_id=?
            WHERE q.exam_id=? ORDER BY q.sort_order, q.id");
    } else {
        $st = $db->prepare("SELECT a.*, e.title, e.passing_percent, sub.name AS subject_name FROM attempts a
            JOIN exams e ON e.id=a.exam_id LEFT JOIN subjects sub ON sub.id=e.subject_id
            WHERE a.id=? AND a.student_id=? AND a.submitted_at IS NOT NULL");
        $st->execute([$attemptId, (int)$user['id']]);
        $attempt = $st->fetch();
        if (!$attempt) return null;

        // NOTE the column list: no correct_answer, no steps_data. The student
        // document must not contain the key even though the renderer below
        // would happily print it if it were there.
        $st = $db->prepare("SELECT q.id, q.question_text, q.qtype, q.option_a, q.option_b,
                q.option_c, q.option_d, q.points,
                q.question_image, q.option_a_image, q.option_b_image, q.option_c_image, q.option_d_image,
                an.student_answer, an.is_correct, an.points_earned
            FROM questions q LEFT JOIN answers an ON an.question_id=q.id AND an.attempt_id=?
            WHERE q.exam_id=? ORDER BY q.sort_order, q.id");
    }
    $st->execute([$attemptId, (int)$attempt['exam_id']]);
    $items = $st->fetchAll();

    // Same seed, same shuffle: the document lists questions in the order the
    // student actually answered them.
    if (!empty($attempt['shuffle_seed'])) {
        mt_srand((int)$attempt['shuffle_seed']);
        shuffle($items);
    }

    if (!$teacher) $attempt['student_name'] = (string)($user['fullname'] ?? '');
    return ['attempt' => $attempt, 'items' => $items, 'role' => $role];
}

// The document as a list of blocks. This is the single place that decides
// what words appear; the PDF and .docx renderers only choose a typeface.
//
// Block shapes:
//   ['t'=>'line',   text, size(pt), bold, gap(pt of space after)]
//   ['t'=>'blank']
//   ['t'=>'image',  uri(data URI), maxW(pt), maxH(pt), x(pt left), gap(pt)]
//
// Leading spaces are part of the text on purpose: that is exactly what the
// PDF writer has always received, so its output does not change. The .docx
// renderer converts them into real paragraph indents, because a run of
// spaces looks wrong in Word.
// $maxW/$maxH/$x/$gap are points because that is what the PDF writer already
// used; the .docx renderer converts them to EMU itself.
function review_blocks(array $load): array {
    $attempt = $load['attempt'];
    $items   = $load['items'];
    $teacher = ($load['role'] === 'teacher');

    $b = [];
    $line = function (string $text, int $size = 11, bool $bold = false, int $gap = 0) use (&$b) {
        $b[] = ['t' => 'line', 'text' => $text, 'size' => $size, 'bold' => $bold, 'gap' => $gap];
    };
    $blank = function () use (&$b) { $b[] = ['t' => 'blank']; };
    $pic = function (?string $uri, float $maxW, float $maxH, int $x = 50, int $gap = 6) use (&$b) {
        $b[] = ['t' => 'image', 'uri' => $uri, 'maxW' => $maxW, 'maxH' => $maxH,
                'x' => $x, 'gap' => $gap];
    };

    $line((string)$attempt['title'], 16, true);
    $line($teacher ? 'Student review (with answer key)' : 'Examination Result');
    // Subject of the exam, when the admin's list has one tagged. Exams that
    // predate subjects print nothing here rather than a useless placeholder.
    $subject = trim((string)($attempt['subject_name'] ?? ''));
    if ($subject !== '') $line('Subject: ' . $subject);
    $blank();
    $line('Student: ' . (string)$attempt['student_name']);
    $line('Date taken: ' . date('m-d-Y H:i:s', strtotime((string)$attempt['submitted_at'])));
    $line('Score: ' . $attempt['score'] . '/' . $attempt['total'] . ' (' . $attempt['percentage'] . '%)');
    $line(((float)$attempt['percentage'] >= (float)$attempt['passing_percent']) ? 'PASSED' : 'FAILED', 13, true);
    $blank();

    $i = 1;
    foreach ($items as $q) {
        $ok   = !empty($q['is_correct']);
        $mine = $q['student_answer'] ?? '';

        $line($i . '. ' . $q['question_text'] . ' [' . ($ok ? 'Correct' : 'Wrong') . ']', 11, true, 0, 2);
        if (qimg_uri($q['question_image'] ?? null) !== null) $pic($q['question_image'], 420, 240);

        if ($q['qtype'] === 'mcq') {
            foreach (['A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd'] as $L => $k) {
                $opt   = $q['option_' . $k];
                $oimg  = $q['option_' . $k . '_image'] ?? null;
                $hasImg = qimg_uri($oimg) !== null;
                if (($opt === null || $opt === '') && !$hasImg) continue;

                $tags = '';
                if ($teacher && strtoupper((string)$q['correct_answer']) === $L) $tags .= ' [correct answer]';
                if (strtoupper(substr((string)$mine, 0, 1)) === $L) {
                    $tags .= $teacher ? " (student's answer)" : ' (your answer)';
                }

                if ($opt !== null && $opt !== '') $line('    ' . $L . '. ' . $opt . $tags);
                elseif ($tags !== '')             $line('    ' . $L . $tags);
                if ($hasImg) $pic($oimg, 260, 130, 74, 4);
            }
        } elseif ($teacher && $q['qtype'] === 'arrangingsteps') {
            // Teacher view: show the intended order, then what the student
            // submitted. (Reproduced verbatim from the original PDF so the
            // two formats cannot disagree.)
            $correct_order = json_decode($q['correct_answer'] ?? '[]', true);
            $line('    Steps (correct order):');
            if (is_array($correct_order) && !empty($correct_order)) {
                $steps = json_decode($q['steps_data'] ?? '[]', true);
                foreach ($correct_order as $step_num) {
                    $step_text = '';
                    if (is_array($steps)) {
                        foreach ($steps as $s) {
                            if (($s['step'] ?? null) == $step_num || ($s['text'] ?? '') === $step_num) {
                                $step_text = $s['text'] ?? '';
                                break;
                            }
                        }
                    }
                    $line('        Step ' . $step_num . ': ' . $step_text);
                }
            }
            $line('    Correct answer: ' . $mine);
        } elseif ($teacher) {
            $line('    Correct answer: ' . $q['correct_answer']);
            $line("    Student's answer: " . (($mine !== '' && $mine !== null) ? $mine : '(blank)'));
        } else {
            $line('    Your answer: ' . (($mine !== '' && $mine !== null) ? $mine : '(blank)'));
        }

        $line('    Points: ' . $q['points_earned'] . '/' . $q['points']);
        $blank();
        $i++;
    }
    return $b;
}

// The footer printed at the bottom of every page — identical in the PDF and
// the Word file, so the two formats cannot disagree about the school name.
// Spelled exactly as includes/footer.php spells it (the school name has a ñ).
function review_footer_text(): string {
    return 'DOÑA JUANA CHIOCO NATIONAL HIGH SCHOOL - Computer-based Assessment - JDS';
}

// A download filename that survives every browser: ASCII, no spaces.
function review_filename(string $prefix, string $title, string $who, string $ext): string {
    $slug = function (string $s): string {
        return trim((string)preg_replace('/[^A-Za-z0-9-_]+/', '_', $s), '_');
    };
    $name = $prefix . '-' . $slug($title);
    if ($who !== '') $name .= '-' . $slug($who);
    return $name . '.' . $ext;
}
