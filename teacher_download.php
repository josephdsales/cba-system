<?php
// Teacher download: one student's review — PDF or Word (includes the answer key).
// Content comes from includes/review_export.php, shared with the student's own
// download so both formats render from one block list.
require __DIR__ . '/includes/config.php';
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/pdf.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/review_export.php';   // pulls in includes/qimages.php
require_once __DIR__ . '/includes/docx.php';
ensure_question_images();
ensure_subjects();
$user = require_role('teacher');

$attempt_id = (int)($_GET['attempt_id'] ?? 0);
$format = (($_GET['format'] ?? 'pdf') === 'docx') ? 'docx' : 'pdf';

$load = review_load('teacher', $attempt_id, $user);
if (!$load) { http_response_code(404); exit('Review not available.'); }
$attempt = $load['attempt'];
$blocks  = review_blocks($load);

// ---- Word: UTF-8 end to end, so math symbols survive ----
if ($format === 'docx') {
    $doc = new DocxWriter();
    $doc->setFooter(review_footer_text());
    foreach ($blocks as $b) {
        if ($b['t'] === 'line') {
            $doc->line($b['text'], $b['size'], $b['bold'], 0, $b['gap']);
        } elseif ($b['t'] === 'image') {
            $doc->addImageDataUri($b['uri'], $b['maxW'], $b['maxH']);
        } else {
            $doc->blank();
        }
    }
    $doc->send(review_filename('Review', (string)$attempt['title'],
        (string)$attempt['student_name'], 'docx'));
}

// ---- PDF ----
$pdf = new MiniPDF();
$pdf->setFooter(review_footer_text());
foreach ($blocks as $b) {
    if ($b['t'] === 'line') {
        $pdf->addLine($b['text'], $b['size'], $b['bold'], $b['gap']);
    } elseif ($b['t'] === 'image') {
        qimg_pdf_draw($pdf, $b['uri'], $b['maxW'], $b['maxH'], $b['x'], $b['gap']);
    } else {
        $pdf->blank();
    }
}

$bin = $pdf->render();
$fname = review_filename('Review', (string)$attempt['title'], (string)$attempt['student_name'], 'pdf');
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Content-Length: ' . strlen($bin));
header('Cache-Control: private, must-revalidate');
echo $bin;
exit;
