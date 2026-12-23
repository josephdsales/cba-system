<?php
// =============================================
// Per-teacher backup: export + import
//
// A backup is ONE JSON file holding a teacher's exams and every question in
// them: text, A-D choices, answer key, points, sort order, arranging-steps
// data AND the question/choice images (base64 data URIs).
//
// Deliberately NOT included: student attempts and scores. Those stay in the
// CSV/PDF reports on each exam's Results page — results are records that
// belong to students, not teaching material.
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

// File identity + format version. Bump BACKUP_VERSION when the shape changes;
// older files stay importable, newer ones are refused with a clear message.
const BACKUP_FORMAT  = 'cba-teacher-backup';
const BACKUP_VERSION = 1;

const BACKUP_MAX_BYTES       = 41943040; // 40 MB (below post_max_size = 48M)
const BACKUP_MAX_EXAMS       = 500;
const BACKUP_MAX_QUESTIONS   = 10000;
const BACKUP_MAX_IMAGE_BYTES = 16777216; // 16 MB data URI ceiling on import

// qtype values accepted by questions.qtype (see database/schema.sql).
const BACKUP_QTYPES = ['mcq', 'truefalse', 'identification', 'essay', 'arrangingsteps'];

// Columns carried in the file. Everything else (id, teacher_id, exam_id,
// created_at) is local to one database — ids from another server are
// meaningless here, so they are deliberately left out.
const BACKUP_EXAM_FIELDS = ['title', 'description', 'section_name', 'time_limit_minutes',
    'passing_percent', 'status', 'shuffle_questions', 'allow_retake'];
const BACKUP_QUESTION_FIELDS = ['question_text', 'qtype', 'option_a', 'option_b', 'option_c',
    'option_d', 'steps_data', 'question_image', 'option_a_image', 'option_b_image',
    'option_c_image', 'option_d_image', 'correct_answer', 'points', 'sort_order'];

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

function backup_exam_row(array $exam, array $questions): array {
    $out = [];
    foreach (BACKUP_EXAM_FIELDS as $f) $out[$f] = array_key_exists($f, $exam) ? $exam[$f] : null;
    $out['questions'] = array_map('backup_question_row', $questions);
    return $out;
}

// One extra query per exam for its questions rather than a single big JOIN:
// memory stays flat even for a teacher with hundreds of image-heavy exams.
function backup_exam_rows(int $teacherId, ?int $onlyExamId = null): Generator {
    $sql = 'SELECT e.*, s.name AS section_name FROM exams e LEFT JOIN sections s ON s.id=e.section_id WHERE e.teacher_id=?';
    $args = [$teacherId];
    if ($onlyExamId !== null) {
        $sql .= ' AND e.id=?';
        $args[] = $onlyExamId;
    }
    $sql .= ' ORDER BY e.id';
    $st = db()->prepare($sql);
    $st->execute($args);
    foreach ($st->fetchAll() as $exam) {
        $qs = db()->prepare('SELECT * FROM questions WHERE exam_id=? ORDER BY sort_order, id');
        $qs->execute([(int)$exam['id']]);
        yield backup_exam_row($exam, $qs->fetchAll());
    }
}

// Stream the file straight to the browser, one exam at a time, so a backup
// with hundreds of images never has to fit in memory at once.
// The caller exits after this returns.
function backup_stream(int $teacherId, string $who, ?int $onlyExamId = null, ?string $title = null): void {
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
    // but a broken download must never be the result if it somehow does.
    if ($head === false) $head = '{}';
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
    $out['points'] = is_numeric($q['points'] ?? null) ? max(0, (int)$q['points']) : 1;
    $out['sort_order'] = is_numeric($q['sort_order'] ?? null) ? (int)$q['sort_order'] : 0;
    return $out;
}

// Read + validate a backup file.
// Returns [error|null, normalised exams[], stats[]]; the error string is
// safe to show a teacher verbatim.
function backup_parse(string $json): array {
    $stats = ['exams' => 0, 'questions' => 0, 'dropped_images' => 0];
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

        $qs = $ex['questions'] ?? [];
        if (!is_array($qs)) $qs = [];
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

        $exams[] = [
            'title' => $title,
            'description' => backup_blank_to_null($ex['description'] ?? null, 60000, 65000),
            'section_name' => backup_blank_to_null($ex['section_name'] ?? null, 100),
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

// INSERT every exam from the file as a new draft owned by $teacherId.
// Never UPDATEs or DELETEs anything — that is the whole safety story.
function backup_import(array $exams, int $teacherId, array $sectionMap): array {
    $out = ['exams' => 0, 'questions' => 0, 'no_section' => 0, 'error' => null];
    if ($exams === []) {
        $out['error'] = 'The backup contains no exams.';
        return $out;
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $examSql = 'INSERT INTO exams (title, description, teacher_id, section_id, time_limit_minutes,'
            . ' passing_percent, status, shuffle_questions, allow_retake) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
        // Postgres can't use lastInsertId() for a plain INSERT (the sequence
        // name is unknown), so ask for the id back instead — the same
        // RETURNING pattern teacher_results.php already uses for this exact
        // statement. Without the clause fetchColumn() returns false and every
        // question would land on exam_id 0.
        $wantId = db_driver() === 'pgsql';
        if ($wantId) $examSql .= ' RETURNING id';
        $examIns = $pdo->prepare($examSql);
        $qIns = $pdo->prepare(
            'INSERT INTO questions (exam_id, question_text, qtype, option_a, option_b, option_c, option_d,'
            . ' steps_data, question_image, option_a_image, option_b_image, option_c_image, option_d_image,'
            . ' correct_answer, points, sort_order) VALUES (' . implode(', ', array_fill(0, 16, '?')) . ')'
        );

        foreach ($exams as $ex) {
            $sectionId = null;
            if ($ex['section_name'] !== null) {
                $key = mb_strtolower($ex['section_name']);
                if (isset($sectionMap[$key])) $sectionId = $sectionMap[$key];
                else $out['no_section']++; // section absent on this server
            }
            $examIns->execute([
                $ex['title'], $ex['description'], $teacherId, $sectionId,
                $ex['time_limit_minutes'], $ex['passing_percent'],
                'draft', // always: a restore must never publish to students
                $ex['shuffle_questions'], $ex['allow_retake'],
            ]);
            $examId = $wantId ? (int)$examIns->fetchColumn() : (int)$pdo->lastInsertId();
            $out['exams']++;

            foreach ($ex['questions'] as $q) {
                $qIns->execute([
                    $examId, $q['question_text'], $q['qtype'],
                    $q['option_a'], $q['option_b'], $q['option_c'], $q['option_d'],
                    $q['steps_data'],
                    $q['question_image'], $q['option_a_image'], $q['option_b_image'],
                    $q['option_c_image'], $q['option_d_image'],
                    $q['correct_answer'], $q['points'], $q['sort_order'],
                ]);
                $out['questions']++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $out = ['exams' => 0, 'questions' => 0, 'no_section' => 0,
            'error' => 'Import failed and nothing was saved: ' . $e->getMessage()];
    }
    return $out;
}
