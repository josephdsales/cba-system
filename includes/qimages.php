<?php
// Question / choice images.
//
// Images are stored as base64 data URIs directly in the questions table
// (question_image, option_a_image ... option_d_image). Files on disk were
// ruled out because Render's free plan has an ephemeral filesystem: anything
// written at runtime is wiped on every redeploy, while the database survives.
//
// Include AFTER includes/config.php (uses e()).
// Pairs with ensure_question_images() in includes/schema.php.

const QIMG_MAX_BYTES = 2097152; // 2 MB accepted at upload time
const QIMG_MAX_DIM = 1600;      // longest side kept after downscaling

// Whitelisted image columns (also used as the SQL column whitelist).
function qimg_columns(): array {
    return ['question_image', 'option_a_image', 'option_b_image', 'option_c_image', 'option_d_image'];
}

// Returns the stored data URI when it is a usable image reference, else null.
// Cheap prefix/type check — values always come from qimg_from_upload(), this
// only guards against corrupt or hand-edited rows reaching an <img src>.
function qimg_uri(?string $uri): ?string {
    $uri = trim((string)$uri);
    if ($uri === '') return null;
    if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,[A-Za-z0-9+/]+={0,2}$#', $uri)) return null;
    return $uri;
}

// Validate + normalise one uploaded file.
// Returns [dataUri|null, error|null]. Neither is set when no file was sent.
function qimg_from_upload(array $file): array {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return [null, 'Image is larger than the server upload limit (2 MB).'];
    }
    if ($err !== UPLOAD_ERR_OK) return [null, 'Image upload failed (error ' . $err . ').'];
    if ((int)($file['size'] ?? 0) > QIMG_MAX_BYTES) {
        return [null, 'Image is too large — the limit is 2 MB.'];
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) return [null, 'Image upload failed.'];

    $info = @getimagesize($tmp);
    if ($info === false || empty($info['mime'])) return [null, 'That file is not a valid image.'];
    $mime = (string)$info['mime'];
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        return [null, 'Only JPEG, PNG, GIF or WebP images are allowed.'];
    }

    $bytes = @file_get_contents($tmp);
    if ($bytes === false || $bytes === '') return [null, 'The uploaded image could not be read.'];
    $bytes = qimg_shrink($bytes, $mime);

    return ['data:' . $mime . ';base64,' . base64_encode($bytes), null];
}

// Downscale oversized images so a question row never carries a huge payload.
// Best-effort: without GD (or on any failure) the original bytes are kept.
function qimg_shrink(string $bytes, string $mime): string {
    if ($mime === 'image/gif') return $bytes;                 // keep animations intact
    if (!function_exists('imagecreatefromstring')) return $bytes;
    try {
        $src = @imagecreatefromstring($bytes);
        if (!$src) return $bytes;
        $w = imagesx($src); $h = imagesy($src);
        if ($w <= QIMG_MAX_DIM && $h <= QIMG_MAX_DIM) { imagedestroy($src); return $bytes; }
        $scale = min(QIMG_MAX_DIM / $w, QIMG_MAX_DIM / $h);
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        if ($mime === 'image/jpeg') {
            imagefilledrectangle($out, 0, 0, $nw, $nh, imagecolorallocate($out, 255, 255, 255));
        } else {
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefilledrectangle($out, 0, 0, $nw, $nh, imagecolorallocatealpha($out, 0, 0, 0, 127));
        }
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        ob_start();
        $ok = false;
        if ($mime === 'image/jpeg') $ok = imagejpeg($out, null, 82);
        elseif ($mime === 'image/png') $ok = imagepng($out, null, 6);
        elseif ($mime === 'image/webp') $ok = function_exists('imagewebp') && imagewebp($out, null, 85);
        $new = ob_get_clean();
        imagedestroy($out);
        if (!$ok || $new === '' || $new === null) return $bytes;
        return strlen($new) < strlen($bytes) ? $new : $bytes;
    } catch (Throwable $e) {
        return $bytes;
    }
}

// <img> markup for a stored image, or '' when there is none.
// $cls picks the layout: 'q-img' (question stem) or 'opt-img' (a choice).
function qimg_html(?string $uri, string $alt = '', string $cls = 'q-img'): string {
    $u = qimg_uri($uri);
    if ($u === null) return '';
    return '<img class="' . e($cls) . '" src="' . e($u) . '" alt="' . e($alt) . '" loading="lazy">';
}

// Decode a stored image for the PDF writer: always returns JPEG bytes
// (PDF's DCTDecode path), because MiniPDF only embeds JPEG.
// Returns ['bytes'=>, 'w'=>, 'h'=>, 'channels'=>] or null when impossible.
function qimg_pdf(?string $uri): ?array {
    $u = qimg_uri($uri);
    if ($u === null) return null;
    $comma = strpos($u, ',');
    if ($comma === false) return null;
    $raw = base64_decode(substr($u, $comma + 1), true);
    if ($raw === false || $raw === '') return null;

    $info = @getimagesizefromstring($raw);
    if ($info === false) return null;
    $mime = (string)($info['mime'] ?? '');
    $w = (int)$info[0]; $h = (int)$info[1];
    if ($w < 1 || $h < 1) return null;
    $channels = (int)($info['channels'] ?? 3);

    if ($mime === 'image/jpeg' && ($channels === 1 || $channels === 3)) {
        return ['bytes' => $raw, 'w' => $w, 'h' => $h, 'channels' => $channels];
    }
    // Anything else (CMYK JPEG, PNG, GIF, WebP) is re-encoded to RGB JPEG
    // below — MiniPDF only embeds DeviceGray/DeviceRGB DCTDecode streams.
    if (!function_exists('imagecreatefromstring')) return null; // GD needed to re-encode
    try {
        $src = @imagecreatefromstring($raw);
        if (!$src) return null;
        $out = imagecreatetruecolor($w, $h);
        // JPEG has no alpha channel — flatten transparency onto white.
        imagefilledrectangle($out, 0, 0, $w, $h, imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $src, 0, 0, 0, 0, $w, $h);
        imagedestroy($src);
        ob_start();
        $ok = imagejpeg($out, null, 85);
        $bytes = ob_get_clean();
        imagedestroy($out);
        if (!$ok || $bytes === '' || $bytes === null) return null;
        return ['bytes' => $bytes, 'w' => $w, 'h' => $h, 'channels' => 3];
    } catch (Throwable $e) {
        return null;
    }
}

// Draw a stored image into a MiniPDF instance (includes/pdf.php).
// Silent no-op when there is no image or PDF support isn't loaded, so call
// sites never need their own guards. $x is the left edge in points.
function qimg_pdf_draw($pdf, ?string $uri, float $maxW = 460.0, float $maxH = 260.0, float $x = 50.0, int $gap = 6): void {
    if (!is_object($pdf) || !method_exists($pdf, 'addImage')) return;
    $img = qimg_pdf($uri);
    if ($img === null) return;
    $pdf->addImage($img['bytes'], $img['w'], $img['h'], $maxW, $maxH, $gap, $img['channels'], $x);
}
