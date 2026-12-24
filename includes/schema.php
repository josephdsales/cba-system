<?php
// Shared schema creation + idempotent upgrades.
// Used by install.php (fresh setup) and db_migrate.php (building the new Neon DB).
// Safe to run repeatedly: every statement is IF NOT EXISTS or exception-tolerant.

function ensure_schema(PDO $db): void {
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $schema = $driver === 'pgsql' ? 'schema_pgsql.sql' : 'schema.sql';
    $sql = file_get_contents(__DIR__ . '/../database/' . $schema);
    // Strip full-line -- comments BEFORE splitting, so the first
    // statement is not mistaken for a comment block and skipped.
    $sql = preg_replace('/^--[^\n]*$/m', '', $sql);
    // Run schema statement-by-statement (PDO::exec can't do multi-statements reliably)
    $stmts = array_filter(array_map('trim', explode(';', $sql)));
    foreach ($stmts as $s) {
        if ($s === '') continue;
        $db->exec($s);
    }
    // v2 upgrade (idempotent): section -> teacher assignment.
    // Teacher-created sections become visible only to their creator.
    try { $db->exec('ALTER TABLE sections ADD COLUMN assigned_teacher_id INT'); } catch (Throwable $e) { /* column exists */ }
    try { $db->exec('UPDATE sections SET assigned_teacher_id=created_by WHERE assigned_teacher_id IS NULL AND created_by IN (SELECT id FROM users WHERE role=\'teacher\')'); } catch (Throwable $e) { /* nothing to backfill */ }
    // v3 upgrade (idempotent): split name columns for last-name sorting.
    try { $db->exec('ALTER TABLE users ADD COLUMN lastname VARCHAR(100)'); } catch (Throwable $e) { /* exists */ }
    try { $db->exec('ALTER TABLE users ADD COLUMN firstname VARCHAR(100)'); } catch (Throwable $e) { /* exists */ }
    try { $db->exec('ALTER TABLE users ADD COLUMN mi VARCHAR(10)'); } catch (Throwable $e) { /* exists */ }
    // v4 upgrade (idempotent): essay questions + manual grading.
    try { $db->exec('ALTER TABLE attempts ADD COLUMN needs_grading SMALLINT DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
    // v5 upgrade (idempotent): exam_students table for per-student assignment (remedial, make-up, accommodations).
    if ($driver === 'pgsql') {
        try { $db->exec('CREATE TABLE IF NOT EXISTS exam_students (exam_id INT NOT NULL REFERENCES exams(id) ON DELETE CASCADE, student_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE, assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (exam_id, student_id))'); } catch (Throwable $e) { /* exists */ }
    } else {
        try { $db->exec('CREATE TABLE IF NOT EXISTS exam_students (exam_id INT NOT NULL, student_id INT NOT NULL, assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (exam_id, student_id), CONSTRAINT fk_exam_students_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE, CONSTRAINT fk_exam_students_student FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB'); } catch (Throwable $e) { /* exists */ }
    }
    // v5b upgrade: shuffle_questions and allow_retake columns on exams.
    try { $db->exec('ALTER TABLE exams ADD COLUMN shuffle_questions SMALLINT NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
    try { $db->exec('ALTER TABLE exams ADD COLUMN allow_retake SMALLINT NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
    // v5c upgrade: shuffle_seed column on attempts for per-student question ordering.
    try { $db->exec('ALTER TABLE attempts ADD COLUMN shuffle_seed INT'); } catch (Throwable $e) { /* exists */ }
    // v5d upgrade: remove unique constraint on attempts (exam_id, student_id) to allow multiple attempts (retakes).
    if ($driver === 'pgsql') {
        try { $db->exec('ALTER TABLE attempts DROP CONSTRAINT IF EXISTS attempts_exam_id_student_id_key'); } catch (Throwable $e) { /* doesn't exist */ }
        try { $db->exec('ALTER TABLE attempts DROP CONSTRAINT IF EXISTS idx_attempts_exam_student'); } catch (Throwable $e) { /* doesn't exist or already a plain index */ }
    } else {
        try { $db->exec('ALTER TABLE attempts DROP INDEX uq_attempt'); } catch (Throwable $e) { /* doesn't exist */ }
    }
    // v5h upgrade: per-student retake flag so "Allow retake" in the remedial
    // modal applies ONLY to the selected list, not the whole exam.
    // exams.allow_retake stays as legacy "allow all" fallback; new remedial
    // assignments write exam_students.allow_retake instead.
    try { $db->exec('ALTER TABLE exam_students ADD COLUMN allow_retake SMALLINT NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
    try {
        // Backfill: exams that currently allow retake globally -> grant it to
        // their assigned (remedial) students, so nobody loses access.
        $db->exec('UPDATE exam_students SET allow_retake=1 WHERE exam_id IN (SELECT id FROM exams WHERE allow_retake<>0)');
    } catch (Throwable $e) { /* backfill best-effort */ }
    try {
        // Convert global flag to per-student where an assignment list exists,
        // so non-assigned students stop seeing Retake. Exams with allow_retake
        // but zero assignments keep the global flag (intentional allow-all).
        $db->exec('UPDATE exams SET allow_retake=0 WHERE allow_retake<>0 AND EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=exams.id)');
    } catch (Throwable $e) { /* best-effort */ }
    // v5e upgrade: section_teachers junction table for many-to-many section-teacher relationship.
    if ($driver === 'pgsql') {
        try { $db->exec('CREATE TABLE IF NOT EXISTS section_teachers (section_id INT NOT NULL REFERENCES sections(id) ON DELETE CASCADE, teacher_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE, assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (section_id, teacher_id))'); } catch (Throwable $e) { /* exists */ }
    } else {
        try { $db->exec('CREATE TABLE IF NOT EXISTS section_teachers (section_id INT NOT NULL, teacher_id INT NOT NULL, assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (section_id, teacher_id), CONSTRAINT fk_section_teachers_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE, CONSTRAINT fk_section_teachers_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB'); } catch (Throwable $e) { /* exists */ }
    }
    // v5f upgrade: migrate existing assigned_teacher_id to section_teachers junction table.
    try {
        $st = $db->prepare('SELECT id, assigned_teacher_id FROM sections WHERE assigned_teacher_id IS NOT NULL');
        $st->execute();
        $ins_sql = ($driver === 'pgsql')
            ? 'INSERT INTO section_teachers (section_id, teacher_id) VALUES (?, ?) ON CONFLICT DO NOTHING'
            : 'INSERT IGNORE INTO section_teachers (section_id, teacher_id) VALUES (?, ?)';
        $ins = $db->prepare($ins_sql);
        while ($row = $st->fetch()) {
            $ins->execute([$row['id'], $row['assigned_teacher_id']]);
        }
    } catch (Throwable $e) { /* migration failed or no data */ }
    // v5g upgrade: add composite index on attempts(exam_id, student_id)
    try { $db->exec('CREATE INDEX idx_attempts_exam_student ON attempts(exam_id, student_id)'); } catch (Throwable $e) { /* exists */ }
    try { $db->exec('ALTER TABLE questions ADD COLUMN steps_data TEXT'); } catch (Throwable $e) { /* exists */ }
    // v10 upgrade (idempotent): images for the question stem and each choice.
    // Stored as base64 data URIs (Render's filesystem is ephemeral — see
    // includes/qimages.php). MEDIUMTEXT on MySQL (TEXT caps at 64 KB),
    // TEXT on Postgres (unbounded).
    $imgColType = $driver === 'pgsql' ? 'TEXT' : 'MEDIUMTEXT';
    foreach (['question_image', 'option_a_image', 'option_b_image', 'option_c_image', 'option_d_image'] as $col) {
        try { $db->exec("ALTER TABLE questions ADD COLUMN $col $imgColType"); } catch (Throwable $e) { /* exists */ }
    }
    if ($driver === 'pgsql') {
        try { $db->exec('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_qtype_check'); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE questions ADD CONSTRAINT questions_qtype_check CHECK (qtype IN ('mcq','truefalse','identification','essay','arrangingsteps'))"); } catch (Throwable $e) {}
    } else {
        try { $db->exec("ALTER TABLE questions MODIFY qtype ENUM('mcq','truefalse','identification','essay','arrangingsteps') NOT NULL DEFAULT 'mcq'"); } catch (Throwable $e) {}
    }
    try {
        if ($driver === 'pgsql') {
            $db->exec("UPDATE users SET lastname=TRIM(SPLIT_PART(fullname, ',', 1)), firstname=TRIM(SPLIT_PART(fullname, ',', 2)) WHERE fullname LIKE '%,%' AND (lastname IS NULL OR lastname='')");
        } else {
            $db->exec("UPDATE users SET lastname=TRIM(SUBSTRING_INDEX(fullname, ',', 1)), firstname=TRIM(SUBSTRING(fullname, LOCATE(',', fullname)+1)) WHERE fullname LIKE '%,%' AND (lastname IS NULL OR lastname='')");
        }
    } catch (Throwable $e) { /* nothing to backfill */ }
    // v6 upgrade: database-backed sessions (survives Render spin-down)
    if ($driver === 'pgsql') {
        try { $db->exec('CREATE TABLE IF NOT EXISTS sessions (id VARCHAR(128) PRIMARY KEY, user_id INT NULL, data TEXT NOT NULL, last_activity INT NOT NULL)'); } catch (Throwable $e) { /* exists */ }
        try { $db->exec('CREATE INDEX IF NOT EXISTS idx_sessions_last_activity ON sessions (last_activity)'); } catch (Throwable $e) { /* exists */ }
    } else {
        try { $db->exec('CREATE TABLE IF NOT EXISTS sessions (id VARCHAR(128) NOT NULL PRIMARY KEY, user_id INT NULL, data TEXT NOT NULL, last_activity INT NOT NULL, INDEX idx_sessions_last_activity (last_activity)) ENGINE=InnoDB'); } catch (Throwable $e) { /* exists */ }
    }
    // v9 upgrade (idempotent): per-attempt remedial marker.
    // is_remedial=1 means this stored score was produced under remedial rules
    // (the student was on the teacher's exam_students list when it was
    // submitted, so it was subject to the capped-at-passing rule).
    try { $db->exec('ALTER TABLE attempts ADD COLUMN is_remedial SMALLINT NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
    try {
        // Backfill: flag historical attempts that were submitted while the
        // student was already assigned (assigned_at <= submitted_at), so an
        // original pre-assignment attempt stays unflagged.
        $db->exec('UPDATE attempts a SET is_remedial=1 WHERE a.submitted_at IS NOT NULL
            AND EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=a.exam_id AND es.student_id=a.student_id AND es.assigned_at <= a.submitted_at)');
    } catch (Throwable $e) { /* best-effort */ }
    try {
        // One remedial sitting only: revoke the retake grant of anyone who
        // already used theirs, so the Retake button disappears.
        $db->exec('UPDATE exam_students es SET allow_retake=0 WHERE es.allow_retake<>0 AND EXISTS (
            SELECT 1 FROM attempts a WHERE a.exam_id=es.exam_id AND a.student_id=es.student_id
            AND a.submitted_at IS NOT NULL AND a.is_remedial=1)');
    } catch (Throwable $e) { /* best-effort */ }
    // v12 upgrade: subjects + exams.subject_id (the schema files carry it for
    // a fresh install; this catches a migrate onto an older database).
    ensure_subjects($db);
}

// Lightweight runtime migration for live deployments (install.php won't be
// re-run). Ensures exam_students.allow_retake exists and converts any stale
// global exams.allow_retake into per-student grants. Safe to call on every
// request: static guard + exception-tolerant.
function ensure_per_student_retake(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = db();
        try { $db->exec('ALTER TABLE exam_students ADD COLUMN allow_retake SMALLINT NOT NULL DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
        try {
            $db->exec('UPDATE exam_students SET allow_retake=1 WHERE exam_id IN (SELECT id FROM exams WHERE allow_retake<>0)');
        } catch (Throwable $e) { /* best-effort */ }
        try {
            $db->exec('UPDATE exams SET allow_retake=0 WHERE allow_retake<>0 AND EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=exams.id)');
        } catch (Throwable $e) { /* best-effort */ }
    } catch (Throwable $e) { /* DB unavailable — page will handle */ }
}

// Lightweight runtime migration for arranging-steps questions (v7).
// The questions.steps_data column and the 'arrangingsteps' qtype were added
// after earlier deployments (install.php / db_migrate.php are not re-run).
// Safe to call on every request: static guard + exception-tolerant.
function ensure_arrangingsteps(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = db();
        try { $db->exec('ALTER TABLE questions ADD COLUMN steps_data TEXT'); } catch (Throwable $e) { /* exists */ }
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            try { $db->exec('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_qtype_check'); } catch (Throwable $e) { /* no constraint */ }
            try { $db->exec("ALTER TABLE questions ADD CONSTRAINT questions_qtype_check CHECK (qtype IN ('mcq','truefalse','identification','essay','arrangingsteps'))"); } catch (Throwable $e) { /* already correct */ }
        } else {
            try { $db->exec("ALTER TABLE questions MODIFY qtype ENUM('mcq','truefalse','identification','essay','arrangingsteps') NOT NULL DEFAULT 'mcq'"); } catch (Throwable $e) { /* already correct */ }
        }
    } catch (Throwable $e) { /* DB unavailable - the calling page will surface it */ }
}

// Lightweight runtime migration for question/choice images (v10).
// install.php / db_migrate.php are not re-run on live deployments, so the
// image columns are added on first use by any page that reads or writes them.
// Safe to call on every request: static guard + exception-tolerant.
function ensure_question_images(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = db();
        $type = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 'TEXT' : 'MEDIUMTEXT';
        foreach (['question_image', 'option_a_image', 'option_b_image', 'option_c_image', 'option_d_image'] as $col) {
            try { $db->exec("ALTER TABLE questions ADD COLUMN $col $type"); } catch (Throwable $e) { /* exists */ }
        }
    } catch (Throwable $e) { /* DB unavailable - the calling page will surface it */ }
}

// v11 upgrade (idempotent): staging table for the pictures found inside an
// imported .docx. One row per picture, keyed by preview batch + teacher, so the
// hidden preview payload only has to carry short tokens (img1, img2, ...) and
// never the image bytes themselves. Rows are cleared when the batch is imported
// or when the same teacher parses another file.
function ensure_exam_import_images(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = db();
        $type = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 'TEXT' : 'MEDIUMTEXT';
        $db->exec("CREATE TABLE IF NOT EXISTS exam_import_images (
            batch_id VARCHAR(64) NOT NULL,
            user_id INT NOT NULL,
            token VARCHAR(40) NOT NULL,
            data_uri $type NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (batch_id, token)
        )");
    } catch (Throwable $e) { /* DB unavailable - the calling page will surface it */ }
}

// v12 upgrade (idempotent): subjects — the admin-managed list a subject on an
// exam is chosen from (includes/header.php -> admin_subjects.php), plus
// exams.subject_id (NULL = "Unspecified"). install.php / db_migrate.php build
// it from the schema files; live deployments get it on first use, so every
// page whose SQL mentions subjects calls this first.
//
// Pass an explicit connection when the caller owns one (ensure_schema() is
// handed the migrate target, which may not be the global db()); the static
// guard then only memoises the no-argument, global-db() case. The parameter
// is deliberately untyped — same as every other helper in this file that
// takes db() — so offline test doubles can drive it too.
function ensure_subjects($db = null): void {
    static $done = false;
    if ($db === null) {
        if ($done) return;
        $done = true;
        $db = db();
    }
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS subjects ('
                . 'id ' . ($driver === 'pgsql' ? 'SERIAL PRIMARY KEY' : 'INT AUTO_INCREMENT PRIMARY KEY') . ', '
                . 'name VARCHAR(100) NOT NULL UNIQUE, '
                . 'description VARCHAR(255) NULL, '
                . 'created_by INT NULL, '
                . 'created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
        } catch (Throwable $e) { /* exists */ }
        try { $db->exec('ALTER TABLE exams ADD COLUMN subject_id INT NULL'); } catch (Throwable $e) { /* exists */ }
        try {
            $db->exec('ALTER TABLE exams ADD CONSTRAINT fk_exams_subject'
                . ' FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL');
        } catch (Throwable $e) { /* constraint already there */ }
    } catch (Throwable $e) { /* DB unavailable - the calling page will surface it */ }
}

// v8 upgrade: anti-cheat tab-switch tracking columns on attempts.
// Called from student_take.php (writes) and teacher_review.php (reads).
// SMALLINT instead of TINYINT so it works on Postgres too.
function ensure_anti_cheat(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = db();
        try { $db->exec('ALTER TABLE attempts ADD COLUMN tab_violations INT DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
        try { $db->exec('ALTER TABLE attempts ADD COLUMN auto_submitted SMALLINT DEFAULT 0'); } catch (Throwable $e) { /* exists */ }
    } catch (Throwable $e) { /* DB unavailable */ }
}

// v9 runtime migration: attempts.is_remedial — per-attempt remedial marker.
// Called by the pages that write or display scores. The column is added on
// the first call; the one-time backfill only runs when that ALTER succeeds.
function ensure_remedial_flag(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db = db();
        $added = false;
        try { $db->exec('ALTER TABLE attempts ADD COLUMN is_remedial SMALLINT NOT NULL DEFAULT 0'); $added = true; }
        catch (Throwable $e) { /* column already exists */ }
        if ($added) {
            try {
                // One-time backfill: attempts submitted while the student was
                // already on the remedial list (assigned_at <= submitted_at),
                // so a pre-assignment original attempt stays unflagged.
                $db->exec('UPDATE attempts a SET is_remedial=1 WHERE a.submitted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM exam_students es WHERE es.exam_id=a.exam_id AND es.student_id=a.student_id AND es.assigned_at <= a.submitted_at)');
            } catch (Throwable $e) { /* best-effort */ }
            try {
                // One remedial sitting only: students who already used their
                // remedial lose the retake grant (Retake button disappears).
                $db->exec('UPDATE exam_students es SET allow_retake=0 WHERE es.allow_retake<>0 AND EXISTS (
                    SELECT 1 FROM attempts a WHERE a.exam_id=es.exam_id AND a.student_id=es.student_id
                    AND a.submitted_at IS NOT NULL AND a.is_remedial=1)');
            } catch (Throwable $e) { /* best-effort */ }
        }
    } catch (Throwable $e) { /* DB unavailable */ }
}

// Returns true when attempts.is_remedial exists. Mirrors
// has_per_student_retake(): lets a page fall back to the pre-flag SQL when
// includes/schema.php itself is stale (partial deploy), instead of crashing.
function has_remedial_flag(): bool {
    static $has = null;
    if ($has !== null) return $has;
    try {
        db()->query('SELECT is_remedial FROM attempts LIMIT 1');
        $has = true;
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}

// Returns true when the per-student retake column is usable.
function has_per_student_retake(): bool {
    static $has = null;
    if ($has !== null) return $has;
    try {
        db()->query('SELECT allow_retake FROM exam_students LIMIT 1');
        $has = true;
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}

// Fairness cap: remedial students (anyone on the teacher's exam_students list
// for this exam) can only score up to the passing percent. E.g. passing 12/20,
// remedial 17/20 -> stored as 12/20. Normal students (no assignment row) keep
// their full score. Returns [score, pct, capped_bool].
function apply_remedial_cap(float $score, float $total, float $passing_percent, bool $is_remedial): array {
    $pct = $total > 0 ? round($score / $total * 100, 2) : 0;
    if ($is_remedial && $pct > (float)$passing_percent) {
        $pct = round((float)$passing_percent, 2);
        $score = round($total * (float)$passing_percent / 100, 2);
        // Drop trailing .0 for whole numbers (12.0 -> 12) to match attempt totals.
        if ((float)$score == (int)$score) $score = (float)(int)$score;
        return [$score, $pct, true];
    }
    return [$score, $pct, false];
}

// True when this student was assigned remedial for this exam (any row).
function is_remedial_assignee(int $exam_id, int $student_id): bool {
    try {
        $st = db()->prepare('SELECT 1 FROM exam_students WHERE exam_id=? AND student_id=? LIMIT 1');
        // LIMIT 1 fails on some MSSQL drivers; fallback without it.
        try { $st->execute([$exam_id, $student_id]); }
        catch (Throwable $e) {
            $st = db()->prepare('SELECT 1 FROM exam_students WHERE exam_id=? AND student_id=?');
            $st->execute([$exam_id, $student_id]);
        }
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

// Mark one answer against its question with exactly the rules student_take.php
// uses at submit time (kept here so re-scoring can never drift from scoring).
// Returns [is_correct(bool), points_earned(float)].
// Essays are never auto-marked: their points come from teacher_grade.php.
function grade_answer_row(array $q, $student_answer): array {
    $ans = trim((string)($student_answer ?? ''));
    $correct = (string)($q['correct_answer'] ?? '');
    $points = (float)$q['points'];

    if ($q['qtype'] === 'essay') return [false, 0.0];

    if ($q['qtype'] === 'mcq') {
        $ok = strtoupper(substr($ans, 0, 1)) === strtoupper($correct);
    } elseif ($q['qtype'] === 'truefalse') {
        $ok = strtolower($ans) === strtolower($correct);
    } elseif ($q['qtype'] === 'arrangingsteps') {
        $submitted = array_values(array_filter(array_map('trim', explode('-', $ans))));
        $seq = array_values(array_filter(array_map('trim', explode('-', trim($correct)))));
        $matches = 0;
        $steps = count($seq);
        for ($i = 0; $i < min(count($submitted), $steps); $i++) {
            if ($submitted[$i] === $seq[$i]) $matches++;
        }
        $ok = $steps > 0 && $matches === $steps;
        return [$ok, $steps > 0 ? round($points * ($matches / $steps), 2) : 0.0];
    } else { // identification
        $ok = strtolower($ans) === strtolower(trim($correct));
    }
    return [$ok, $ok ? $points : 0.0];
}

// Re-score every submitted attempt of an exam after its marking scheme changed
// (correct answer, points, type or steps edited, or a question deleted). Essay
// answers keep the points the teacher awarded manually. Each attempt's total is
// rebuilt from the questions that student actually sat for, at current point
// values — so adding a question later does not change older attempts.
// Returns the number of submitted attempts re-scored.
function regrade_exam_attempts(int $exam_id): int {
    $st = db()->prepare('SELECT passing_percent FROM exams WHERE id=?');
    $st->execute([$exam_id]);
    $exam = $st->fetch();
    if (!$exam) return 0;

    $st = db()->prepare('SELECT id, qtype, points, correct_answer FROM questions WHERE exam_id=?');
    $st->execute([$exam_id]);
    $questions = [];
    $examTotal = 0.0;
    $hasEssay = false;
    foreach ($st->fetchAll() as $q) {
        $questions[(int)$q['id']] = $q;
        $examTotal += (float)$q['points'];
        if ($q['qtype'] === 'essay') $hasEssay = true;
    }

    $st = db()->prepare('SELECT id, student_id, score, total, percentage, needs_grading FROM attempts WHERE exam_id=? AND submitted_at IS NOT NULL');
    $st->execute([$exam_id]);
    $attempts = $st->fetchAll();
    if (!$attempts) return 0;

    $flag_ok = function_exists('has_remedial_flag') && has_remedial_flag();
    $ansSt = db()->prepare('SELECT id, question_id, student_answer, is_correct, points_earned FROM answers WHERE attempt_id=?');
    $updAns = db()->prepare('UPDATE answers SET is_correct=?, points_earned=? WHERE id=?');
    $updAtt = $flag_ok
        ? db()->prepare('UPDATE attempts SET score=?, total=?, percentage=?, needs_grading=?, is_remedial=? WHERE id=?')
        : db()->prepare('UPDATE attempts SET score=?, total=?, percentage=?, needs_grading=? WHERE id=?');

    $done = 0;
    foreach ($attempts as $att) {
        $ansSt->execute([(int)$att['id']]);
        $rows = $ansSt->fetchAll();

        $score = 0.0;
        $total = 0.0;
        $answersChanged = false;
        foreach ($rows as $a) {
            $q = $questions[(int)$a['question_id']] ?? null;
            if (!$q) continue; // question removed (its answers cascade away)
            $total += (float)$q['points'];
            if ($q['qtype'] === 'essay') { // manual grading stands
                $score += (float)$a['points_earned'];
                continue;
            }
            [$ok, $earned] = grade_answer_row($q, $a['student_answer']);
            $score += $earned;
            if ((int)$a['is_correct'] !== ($ok ? 1 : 0) || (float)$a['points_earned'] !== (float)$earned) {
                $updAns->execute([$ok ? 1 : 0, $earned, (int)$a['id']]);
                $answersChanged = true;
            }
        }
        if (!$rows) {
            // No answers recorded (questions were wiped): the student now has
            // nothing marked — fall back to the exam as it stands.
            if ($examTotal <= 0) continue;
            $score = 0.0;
            $total = $examTotal;
        }
        if ($total <= 0) continue;

        $is_remedial = is_remedial_assignee($exam_id, (int)$att['student_id']);
        [$score, $pct] = apply_remedial_cap((float)$score, (float)$total, (float)$exam['passing_percent'], $is_remedial);
        $needs = $hasEssay ? (int)$att['needs_grading'] : 0;

        // Only touch (and count) attempts whose stored values really changed,
        // so the caller's flash message reports an accurate number.
        $changed = $answersChanged
            || (float)$att['score'] !== (float)$score
            || (float)$att['total'] !== (float)$total
            || (float)$att['percentage'] !== (float)$pct
            || (int)$att['needs_grading'] !== $needs;
        if ($flag_ok) {
            $st2 = db()->prepare('SELECT is_remedial FROM attempts WHERE id=?');
            $st2->execute([(int)$att['id']]);
            $oldRem = (int)($st2->fetchColumn() ?: 0);
            if ($oldRem !== ($is_remedial ? 1 : 0)) $changed = true;
        }
        if (!$changed) continue;

        if ($flag_ok) $updAtt->execute([$score, $total, $pct, $needs, $is_remedial ? 1 : 0, (int)$att['id']]);
        else $updAtt->execute([$score, $total, $pct, $needs, (int)$att['id']]);
        $done++;
    }
    return $done;
}
