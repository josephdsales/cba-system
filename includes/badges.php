<?php
// Shared badge helpers for remedial attempts.
// Requires includes/config.php first (for e()).

/**
 * Result text for an attempt: FOR CHECKING / PASSED / FAILED.
 */
function attempt_status(array $a, float $passing): string
{
    if (!empty($a['needs_grading'])) return 'FOR CHECKING';
    return (float)$a['percentage'] >= $passing ? 'PASSED' : 'FAILED';
}

/**
 * 🩺 REMEDIAL badge. When the original (pre-remedial) attempt is known, the
 * badge becomes a button: clicking it opens a popover showing the original
 * score, %, result and date, plus a link to review that attempt (behavior in
 * assets/app.js). Without an original attempt it stays a plain badge.
 *
 * @param array|null $orig      original attempt: id, score, total, percentage,
 *                              submitted_at, needs_grading
 * @param float      $passing   the exam's passing percent (for PASSED/FAILED)
 * @param string     $reviewHref link to review the original attempt
 */
function remedial_badge(?array $orig, float $passing, string $reviewHref): string
{
    $title = 'Score produced under remedial rules (capped at passing) — click to see the original score';
    if (!$orig) {
        return '<span class="badge b-draft" title="Score produced under remedial rules (capped at passing)">🩺 REMEDIAL</span>';
    }
    $status = attempt_status($orig, $passing);
    $color = $status === 'PASSED' ? 'style="color:var(--ok)"' : ($status === 'FAILED' ? 'style="color:var(--bad)"' : '');
    $date = date('m-d-Y H:i:s', strtotime((string)$orig['submitted_at']));
    return '<span class="rem-wrap">'
        . '<button type="button" class="badge b-draft rem-btn" title="' . e($title) . '" aria-haspopup="dialog" aria-expanded="false">🩺 REMEDIAL</button>'
        . '<span class="rem-pop" style="display:none" role="dialog" aria-label="Original attempt">'
        . '<b>Original attempt</b>'
        . '<span class="row"><span>Score</span><b>' . e($orig['score']) . '/' . e($orig['total']) . '</b></span>'
        . '<span class="row"><span>%</span><b>' . e($orig['percentage']) . '%</b></span>'
        . '<span class="row"><span>Result</span><b ' . $color . '>' . e($status) . '</b></span>'
        . '<span class="row"><span>Taken</span><b>' . e($date) . '</b></span>'
        . '<a class="btn small ghost" href="' . e($reviewHref) . '">🔍 View original attempt</a>'
        . '</span></span>';
}
