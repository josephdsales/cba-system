<?php
// Shared attempt-deletion helper for teachers (used by teacher_results.php
// and teacher_student_results.php).
// Requires includes/config.php (db()) first; uses includes/schema.php flags
// when available.

/**
 * Delete one attempt (answers + row) that belongs to $teacher_id's exam.
 * When the deleted attempt was a REMEDIAL result, the student's retake grant
 * (exam_students.allow_retake) is restored — it is revoked the moment a
 * remedial is submitted — so the student can retake the remedial. The grant is
 * only restored when no OTHER submitted remedial attempt remains for that
 * student+exam (one remedial sitting still applies), and only via UPDATE, so
 * a student the teacher removed from the remedial list is never re-inserted.
 *
 * @return array{0: bool, 1: string} [success, flash message]
 */
function delete_attempt_as_teacher(int $attempt_id, int $teacher_id): array
{
    $st = db()->prepare("SELECT a.* FROM attempts a JOIN exams e ON e.id=a.exam_id WHERE a.id=? AND e.teacher_id=?");
    $st->execute([$attempt_id, $teacher_id]);
    $attempt = $st->fetch();
    if (!$attempt) return [false, 'Attempt not found.'];

    $is_remedial = !empty($attempt['is_remedial']);
    $exam_id = (int)$attempt['exam_id'];
    $sid = (int)$attempt['student_id'];

    db()->prepare('DELETE FROM answers WHERE attempt_id=?')->execute([$attempt_id]);
    db()->prepare('DELETE FROM attempts WHERE id=?')->execute([$attempt_id]);

    if (!$is_remedial) return [true, 'Attempt deleted. Student can retake.'];

    // Remedial result deleted. Is another remedial sitting already on record?
    $st = db()->prepare('SELECT 1 FROM attempts WHERE exam_id=? AND student_id=? AND submitted_at IS NOT NULL AND is_remedial=1');
    $st->execute([$exam_id, $sid]);
    if ($st->fetchColumn()) {
        return [true, 'Remedial result deleted. The student already has another remedial attempt on record.'];
    }

    // Give the retake grant back so the Retake button reappears. UPDATE only:
    // never creates a row for a student no longer on the remedial list. (On
    // the legacy schema without the column, the grant lives on exams and was
    // never revoked, so nothing needs restoring.)
    if (function_exists('has_per_student_retake') && has_per_student_retake()) {
        try {
            db()->prepare('UPDATE exam_students SET allow_retake=1 WHERE exam_id=? AND student_id=?')
                ->execute([$exam_id, $sid]);
        } catch (Throwable $e) { /* best-effort */ }
    }
    return [true, 'Remedial result deleted. The student can now retake the remedial.'];
}
