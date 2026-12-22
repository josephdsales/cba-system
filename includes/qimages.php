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

// Storage target: images are compressed to fit this before they are stored.
const QIMG_MAX_BYTES = 2097152; // 2 MB
// Upload ceiling: files up to this size are accepted and auto-compressed
// (QIMG_ACCEPT_BYTES is what PHP's upload_max_filesize must allow).
const QIMG_ACCEPT_BYTES = 8388608; // 8 MB
const QIMG_MAX_DIM = 1600;      // longest side kept after downscaling
// .docx import: at most this many pictures are pulled out of one Word file.
const QIMG_IMPORT_MAX = 30;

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
// Big files are accepted (up to QIMG_ACCEPT_BYTES) and compressed down to
// QIMG_MAX_BYTES instead of being rejected.
function qimg_from_upload(array $file): array {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return [null, 'Image is larger than the server upload limit (8 MB).'];
    }
    if ($err !== UPLOAD_ERR_OK) return [null, 'Image upload failed (error ' . $err . ').'];
    if ((int)($file['size'] ?? 0) > QIMG_ACCEPT_BYTES) {
        return [null, 'Image is too large — the limit is 8 MB.'];
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) return [null, 'Image upload failed.'];

    $bytes = @file_get_contents($tmp);
    if ($bytes === false || $bytes === '') return [null, 'The uploaded image could not be read.'];
    return qimg_normalise($bytes);
}

// Validate + compress raw image bytes that did NOT come from an upload form
// (the .docx importer pulls pictures straight out of the zip).
// Returns [dataUri|null, error|null].
function qimg_normalise(string $bytes): array {
    if ($bytes === '') return [null, 'The image could not be read.'];
    $info = @getimagesizefromstring($bytes);
    if ($info === false || empty($info['mime'])) return [null, 'That file is not a valid image.'];
    $mime = (string)$info['mime'];
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        return [null, 'Only JPEG, PNG, GIF or WebP images are allowed.'];
    }
    [$bytes, $mime] = qimg_shrink($bytes, $mime);
    if (strlen($bytes) > QIMG_MAX_BYTES) {
        return [null, 'This image could not be compressed below 2 MB — please use a smaller image.'];
    }
    return ['data:' . $mime . ';base64,' . base64_encode($bytes), null];
}

// Compress an image so a question row never carries a huge payload:
// longest side is capped at QIMG_MAX_DIM and the bytes at QIMG_MAX_BYTES.
// Returns [bytes, mime] — the mime may change when that is the only way to
// get under the limit (an oversized PNG/GIF/WebP falls back to JPEG; an
// oversized GIF also loses its animation, which GD cannot re-encode).
// Best-effort: without GD (or on any failure) the original bytes are kept.
function qimg_shrink(string $bytes, string $mime): array {
    if (!function_exists('imagecreatefromstring')) return [$bytes, $mime];
    $info = @getimagesizefromstring($bytes);
    if ($info === false) return [$bytes, $mime];
    $w = (int)$info[0]; $h = (int)$info[1];
    if ($w < 1 || $h < 1) return [$bytes, $mime];
    // Already small enough in both dimensions and bytes: keep the original
    // encoding untouched (also keeps animated GIFs animated).
    if ($w <= QIMG_MAX_DIM && $h <= QIMG_MAX_DIM && strlen($bytes) <= QIMG_MAX_BYTES) {
        return [$bytes, $mime];
    }
    // Animated GIFs are handed over as-is when they fit; a >2 MB GIF cannot be
    // re-encoded by GD without dropping the animation, so it becomes a PNG.
    if ($mime === 'image/gif' && strlen($bytes) <= QIMG_MAX_BYTES) return [$bytes, $mime];

    try {
        $src = @imagecreatefromstring($bytes);
        if (!$src) return [$bytes, $mime];

        // Output formats to try, in order of preference: the original one first,
        // then JPEG (with a white background) as the reliable size fallback.
        // An oversized GIF cannot keep its animation (GD re-encodes a single
        // frame anyway), so it is re-encoded as PNG/JPEG instead.
        if ($mime === 'image/gif') $targets = ['image/png', 'image/jpeg'];
        else $targets = array_merge([$mime], $mime === 'image/jpeg' ? [] : ['image/jpeg']);

        // Scale ladder: fit inside QIMG_MAX_DIM, then keep shrinking while the
        // result is still over the byte limit.
        $fit = min(QIMG_MAX_DIM / $w, QIMG_MAX_DIM / $h, 1.0);
        $scales = [];
        for ($s = $fit; $s >= 0.15 && count($scales) < 6; $s *= 0.75) $scales[] = $s;

        $best = null; $bestLen = PHP_INT_MAX; $bestMime = null;
        foreach ($scales as $sc) {
            $nw = max(1, (int)round($w * $sc));
            $nh = max(1, (int)round($h * $sc));
            foreach ($targets as $tgt) {
                $out = qimg_render($src, $nw, $nh, $tgt, $w, $h);
                if ($out === null) continue;
                foreach (qimg_qualities($tgt) as $q) {
                    $enc = qimg_encode($out, $tgt, $q);
                    if ($enc === null || $enc === '') continue;
                    $len = strlen($enc);
                    if ($len < $bestLen) { $best = $enc; $bestLen = $len; $bestMime = $tgt; }
                    if ($len <= QIMG_MAX_BYTES) {
                        imagedestroy($out);
                        imagedestroy($src);
                        return [$enc, $tgt];
                    }
                }
                imagedestroy($out);
            }
        }
        imagedestroy($src);
        // Could not reach the limit: keep the smallest result we managed to make
        // (the caller rejects it if it is still over QIMG_MAX_BYTES).
        if ($best !== null && $bestLen < strlen($bytes)) return [$best, $bestMime];
        return [$bytes, $mime];
    } catch (Throwable $e) {
        return [$bytes, $mime];
    }
}

// Resample $src into a fresh image of $nw × $nh for the given output format.
function qimg_render($src, int $nw, int $nh, string $tgt, int $w, int $h) {
    $out = @imagecreatetruecolor($nw, $nh);
    if (!$out) return null;
    if ($tgt === 'image/jpeg') {
        imagefilledrectangle($out, 0, 0, $nw, $nh, imagecolorallocate($out, 255, 255, 255));
    } else {
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefilledrectangle($out, 0, 0, $nw, $nh, imagecolorallocatealpha($out, 0, 0, 0, 127));
    }
    imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $out;
}

// Quality/compression ladder per format, best-quality-first.
function qimg_qualities(string $tgt): array {
    if ($tgt === 'image/png')  return [6, 9];          // imagepng() compression level
    if ($tgt === 'image/webp') return [85, 75, 65, 55, 45, 35];
    return [85, 75, 65, 55, 45, 35, 25];              // imagejpeg() quality
}

// Encode a rendered image at one quality setting. Returns bytes or null.
function qimg_encode($img, string $tgt, int $q): ?string {
    ob_start();
    $ok = false;
    if ($tgt === 'image/jpeg')      $ok = imagejpeg($img, null, $q);
    elseif ($tgt === 'image/png')   $ok = imagepng($img, null, $q);
    elseif ($tgt === 'image/webp')  $ok = function_exists('imagewebp') && imagewebp($img, null, $q);
    $out = ob_get_clean();
    if (!$ok || $out === null || $out === '') return null;
    return $out;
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
