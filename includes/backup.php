<?php
// =============================================
// Per-teacher backup: export + import
//
// A backup is ONE JSON file holding a teacher's exams and every question in
// them: text, A-D choices, answer key, points, sort order, arranging-steps
// data AND the question/choice images (base64 data URIs).
//
// Each exam carries its results too: who was assigned (exam_students), every
// attempt (score, times, anti-cheat + remedial flags) and every per-question
// answer. Students travel by USERNAME and answers point at questions by
// POSITION within the exam — ids are local to one database, so a file can be
// restored on another server or another account. Results for a student who
// does not exist on the target server are skipped and counted, never invented.
// The exam's subject travels by NAME beside the section name: a restore
// matches it against the admin's list and creates it there when the target
// server does not have it, so a restored exam keeps its label.
//
// Import is always additive. Every exam in the file is INSERTed as a NEW
// draft exam owned by the logged-in teacher; nothing existing is updated or
// deleted, so importing the same file twice simply makes two copies. A
// restore runs in a transaction — a failure halfway leaves the database
// exactly as it was.
//
// Include AFTER includes/config.php (uses db(), db_driver()) and
// includes/auth.php (uses visible_sections()). Pulls in qimages.php itself.
// =============================================

require_once __DIR__ . '/qimages.php';
require_once __DIR__ . '/schema.php';   // ensure_subjects() on import

// File identity + format version. Bump BACKUP_VERSION when the shape changes;
// older files stay importable, newer ones are refused with a clear message.
// subject_name rides along on top of v2 as an additive nullable key: old
// files simply lack it (imported as Unspecified) and old readers ignore it,
// so no version bump is needed.
const BACKUP_FORMAT  = 'cba-teacher-backup';
const BACKUP_VERSION = 2;   // v2 adds assignments, attempts and answers

const BACKUP_MAX_BYTES       = 41943040; // 40 MB (below post_max_size = 48M)
const BACKUP_MAX_EXAMS       = 500;
const BACKUP_MAX_QUESTIONS   = 10000;
const BACKUP_MAX_IMAGE_BYTES = 16777216; // 16 MB data URI ceiling on import

// qtype values accepted by questions.qtype (see database/schema.sql).
const BACKUP_QTYPES = ['mcq', 'truefalse', 'identification', 'essay', 'arrangingsteps'];

// Columns carried in the file. Everything else (id, teacher_id, exam_id,
// subject_id, created_at) is local to one database — ids from another server
// are meaningless here, so they are deliberately left out (the subject travels
// by name as subject_name instead, the owner as teacher_username).
// teacher_username is an ADDITIVE nullable key: files from before it existed
// simply lack it and old readers ignore it, so no version bump is needed.
const BACKUP_EXAM_FIELDS = ['title', 'description', 'section_name', 'subject_name', 'teacher_username',
    'time_limit_minutes', 'passing_percent', 'status', 'shuffle_questions', 'allow_retake'];
const BACKUP_QUESTION_FIELDS = ['question_text', 'qtype', 'option_a', 'option_b', 'option_c',
    'option_d', 'steps_data', 'question_image', 'option_a_image', 'option_b_image',
    'option_c_image', 'option_d_image', 'correct_answer', 'points', 'sort_order'];

// Results. Students are identified by username (not id) and answers by the
// question's position in the exam's questions array (not question id), so the
// file survives being restored somewhere else.
const BACKUP_ASSIGNMENT_FIELDS = ['username', 'fullname', 'section_name', 'assigned_at', 'allow_retake'];
const BACKUP_ATTEMPT_FIELDS = ['username', 'fullname', 'section_name', 'score', 'total', 'percentage',
    'started_at', 'submitted_at', 'needs_grading', 'shuffle_seed', 'tab_violations',
    'auto_submitted', 'is_remedial'];
const BACKUP_ANSWER_FIELDS = ['question_index', 'student_answer', 'is_correct', 'points_earned'];

// ---------------------------------------------
// Small helpers
// ---------------------------------------------

// Cast + cap a value for a DB column. Never trims (a round trip must not
// alter data); callers decide what "blank" means. $maxChars caps VARCHAR
// columns (both engines count characters), $maxBytes caps TEXT columns
// (MySQL TEXT is 65535 BYTES) without ever splitting a UTF-8 sequence.
function backup_cap(mixed $v, int $maxChars, int $maxBytes = 0): string {
    $s = (string)($v ?? '');
    if ($maxChars > 0 && mb_strlen($s) > $maxChars) $s = mb_substr($s, 0, $maxChars);
    if ($maxBytes > 0 && strlen($s) > $maxBytes) {
        $s = substr($s, 0, $maxBytes);
        while ($s !== '' && @preg_match('//u', $s) !== 1) $s = substr($s, 0, -1);
    }
    return $s;
}

// Value for a nullable column: the text, or null when there is nothing
// meaningful in it (keeps "no description" from becoming an empty string).
function backup_blank_to_null(mixed $v, int $maxChars, int $maxBytes = 0): ?string {
    $s = backup_cap($v, $maxChars, $maxBytes);
    return trim($s) === '' ? null : $s;
}

// 0/1 from whatever the JSON held (0/1, true/false, "0"/"1").
function backup_flag(mixed $v): int {
    return ($v === 1 || $v === '1' || $v === true) ? 1 : 0;
}

// Decimal for a DECIMAL(p,s) column ($max = the column's largest value).
// Both engines throw on an out-of-range numeric ("numeric field overflow" /
// "Out of range value"), which would abort the WHOLE restore — so a bad
// number is clamped into range here the way time_limit/passing_percent
// already are, instead of being trusted to fit.
function backup_dec(mixed $v, float $max): float {
    if (!is_numeric($v)) return 0.0;
    $f = (float)$v;
    if ($f < 0.0) return 0.0;
    return $f > $max ? $max : $f;
}

// Integer for a 32-bit INT column, clamped into its range. MySQL (strict
// mode) and Postgres both reject an out-of-range integer outright, so one
// absurd value in an otherwise good file must be narrowed, never sent.
function backup_int(mixed $v, int $min, int $max, ?int $default = 0): ?int {
    if (!is_numeric($v)) return $default;
    $f = (float)$v;
    if ($f < $min) return $min;
    if ($f > $max) return $max;
    return (int)$f;
}

// Timestamp for a round trip. PDO hands back 'YYYY-MM-DD HH:MM:SS' on MySQL
// and often '...SS.ffffff' on Postgres; MySQL's TIMESTAMP column has no
// fractional part, so microseconds are dropped rather than sent back. Anything
// unparseable or out of range becomes NULL — one bad value must not sink a
// whole restore (the caller substitutes a usable time).
function backup_time(mixed $v): ?string {
    $s = trim((string)($v ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    if ((int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) return null;
    // MySQL's TIMESTAMP only spans 1970–2038-01-19; a year outside the
    // 1970–2037 window is treated as missing (null) here instead of being
    // sent, where strict mode would reject it and sink the whole restore.
    // Postgres would accept it, but a fallback time beats a failed import.
    if ((int)$m[1] < 1970 || (int)$m[1] > 2037) return null;
    return sprintf('%04d-%02d-%02d %02d:%02d:%02d',
        $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
}

// Filename-safe slug: ASCII letters and digits only, so it survives any
// browser and any filesystem. Non-Latin titles collapse to the fallback.
function backup_slug(string $s): string {
    $s = preg_replace('/[^A-Za-z0-9]+/', '-', strtolower(trim($s)));
    $s = trim((string)$s, '-');
    return $s === '' ? 'backup' : $s;
}

function backup_filename(string $who, ?string $title, string $when): string {
    return $title === null
        ? 'cba-backup-' . backup_slug($who) . '-' . $when . '.json'
        : 'cba-exam-' . backup_slug($title) . '-' . $when . '.json';
}

// ---------------------------------------------
// Export
// ---------------------------------------------

// Whitelist the columns into the file's shape (this is what keeps ids and
// teacher_id out of the backup).
function backup_question_row(array $q): array {
    $out = [];
    foreach (BACKUP_QUESTION_FIELDS as $f) $out[$f] = array_key_exists($f, $q) ? $q[$f] : null;
    return $out;
}

function backup_exam_row(array $exam, array $questions, array $assignments, array $attempts, array $answers): array {
    $out = [];
    foreach (BACKUP_EXAM_FIELDS as $f) $out[$f] = array_key_exists($f, $exam) ? $exam[$f] : null;

    $out['questions'] = [];
    $byQuestionId = [];  // questions.id => position in the array above
    $pos = 0;
    foreach ($questions as $q) {
        $out['questions'][] = backup_question_row($q);
        if (isset($q['id'])) $byQuestionId[(int)$q['id']] = $pos;
        $pos++;
    }

    $out['assignments'] = array_map('backup_assignment_row', $assignments);

    $out['attempts'] = [];
    foreach ($attempts as $a) {
        $row = backup_attempt_row($a);
        $row['answers'] = [];
        foreach ($answers[(int)$a['id']] ?? [] as $an) {
            // An answer whose question is gone cannot be re-attached. (In
            // practice impossible: answers cascade-delete with the question.)
            if (!isset($byQuestionId[(int)($an['question_id'] ?? 0)])) continue;
            $row['answers'][] = [
                'question_index' => $byQuestionId[(int)$an['question_id']],
                'student_answer' => $an['student_answer'] ?? null,
                'is_correct' => backup_flag($an['is_correct'] ?? 0),
                'points_earned' => $an['points_earned'] ?? 0,
            ];
        }
        $out['attempts'][] = $row;
    }
    return $out;
}

function backup_assignment_row(array $a): array {
    $out = [];
    foreach (BACKUP_ASSIGNMENT_FIELDS as $f) $out[$f] = array_key_exists($f, $a) ? $a[$f] : null;
    return $out;
}

function backup_attempt_row(array $a): array {
    $out = [];
    foreach (BACKUP_ATTEMPT_FIELDS as $f) $out[$f] = array_key_exists($f, $a) ? $a[$f] : null;
    return $out;
}

// One extra query per exam for its questions rather than a single big JOIN:
// memory stays flat even for a teacher with hundreds of image-heavy exams.
// $teacherId = null streams EVERY teacher's exams (admin "backup all");
// teachers always pass their own id, so they can only export their own work.
function backup_exam_rows(?int $teacherId, ?int $onlyExamId = null): Generator {
    ensure_subjects();   // subjects table must exist before the JOIN below
    // The owner travels by username so an admin restore can put each exam
    // back where it came from (teacher_id itself stays out of the file).
    $sql = 'SELECT e.*, s.name AS section_name, sub.name AS subject_name, u.username AS teacher_username'
        . ' FROM exams e JOIN users u ON u.id=e.teacher_id'
        . ' LEFT JOIN sections s ON s.id=e.section_id'
        . ' LEFT JOIN subjects sub ON sub.id=e.subject_id';
    $where = [];
    $args = [];
    if ($teacherId !== null) { $where[] = 'e.teacher_id=?'; $args[] = $teacherId; }
    if ($onlyExamId !== null) { $where[] = 'e.id=?'; $args[] = $onlyExamId; }
    if ($where !== []) $sql .= ' WHERE ' . implode(' AND ', $where);
    // An all-teachers backup reads grouped by owner so the file stays in
    // order; a single teacher's backup keeps its original by-id order.
    $sql .= $teacherId === null ? ' ORDER BY e.teacher_id, e.id' : ' ORDER BY e.id';
    $st = db()->prepare($sql);
    $st->execute($args);
    foreach ($st->fetchAll() as $exam) {
        $eid = (int)$exam['id'];

        $qs = db()->prepare('SELECT * FROM questions WHERE exam_id=? ORDER BY sort_order, id');
        $qs->execute([$eid]);
        $questions = $qs->fetchAll();

        // Who is assigned (and who alone may retake)
        $as = db()->prepare('SELECT es.assigned_at, es.allow_retake, u.username, u.fullname, s.name AS section_name'
            . ' FROM exam_students es JOIN users u ON u.id=es.student_id'
            . ' LEFT JOIN sections s ON s.id=u.section_id WHERE es.exam_id=? ORDER BY u.username');
        $as->execute([$eid]);
        $assignments = $as->fetchAll();

        // Every attempt, in-progress ones included — they are real rows a
        // student may still be sitting.
        $at = db()->prepare('SELECT t.id, t.score, t.total, t.percentage, t.started_at, t.submitted_at,'
            . ' t.needs_grading, t.shuffle_seed, t.tab_violations, t.auto_submitted, t.is_remedial,'
            . ' u.username, u.fullname, s.name AS section_name'
            . ' FROM attempts t JOIN users u ON u.id=t.student_id'
            . ' LEFT JOIN sections s ON s.id=u.section_id WHERE t.exam_id=? ORDER BY t.id');
        $at->execute([$eid]);
        $attempts = $at->fetchAll();

        // Their answers, grouped by attempt (two queries instead of N)
        $an = db()->prepare('SELECT a.attempt_id, a.question_id, a.student_answer, a.is_correct, a.points_earned'
            . ' FROM answers a JOIN attempts t ON t.id=a.attempt_id WHERE t.exam_id=? ORDER BY a.id');
        $an->execute([$eid]);
        $byAttempt = [];
        foreach ($an->fetchAll() as $row) $byAttempt[(int)$row['attempt_id']][] = $row;

        yield backup_exam_row($exam, $questions, $assignments, $attempts, $byAttempt);
    }
}

// Stream the file straight to the browser, one exam at a time, so a backup
// with hundreds of images never has to fit in memory at once.
// $teacherId = null exports every teacher (admin only — callers decide who
// may pass null); $who is the name in the header/filename.
// The caller exits after this returns.
function backup_stream(?int $teacherId, string $who, ?int $onlyExamId = null, ?string $title = null): void {
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . backup_filename($who, $title, date('Y-m-d')) . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');

    // One JSON object assembled in pieces: {"format":...,"exams":[ ... ]}
    // json_encode closes the object for us, so drop its final brace and keep
    // writing inside it.
    $head = json_encode([
        'format'  => BACKUP_FORMAT,
        'version' => BACKUP_VERSION,
        'exported_at' => date('Y-m-d H:i:s'),
        'teacher' => $who,
    ], $flags);
    // Every field above is an int/ASCII constant/date, and INVALID_UTF8_
    // SUBSTITUTE covers a odd username, so this cannot realistically fail —
    // but a broken download must never be the result if it somehow does:
    // hand-build the same object from the ASCII constants so the stream is
    // still valid, importable JSON (a bare '{}' would emit {,"exams":...).
    if ($head === false) {
        $head = '{"format":"' . BACKUP_FORMAT . '","version":' . BACKUP_VERSION . '}';
    }
    echo substr($head, 0, -1) . ',"exams":[';
    $first = true;
    foreach (backup_exam_rows($teacherId, $onlyExamId) as $exam) {
        $chunk = json_encode($exam, $flags);
        if ($chunk === false) continue; // never emit broken JSON
        echo ($first ? '' : ',') . $chunk;
        $first = false;
        // Push each exam out as soon as it is built: a backup with hundreds
        // of images is written a piece at a time, never held in memory.
        if (ob_get_level() > 0) @ob_flush();
        flush();
    }
    echo ']}';
}

// ---------------------------------------------
// Import
// ---------------------------------------------

// Keep an image only when it is a well-formed data URI (same check the rest
// of the app uses before putting one in an <img src>), so a single corrupt
// value can never break a restore.
function backup_image(mixed $v): ?string {
    if (!is_string($v)) return null;
    $v = trim($v);
    if ($v === '' || strlen($v) > BACKUP_MAX_IMAGE_BYTES) return null;
    return qimg_uri($v);
}

function backup_has_image(array $q): bool {
    foreach (BACKUP_QUESTION_FIELDS as $f) {
        if (str_ends_with($f, '_image') && !empty($q[$f])) return true;
    }
    return false;
}

// One question from the file -> one row ready for INSERT. $stats is by
// reference so unreadable images can be counted and reported afterwards.
function backup_normalise_question(array $q, array &$stats): array {
    $out = [];
    foreach (['question_image', 'option_a_image', 'option_b_image', 'option_c_image', 'option_d_image'] as $img) {
        $orig = $q[$img] ?? null;
        $out[$img] = backup_image($orig);
        if ($out[$img] === null && is_string($orig) && trim($orig) !== '') $stats['dropped_images']++;
    }
    $out['question_text'] = backup_cap($q['question_text'] ?? null, 60000, 65000);
    $qt = (string)($q['qtype'] ?? 'mcq');
    $out['qtype'] = in_array($qt, BACKUP_QTYPES, true) ? $qt : 'mcq';
    foreach (['a', 'b', 'c', 'd'] as $k) {
        $out['option_' . $k] = backup_blank_to_null($q['option_' . $k] ?? null, 500);
    }
    $out['steps_data'] = backup_blank_to_null($q['steps_data'] ?? null, 60000, 65000);
    // NOT trimmed: the app stores the answer key exactly as entered and
    // grades against it verbatim, so a round trip must leave it untouched.
    $out['correct_answer'] = backup_cap($q['correct_answer'] ?? null, 60000, 65000);
    $out['points'] = backup_int($q['points'] ?? null, 0, 2147483647, 1);
    $out['sort_order'] = backup_int($q['sort_order'] ?? null, -2147483648, 2147483647, 0);
    return $out;
}

// Read + validate a backup file.
// Returns [error|null, normalised exams[], stats[]]; the error string is
// safe to show a teacher verbatim.
function backup_parse(string $json): array {
    $stats = ['exams' => 0, 'questions' => 0, 'dropped_images' => 0,
        'assignments' => 0, 'results' => 0, 'skipped_attempts' => 0,
        'skipped_assignments' => 0, 'skipped_answers' => 0];
    $fail = function (string $msg) use ($stats) {
        return [$msg, [], $stats];
    };

    if (trim($json) === '') return $fail('The backup file is empty.');
    if (strlen($json) > BACKUP_MAX_BYTES) return $fail('That backup file is too large (limit 40 MB).');
    $data = json_decode($json, true);
    if (!is_array($data)) return $fail('That file is not valid JSON.');
    if (($data['format'] ?? null) !== BACKUP_FORMAT) {
        return $fail('That is not a CBA backup file. Use the Backup button on this page to export one.');
    }
    $ver = (int)($data['version'] ?? 0);
    if ($ver < 1 || $ver > BACKUP_VERSION) {
        return $fail($ver > BACKUP_VERSION
            ? "That backup was made by a newer version of this system (format v$ver). Update the system first."
            : 'That backup file has an unreadable format version.');
    }
    $raw = $data['exams'] ?? null;
    if (!is_array($raw) || $raw === []) return $fail('The backup contains no exams.');
    if (count($raw) > BACKUP_MAX_EXAMS) return $fail('That backup has too many exams (limit ' . BACKUP_MAX_EXAMS . ').');

    $exams = [];
    foreach (array_values($raw) as $i => $ex) {
        $n = $i + 1;
        if (!is_array($ex)) return $fail("The backup file is malformed (exam #$n).");
        $title = backup_cap($ex['title'] ?? null, 200);
        if (trim($title) === '') return $fail("The backup file is malformed: exam #$n has no title.");

        // A container that IS present must be a JSON array. Absent is fine —
        // v1 files carry no results at all.
        foreach (['questions', 'assignments', 'attempts'] as $k) {
            if (isset($ex[$k]) && !is_array($ex[$k])) {
                return $fail("The backup file is malformed (exam #$n: \"$k\" is not a list).");
            }
        }

        $qs = $ex['questions'] ?? [];
        if ($stats['questions'] + count($qs) > BACKUP_MAX_QUESTIONS) {
            return $fail('That backup has too many questions (limit ' . BACKUP_MAX_QUESTIONS . ').');
        }

        $questions = [];
        foreach (array_values($qs) as $j => $q) {
            if (!is_array($q)) {
                return $fail("The backup file is malformed (question #" . ($j + 1) . " of \"$title\").");
            }
            $nq = backup_normalise_question($q, $stats);
            if (trim($nq['question_text']) === '' && !backup_has_image($nq)) {
                return $fail("The backup file is malformed: question #" . ($j + 1) . " of \"$title\" has neither text nor an image.");
            }
            $questions[] = $nq;
            $stats['questions']++;
        }

        // --- assigned students ---
        $assignments = [];
        foreach (array_values($ex['assignments'] ?? []) as $a) {
            if (!is_array($a)) {
                return $fail("The backup file is malformed (an assignment of \"$title\").");
            }
            $uname = backup_cap($a['username'] ?? null, 60);
            if (trim($uname) === '') { $stats['skipped_assignments']++; continue; }
            $assignments[] = [
                'username' => $uname,
                'fullname' => backup_cap($a['fullname'] ?? null, 150),
                'section_name' => backup_blank_to_null($a['section_name'] ?? null, 100),
                // assigned_at is NOT NULL in the schema: a missing or corrupt
                // value would abort the whole restore, so it falls back to now.
                'assigned_at' => backup_time($a['assigned_at'] ?? null) ?? date('Y-m-d H:i:s'),
                'allow_retake' => backup_flag($a['allow_retake'] ?? 0),
            ];
            $stats['assignments']++;
        }

        // --- attempts and the answers inside them ---
        $attempts = [];
        foreach (array_values($ex['attempts'] ?? []) as $k => $att) {
            if (!is_array($att)) {
                return $fail("The backup file is malformed (attempt #" . ($k + 1) . " of \"$title\").");
            }
            if (isset($att['answers']) && !is_array($att['answers'])) {
                return $fail("The backup file is malformed (attempt #" . ($k + 1) . " of \"$title\": \"answers\" is not a list).");
            }
            $uname = backup_cap($att['username'] ?? null, 60);
            // Without a username the result can never be re-attached to a
            // student, so it is dropped and counted rather than guessed at.
            if (trim($uname) === '') { $stats['skipped_attempts']++; continue; }

            $answers = [];
            foreach (array_values($att['answers'] ?? []) as $ans) {
                if (!is_array($ans)) { $stats['skipped_answers']++; continue; }
                $idx = $ans['question_index'] ?? null;
                if (!is_numeric($idx) || (int)$idx < 0 || (int)$idx >= count($questions)) {
                    $stats['skipped_answers']++;
                    continue;
                }
                $sa = $ans['student_answer'] ?? null;
                $answers[] = [
                    'question_index' => (int)$idx,
                    'student_answer' => $sa === null ? null : backup_cap($sa, 60000, 65000),
                    'is_correct' => backup_flag($ans['is_correct'] ?? 0),
                    'points_earned' => backup_dec($ans['points_earned'] ?? null, 99999999.99),
                ];
            }

            $attempts[] = [
                'username' => $uname,
                'fullname' => backup_cap($att['fullname'] ?? null, 150),
                'section_name' => backup_blank_to_null($att['section_name'] ?? null, 100),
                // Clamped to each column's range: DECIMAL(5,2) percentage,
                // DECIMAL(8,2) score/total — an out-of-range number would be
                // rejected by the server and sink the whole restore.
                'score' => backup_dec($att['score'] ?? null, 99999999.99),
                'total' => backup_dec($att['total'] ?? null, 99999999.99),
                'percentage' => backup_dec($att['percentage'] ?? null, 100.0),
                // started_at is NOT NULL: prefer it, then the submit time,
                // then now — a bad timestamp must not sink the whole file.
                'started_at' => backup_time($att['started_at'] ?? null)
                    ?? backup_time($att['submitted_at'] ?? null) ?? date('Y-m-d H:i:s'),
                'submitted_at' => backup_time($att['submitted_at'] ?? null),
                'needs_grading' => backup_flag($att['needs_grading'] ?? 0),
                'shuffle_seed' => backup_int($att['shuffle_seed'] ?? null, -2147483648, 2147483647, null),
                'tab_violations' => backup_int($att['tab_violations'] ?? null, 0, 2147483647, 0),
                'auto_submitted' => backup_flag($att['auto_submitted'] ?? 0),
                'is_remedial' => backup_flag($att['is_remedial'] ?? 0),
                'answers' => $answers,
            ];
            $stats['results']++;
        }

        $exams[] = [
            'title' => $title,
            'description' => backup_blank_to_null($ex['description'] ?? null, 60000, 65000),
            'section_name' => backup_blank_to_null($ex['section_name'] ?? null, 100),
            'subject_name' => backup_blank_to_null($ex['subject_name'] ?? null, 100),
            // Owner recorded by the exporting server. Only an ADMIN restore
            // reattaches by it (see backup_import) — a teacher import always
            // owns what it imports, so this is inert there. Absent in old
            // files, which then restore under the importing account.
            'teacher_username' => backup_blank_to_null($ex['teacher_username'] ?? null, 60),
            'time_limit_minutes' => is_numeric($ex['time_limit_minutes'] ?? null)
                ? max(1, min(10080, (int)$ex['time_limit_minutes'])) : 60,
            // Always a float: min()/max() would hand back an int when the
            // clamp is what produced the value.
            'passing_percent' => is_numeric($ex['passing_percent'] ?? null)
                ? (float)min(100, max(0, (float)$ex['passing_percent'])) : 50.0,
            // Carried in the file for reference only — the import always
            // writes 'draft' so a restore can never publish to students.
            'status' => in_array($ex['status'] ?? '', ['draft', 'published', 'closed'], true) ? $ex['status'] : 'draft',
            'shuffle_questions' => backup_flag($ex['shuffle_questions'] ?? 0),
            'allow_retake' => backup_flag($ex['allow_retake'] ?? 0),
            'questions' => $questions,
            'assignments' => $assignments,
            'attempts' => $attempts,
        ];
        $stats['exams']++;
    }
    return [null, $exams, $stats];
}

// name => id for every section this teacher may use (shared + assigned).
// Keys are lower-cased so a name still matches across MySQL/Postgres
// collations.
function backup_section_map(int $teacherId): array {
    $map = [];
    foreach (visible_sections($teacherId) as $s) {
        $map[mb_strtolower((string)$s['name'])] = (int)$s['id'];
    }
    return $map;
}

// name => id for EVERY section — the admin's restore has no visibility
// filter (a teacher's goes through visible_sections() above).
function backup_section_map_all(): array {
    $map = [];
    foreach (db()->query('SELECT id, name FROM sections')->fetchAll() as $s) {
        $map[mb_strtolower((string)$s['name'])] = (int)$s['id'];
    }
    return $map;
}

// username => id for every TEACHER account: an admin restore uses this to
// put each exam back under the teacher named in the file. Non-teachers are
// deliberately absent — an exam can only be owned by a teacher, so a file
// naming a student (or nobody) simply falls back to the importing account.
function backup_teacher_map(): array {
    $map = [];
    $st = db()->query("SELECT id, username FROM users WHERE role='teacher'");
    foreach ($st->fetchAll() as $r) {
        $map[mb_strtolower((string)$r['username'])] = (int)$r['id'];
    }
    return $map;
}

// name => id for every subject the admin has created. Keys are lower-cased so
// a name still matches across MySQL/Postgres collations. Missing subjects are
// created by the import itself (see backup_subject_map usage below), so this
// map is rebuilt per import.
function backup_subject_map(): array {
    $map = [];
    $st = db()->prepare('SELECT id, name FROM subjects');
    $st->execute([]);
    foreach ($st->fetchAll() as $r) {
        $map[mb_strtolower((string)$r['name'])] = (int)$r['id'];
    }
    return $map;
}

// INSERT every exam from the file as a new draft owned by $teacherId, along
// with its assignments and results. Never UPDATEs or DELETEs anything — that
// is the whole safety story. Results are re-attached by looking the student
// up by username and the question up by its position in the imported exam;
// a student who does not exist here is skipped and counted, never invented.
//
// $teacherMap (username => id of teacher accounts) is the ADMIN restore's
// reattachment rule: when given, an exam whose file names a teacher that
// exists here is restored under THAT teacher, and counted as 'reassigned'.
// Teachers pass null — they always own what they import, so a file can never
// plant exams in somebody else's list.
function backup_import(array $exams, int $teacherId, array $sectionMap, ?array $teacherMap = null): array {
    $out = ['exams' => 0, 'questions' => 0, 'assignments' => 0, 'results' => 0,
        'no_section' => 0, 'subjects_created' => 0, 'reassigned' => 0, 'missing_students' => 0,
        'skipped_assignments' => 0, 'skipped_attempts' => 0, 'skipped_answers' => 0,
        'error' => null];
    if ($exams === []) {
        $out['error'] = 'The backup contains no exams.';
        return $out;
    }

    $pdo = db();
    // Subjects travel by name: make sure the table exists before we try to
    // match/create any. Runs before beginTransaction() because CREATE TABLE
    // on MySQL implicitly commits.
    ensure_subjects();
    try {
        $pdo->beginTransaction();

        // username => id for every student account on this server. One query
        // for the whole restore instead of one per attempt.
        $students = [];
        $stu = $pdo->prepare("SELECT id, username FROM users WHERE role='student'");
        $stu->execute();
        foreach ($stu->fetchAll() as $r) {
            $students[mb_strtolower((string)$r['username'])] = (int)$r['id'];
        }
        $missing = [];
        // subject name => id for matching/creating during this import.
        $subjects = backup_subject_map();

        $examSql = 'INSERT INTO exams (title, description, teacher_id, section_id, subject_id, time_limit_minutes,'
            . ' passing_percent, status, shuffle_questions, allow_retake) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        // Postgres can't use lastInsertId() for a plain INSERT (the sequence
        // name is unknown), so ask for the id back instead — the same
        // RETURNING pattern teacher_results.php already uses for this exact
        // statement. Without the clause fetchColumn() returns false and every
        // question would land on exam_id 0.
        $wantId = db_driver() === 'pgsql';
        if ($wantId) $examSql .= ' RETURNING id';
        $examIns = $pdo->prepare($examSql);

        // A subject missing here is created (name only, credited to the
        // restored exam's owner) so it keeps its label instead of Unspecified.
        $subSql = 'INSERT INTO subjects (name, description, created_by) VALUES (?, ?, ?)';
        if ($wantId) $subSql .= ' RETURNING id';
        $subIns = $pdo->prepare($subSql);

        $qSql = 'INSERT INTO questions (exam_id, question_text, qtype, option_a, option_b, option_c, option_d,'
            . ' steps_data, question_image, option_a_image, option_b_image, option_c_image, option_d_image,'
            . ' correct_answer, points, sort_order) VALUES (' . implode(', ', array_fill(0, 16, '?')) . ')';
        $attSql = 'INSERT INTO attempts (exam_id, student_id, score, total, percentage, started_at, submitted_at,'
            . ' needs_grading, shuffle_seed, tab_violations, auto_submitted, is_remedial) VALUES ('
            . implode(', ', array_fill(0, 12, '?')) . ')';
        // The ids of questions and attempts are needed straight away (answers
        // point at both), so both statements are written to hand them back.
        if ($wantId) { $qSql .= ' RETURNING id'; $attSql .= ' RETURNING id'; }
        $qIns = $pdo->prepare($qSql);
        $attIns = $pdo->prepare($attSql);
        $asgIns = $pdo->prepare('INSERT INTO exam_students (exam_id, student_id, assigned_at, allow_retake)'
            . ' VALUES (?, ?, ?, ?)');
        $ansIns = $pdo->prepare('INSERT INTO answers (attempt_id, question_id, student_answer, is_correct, points_earned)'
            . ' VALUES (?, ?, ?, ?, ?)');

        foreach ($exams as $ex) {
            // Owner of the restored exam: by default the account doing the
            // import. An admin restore reattaches to the teacher named in
            // the file when that account exists here; unknown name (or a
            // teacher import, which passes no map) keeps the default.
            $owner = $teacherId;
            if ($teacherMap !== null && $ex['teacher_username'] !== null) {
                $tkey = mb_strtolower($ex['teacher_username']);
                if (isset($teacherMap[$tkey])) {
                    $owner = $teacherMap[$tkey];
                    $out['reassigned']++;
                }
            }
            $sectionId = null;
            if ($ex['section_name'] !== null) {
                $key = mb_strtolower($ex['section_name']);
                if (isset($sectionMap[$key])) $sectionId = $sectionMap[$key];
                else $out['no_section']++; // section absent on this server
            }
            // Subject travels by name: match the admin's list, create it when
            // missing, and remember the id so the same subject isn't created
            // twice within one import.
            $subjectId = null;
            if ($ex['subject_name'] !== null) {
                $sname = trim($ex['subject_name']);
                if ($sname !== '') {
                    $skey = mb_strtolower($sname);
                    if (isset($subjects[$skey])) {
                        $subjectId = $subjects[$skey];
                    } else {
                        $subIns->execute([$sname, null, $owner]);
                        $subjectId = $wantId ? (int)$subIns->fetchColumn() : (int)$pdo->lastInsertId();
                        $subjects[$skey] = $subjectId;
                        $out['subjects_created']++;
                    }
                }
            }
            $examIns->execute([
                $ex['title'], $ex['description'], $owner, $sectionId, $subjectId,
                $ex['time_limit_minutes'], $ex['passing_percent'],
                'draft', // always: a restore must never publish to students
                $ex['shuffle_questions'], $ex['allow_retake'],
            ]);
            $examId = $wantId ? (int)$examIns->fetchColumn() : (int)$pdo->lastInsertId();
            $out['exams']++;

            // Questions first, in file order: answers are attached by the
            // position each question occupies in that same order.
            $questionIds = [];
            foreach ($ex['questions'] as $q) {
                $qIns->execute([
                    $examId, $q['question_text'], $q['qtype'],
                    $q['option_a'], $q['option_b'], $q['option_c'], $q['option_d'],
                    $q['steps_data'],
                    $q['question_image'], $q['option_a_image'], $q['option_b_image'],
                    $q['option_c_image'], $q['option_d_image'],
                    $q['correct_answer'], $q['points'], $q['sort_order'],
                ]);
                $questionIds[] = $wantId ? (int)$qIns->fetchColumn() : (int)$pdo->lastInsertId();
                $out['questions']++;
            }

            // Assigned students. exam_students has a (exam_id, student_id)
            // primary key, so a repeated row is dropped rather than left to
            // abort the transaction.
            $seenAsg = [];
            foreach ($ex['assignments'] as $a) {
                $key = mb_strtolower($a['username']);
                if (!isset($students[$key])) {
                    $missing[$key] = true;
                    $out['skipped_assignments']++;
                    continue;
                }
                $sid = $students[$key];
                if (isset($seenAsg[$sid])) continue;
                $seenAsg[$sid] = true;
                $asgIns->execute([$examId, $sid, $a['assigned_at'], $a['allow_retake']]);
                $out['assignments']++;
            }

            // Attempts, each followed by its answers.
            foreach ($ex['attempts'] as $att) {
                $key = mb_strtolower($att['username']);
                if (!isset($students[$key])) {
                    $missing[$key] = true;
                    $out['skipped_attempts']++;
                    continue;
                }
                $attIns->execute([
                    $examId, $students[$key],
                    $att['score'], $att['total'], $att['percentage'],
                    $att['started_at'], $att['submitted_at'],
                    $att['needs_grading'], $att['shuffle_seed'],
                    $att['tab_violations'], $att['auto_submitted'], $att['is_remedial'],
                ]);
                $attemptId = $wantId ? (int)$attIns->fetchColumn() : (int)$pdo->lastInsertId();
                $out['results']++;

                foreach ($att['answers'] as $an) {
                    $qid = $questionIds[$an['question_index']] ?? null;
                    if ($qid === null) { $out['skipped_answers']++; continue; }
                    $ansIns->execute([$attemptId, $qid, $an['student_answer'], $an['is_correct'], $an['points_earned']]);
                }
            }
        }

        $out['missing_students'] = count($missing);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // The raw exception can carry SQL/schema detail — keep it in the
        // server log for the operator, show the teacher a safe summary.
        error_log('[backup import] ' . $e->getMessage());
        $out = ['exams' => 0, 'questions' => 0, 'assignments' => 0, 'results' => 0,
            'no_section' => 0, 'subjects_created' => 0, 'reassigned' => 0, 'missing_students' => 0,
            'skipped_assignments' => 0, 'skipped_attempts' => 0, 'skipped_answers' => 0,
            'error' => 'Import failed and nothing was saved. Details were written to the server log.'];
    }
    return $out;
}
