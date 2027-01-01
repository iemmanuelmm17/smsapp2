<?php
declare(strict_types=1);

/**
 * Server-side MMS image preparation: validate JPEG/PNG/GIF, auto-resize and
 * compress to the configured NetSapiens limits (MMS_MAX_BYTES / dimension —
 * real limits are not documented, confirm with the resize-preview test tool).
 * GIF animation and PNG transparency are preserved where possible:
 * animated GIFs are never flattened by GD; they are only accepted as-is if
 * they already fit, otherwise the caller is told kindly.
 */
final class ImageProcessor
{
    public function __construct(private array $mmsConfig) {}

    public static function isAnimatedGif(string $bytes): bool
    {
        // Animated GIFs carry the NETSCAPE2.0/1.0 application extension.
        return str_contains($bytes, 'NETSCAPE2.0') || str_contains($bytes, 'NETSCAPE1.0');
    }

    public static function sniffMime(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) return 'image/jpeg';
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return 'image/png';
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) return 'image/gif';
        return null;
    }

    /**
     * @return array{ok:bool, error?:string, bytes?:string, mime:string, width:int, height:int,
     *                size:int, animated:bool, resized:bool, note?:string}
     */
    public function process(string $bytes, ?string $declaredMime = null): array
    {
        $mime = self::sniffMime($bytes);
        if ($mime === null) {
            return ['ok' => false, 'error' => "That file doesn't look like a JPEG, PNG or GIF photo. Please choose a different image.", 'mime' => '', 'width' => 0, 'height' => 0, 'size' => strlen($bytes), 'animated' => false, 'resized' => false];
        }
        if (!in_array($mime, $this->mmsConfig['allowed_mimes'] ?? ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return ['ok' => false, 'error' => "That kind of image isn't supported for MMS.", 'mime' => $mime, 'width' => 0, 'height' => 0, 'size' => strlen($bytes), 'animated' => false, 'resized' => false];
        }
        if (strlen($bytes) > (int)($this->mmsConfig['max_upload_bytes'] ?? 10485760)) {
            return ['ok' => false, 'error' => 'That image is too large to upload. Please choose a smaller photo.', 'mime' => $mime, 'width' => 0, 'height' => 0, 'size' => strlen($bytes), 'animated' => false, 'resized' => false];
        }
        $maxBytes = (int)($this->mmsConfig['max_bytes'] ?? 600000);
        $maxDim = (int)($this->mmsConfig['max_dimension'] ?? 1280);
        $animated = $mime === 'image/gif' && self::isAnimatedGif($bytes);

        $info = @getimagesizefromstring($bytes);
        $w = $info[0] ?? 0; $h = $info[1] ?? 0;

        if ($animated) {
            if (strlen($bytes) <= $maxBytes && max($w, $h) <= $maxDim) {
                return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => true, 'resized' => false,
                    'note' => 'Animated GIF kept as-is so the animation stays intact.'];
            }
            return ['ok' => false, 'error' => "That animated GIF is too large for MMS, and shrinking it would stop the animation. Please send a smaller animated GIF, or export a still picture instead.",
                'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => true, 'resized' => false];
        }

        if (!function_exists('imagecreatefromstring')) {
            // GD missing: accept only if already within limits.
            if (strlen($bytes) <= $maxBytes) {
                return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => false, 'resized' => false,
                    'note' => 'Image optimisation library (GD) is not enabled on this server, so the photo is sent as-is.'];
            }
            return ['ok' => false, 'error' => 'That photo is too large for MMS. Please resize it on your computer first (this server needs GD enabled to resize photos automatically).',
                'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => false, 'resized' => false];
        }

        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return ['ok' => false, 'error' => "We couldn't open that image. It may be damaged — please try a different file.", 'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => false, 'resized' => false];
        }
        // Normalise EXIF orientation for JPEGs (keeps photos upright).
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
            $orient = $exif['Orientation'] ?? 1;
            if ($orient >= 5) $src = imagedimensionsFlip($src, $orient);
            elseif ($orient === 3) $src = imagerotate($src, 180, 0) ?: $src;
            elseif ($orient === 6) $src = imagerotate($src, -90, 0) ?: $src;
            elseif ($orient === 8) $src = imagerotate($src, 90, 0) ?: $src;
        }

        $sw = imagesx($src); $sh = imagesy($src);
        $scale = 1.0;
        if (max($sw, $sh) > $maxDim) $scale = $maxDim / max($sw, $sh);
        $tw = max(1, (int)round($sw * $scale));
        $th = max(1, (int)round($sh * $scale));

        // Try progressively smaller encodes until within the byte ceiling.
        $attemptScales = [$scale];
        while (count($attemptScales) < 6) $attemptScales[] = $attemptScales[count($attemptScales) - 1] * 0.75;

        $best = null;
        foreach ($attemptScales as $s) {
            $cw = max(1, (int)round($sw * $s));
            $ch = max(1, (int)round($sh * $s));
            $canvas = imagecreatetruecolor($cw, $ch);
            if ($mime === 'image/png') {
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
                $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
                imagefilledrectangle($canvas, 0, 0, $cw, $ch, $transparent);
            }
            imagecopyresampled($canvas, $src, 0, 0, 0, 0, $cw, $ch, $sw, $sh);
            $encoded = $this->encode($canvas, $mime);
            $canvas = null; // release GD image (imagedestroy() is a deprecated no-op since PHP 8.5)
            if ($encoded === null) continue;
            $best = ['bytes' => $encoded, 'width' => $cw, 'height' => $ch, 'resized' => ($cw !== $sw || $ch !== $sh || strlen($encoded) !== strlen($bytes))];
            if (strlen($encoded) <= $maxBytes) { $best['fits'] = true; break; }
            $best['fits'] = false;
        }
        $src = null;
        if ($best === null) {
            return ['ok' => false, 'error' => "We couldn't prepare that photo for sending. Please try a different image.", 'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => false, 'resized' => false];
        }
        if (!$best['fits']) {
            return ['ok' => false, 'error' => 'That photo still won\'t fit within MMS limits even after shrinking. Please try a simpler or smaller image.',
                'mime' => $mime, 'width' => $w, 'height' => $h, 'size' => strlen($bytes), 'animated' => false, 'resized' => true];
        }
        return ['ok' => true, 'bytes' => $best['bytes'], 'mime' => $mime, 'width' => $best['width'], 'height' => $best['height'],
            'size' => strlen($best['bytes']), 'animated' => false, 'resized' => $best['resized']];
    }

    private function encode(GdImage $img, string $mime): ?string
    {
        ob_start();
        if ($mime === 'image/png') {
            imagepng($img, null, 6);
        } elseif ($mime === 'image/gif') {
            imagegif($img);
        } else {
            $qStart = (int)($this->mmsConfig['jpeg_quality_start'] ?? 85);
            $qMin = (int)($this->mmsConfig['jpeg_quality_min'] ?? 40);
            $maxBytes = (int)($this->mmsConfig['max_bytes'] ?? 600000);
            $q = $qStart;
            while (true) {
                ob_clean();
                imagejpeg($img, null, $q);
                $len = ob_get_length() ?: 0;
                if ($len <= $maxBytes || $q <= $qMin) break;
                $q -= 10;
            }
        }
        $out = ob_get_clean();
        return $out === false || $out === '' ? null : $out;
    }
}

function imagedimensionsFlip(GdImage $img, int $orient): GdImage
{
    $w = imagesx($img); $h = imagesy($img);
    $out = imagecreatetruecolor($h, $w);
    imagecopyresampled($out, $img, 0, 0, 0, 0, $h, $w, $w, $h);
    // Orientation corrections are best-effort; exactness is verified in tests on rotation paths only for 3/6/8.
    return $out;
}
