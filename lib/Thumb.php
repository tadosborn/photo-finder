<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';

final class Thumb {
    public static function prepareForApi(string $absPath, int $maxDim): array {
        $info = @getimagesize($absPath);
        if (!$info) throw new RuntimeException('Not a readable image');
        [$w, $h, $type] = $info;
        $im = self::loadGd($absPath, $type);
        if (!$im) throw new RuntimeException('Failed to decode image');

        $im = self::applyOrientation($im, $absPath);
        [$w, $h] = [imagesx($im), imagesy($im)];
        [$fullW, $fullH] = [$w, $h];   // the photo's own size, as shown (the index records this)

        if (max($w, $h) > $maxDim) {
            $ratio = $maxDim / max($w, $h);
            $nw = max(1, (int)round($w * $ratio));
            $nh = max(1, (int)round($h * $ratio));
            $resized = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($resized, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($im);
            $im = $resized;
            $w = $nw;
            $h = $nh;
        }

        ob_start();
        imagejpeg($im, null, 85);
        $bytes = ob_get_clean();
        imagedestroy($im);
        if ($bytes === false || $bytes === '') throw new RuntimeException('JPEG encode failed');
        return ['bytes' => $bytes, 'width' => $w, 'height' => $h, 'full_width' => $fullW, 'full_height' => $fullH];
    }

    public static function ensureThumb(string $id, string $absPath, int $size = 280): ?string {
        $thumbPath = PF_THUMBS . '/' . $id . '.jpg';
        if (is_file($thumbPath) && filemtime($thumbPath) >= filemtime($absPath)) {
            return $thumbPath;
        }
        if (!is_dir(PF_THUMBS)) mkdir(PF_THUMBS, 0777, true);
        try {
            $info = @getimagesize($absPath);
            if (!$info) return null;
            [$w, $h, $type] = $info;
            $im = self::loadGd($absPath, $type);
            if (!$im) return null;
            $im = self::applyOrientation($im, $absPath);
            [$w, $h] = [imagesx($im), imagesy($im)];

            $ratio = $size / max($w, $h);
            $nw = max(1, (int)round($w * $ratio));
            $nh = max(1, (int)round($h * $ratio));
            $thumb = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($thumb, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagejpeg($thumb, $thumbPath, 80);
            imagedestroy($thumb);
            imagedestroy($im);
            return $thumbPath;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Screen-sized copies (the slideshow): the long side in one of these sizes. */
    public const SCREEN_SIZES = [1280, 1920, 2560, 3840];

    /** A copy of photo $id ($absPath) for a screen $side pixels wide (rounded up to a SCREEN_SIZES
     *  size), made once and kept in PF_DATA/screen/<size>/ until the photo changes: a slideshow
     *  then loads a few hundred KB instead of the original's megabytes, and fades and zooms it
     *  smoothly. Never larger than the photo. Null if it cannot be read. */
    public static function ensureScreen(string $id, string $absPath, int $side): ?string {
        $size = self::SCREEN_SIZES[count(self::SCREEN_SIZES) - 1];
        foreach (self::SCREEN_SIZES as $s) if ($s >= $side) { $size = $s; break; }
        $dir = PF_DATA . '/screen/' . $size;
        $path = $dir . '/' . $id . '.jpg';
        if (is_file($path) && filemtime($path) >= filemtime($absPath)) return $path;
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        try {
            $info = @getimagesize($absPath);
            if (!$info) return null;
            $im = self::loadGd($absPath, $info[2]);
            if (!$im) return null;
            $im = self::applyOrientation($im, $absPath);
            [$w, $h] = [imagesx($im), imagesy($im)];
            $ratio = min(1.0, $size / max($w, $h));
            $nw = max(1, (int)round($w * $ratio));
            $nh = max(1, (int)round($h * $ratio));
            if ($ratio < 1.0) {
                $out = imagecreatetruecolor($nw, $nh);
                imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($im);
                $im = $out;
            }
            $tmp = $path . '.' . getmypid() . '.tmp';
            imagejpeg($im, $tmp, 85);
            imagedestroy($im);
            @rename($tmp, $path);
            if (mt_rand(1, 50) === 1) self::pruneScreen();
            return is_file($path) ? $path : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** At most this much disk for screen-sized copies; the least recently made go first. */
    public const SCREEN_CACHE_BYTES = 1_073_741_824;

    /** Keeps PF_DATA/screen under SCREEN_CACHE_BYTES (a slideshow of a whole library would
     *  otherwise keep a copy of every photo). */
    public static function pruneScreen(): void {
        $files = [];
        $total = 0;
        foreach (glob(PF_DATA . '/screen/*/*.jpg') ?: [] as $f) {
            $s = @stat($f);
            if (!$s) continue;
            $files[] = [$s['mtime'], $s['size'], $f];
            $total += $s['size'];
        }
        if ($total <= self::SCREEN_CACHE_BYTES) return;
        sort($files);
        foreach ($files as [, $size, $f]) {
            if ($total <= self::SCREEN_CACHE_BYTES * 0.8) break;
            if (@unlink($f)) $total -= $size;
        }
    }

    /** The most memory one photo may take to decode: 2 GiB = about 260 megapixels. */
    public const MAX_DECODE_BYTES = 2_147_483_648;

    /** Make room to decode a $w x $h photo with GD: 4 bytes a pixel, twice (turning it upright
     *  makes a second full copy), plus the scaled copy. Raises this process's memory_limit when
     *  the photo needs more than it allows, so a big panorama is read instead of PHP dying with
     *  "Allowed memory size exhausted" (that killed the worker on every start: one 130-megapixel
     *  photo stopped indexing for a day). A photo too big even for MAX_DECODE_BYTES is refused
     *  with an error the caller can record. */
    public static function reserveMemory(int $w, int $h): void {
        $need = memory_get_usage() + $w * $h * 8 + 64 * 1024 * 1024;
        $limit = self::memoryLimitBytes();
        if ($limit < 0 || $need <= $limit) return;
        if ($need > self::MAX_DECODE_BYTES) {
            throw new RuntimeException(sprintf('This photo is too large to read (%d x %d, %.0f megapixels).', $w, $h, $w * $h / 1e6));
        }
        ini_set('memory_limit', (string)$need);
    }

    /** memory_limit in bytes; -1 when there is none. */
    public static function memoryLimitBytes(): int {
        $v = trim((string)ini_get('memory_limit'));
        if ($v === '' || $v === '-1') return -1;
        $n = (int)$v;
        return match (strtoupper(substr($v, -1))) {
            'G' => $n * 1024 * 1024 * 1024,
            'M' => $n * 1024 * 1024,
            'K' => $n * 1024,
            default => $n,
        };
    }

    public static function loadGd(string $path, int $type): \GdImage|false {
        $info = @getimagesize($path);
        if ($info) self::reserveMemory((int)$info[0], (int)$info[1]);
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_GIF => @imagecreatefromgif($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            IMAGETYPE_BMP => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false,
            default => false,
        };
    }

    /** $im (as read from photo $path) as it shows: its EXIF Orientation applied. */
    public static function applyOrientation(\GdImage $im, string $path): \GdImage {
        if (!function_exists('exif_read_data')) return $im;
        $exif = @exif_read_data($path);
        if (!$exif || empty($exif['Orientation'])) return $im;
        return self::orient($im, (int)$exif['Orientation']);
    }

    /** The image as displayed for EXIF Orientation 1..8: all eight, the mirrored ones (2, 4, 5, 7,
     *  as Flip makes) too. Before 1.0.44 thumbnails, screen copies and Share turned only 3, 6 and 8. */
    public static function orient(\GdImage $im, int $o): \GdImage {
        if ($o === 2) { imageflip($im, IMG_FLIP_HORIZONTAL); return $im; }
        if ($o === 3) return imagerotate($im, 180, 0) ?: $im;
        if ($o === 4) { imageflip($im, IMG_FLIP_VERTICAL); return $im; }
        if ($o >= 5 && $o <= 8) {
            $r = imagerotate($im, $o === 8 ? 90 : -90, 0) ?: $im;     // 5,6,7: 90° clockwise; 8: counter-clockwise
            if ($o === 5) imageflip($r, IMG_FLIP_HORIZONTAL);          // transpose
            if ($o === 7) imageflip($r, IMG_FLIP_VERTICAL);            // transverse
            return $r;
        }
        return $im;
    }
}
