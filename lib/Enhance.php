<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Exif.php';
require_once __DIR__ . '/Exporter.php';
require_once __DIR__ . '/Thumb.php';   // the kept original's thumbnail
require_once __DIR__ . '/Fixes.php';   // the record of what fixed a photo

/**
 * Photo enhancement: white balance, levels, brightness, contrast, saturation and mild
 * sharpening, with GD only.
 *
 * The browser draws the preview (the "Enhance" block in index.php) and this class saves the
 * full-size photo from the same settings and the same arithmetic, so the preview is what gets
 * saved (tested: identical pixels). knobs(), gains(), curves() and tables() are mirrored by
 * enhKnobs(), enhGains(), enhCurves() and enhTables() in index.php: change one, change the other.
 *
 * Per pixel:
 *   L_k(v)  per-channel curve: white-balance gain (warmth, tint) -> levels (black and white
 *           point) -> brightness (midtone curve (1+k)x/(1+kx)) -> contrast (S-curve)
 *   out_c = sum_k M[c][k] * L_k(o_k) + a * (Y(L(o)) - Y(L(b)))
 *           M = saturation around Rec.601 luma, b = the blurred pixel, a = sharpen amount.
 *           The sharpening is a luma-only unsharp mask, so it adds no colour fringes.
 * All of it folds into integer tables; the full-size pass is three table lookups per input
 * pixel (one image) or six (with sharpening), see apply().
 *
 * Sharpening works at screen scale: the blur is made at the preview size (1600 px) and
 * enlarged, so the full-size photo gets the same visible crispness the preview shows. It
 * helps slightly soft photos. It cannot undo real blur (focus or camera shake).
 *
 * The photo is processed in its stored orientation and keeps its EXIF Orientation, so face
 * regions, dimensions and every other orientation-dependent tag stay valid. Only the preview
 * is rotated (GD ignores EXIF orientation).
 *
 * Crop and spots (1.0.42), before the colour: the page sends both in the photo's DISPLAYED frame,
 * 0..1 of its width and height (crop {x, y, w, h}; a spot {x, y, r, sx, sy}: centre, radius as a
 * fraction of the width, and the centre of the patch that covers it, chosen by the page so the
 * saved photo uses the same patch as the preview). toStored() turns them into the stored frame.
 *   - A spot is healed (healSpot, mirrored by enhHealSpot in index.php): the disc is replaced by
 *     the patch, plus a plane fitted to the difference between the two on the ring just outside,
 *     so the patch's grain stays and its colour meets the surroundings; the edge is feathered.
 *   - The crop cuts the photo; face boxes and the file's face regions describe the old frame, so
 *     the boxes are moved (cropFaces) and the regions left out until Embed metadata writes them.
 *   - detectPrint() finds a print on a scanner bed (white on two or more sides, a straight edge)
 *     for Auto and the "Find the photo" button; Auto's colour is then measured on the print only.
 * Sharpening keeps the preview's screen scale: the blur is made at the ratio the preview has to
 * the WHOLE photo, cropped or not (blurFor's $ratio).
 */
final class Enhance {
    public const PREVIEW_MAX = 1600;
    public const MAX_PIXELS = 50_000_000;
    public const KEYS = ['brightness', 'contrast', 'warmth', 'tint', 'saturation', 'sharpen'];
    public const MAX_SPOTS = 500;
    private const STATS_MAX = 400;
    private const FP = 64;                       // table fixed point: 6 fractional bits
    private const W = [0.299, 0.587, 0.114];     // Rec.601 luma, as GD's grayscale filter
    private const QUALITY = 92;

    // ---- Settings ----

    public static function neutral(): array {
        return ['levels' => null, 'brightness' => 0, 'contrast' => 0, 'warmth' => 0, 'tint' => 0, 'saturation' => 0, 'sharpen' => 0,
                'crop' => null, 'spots' => []];
    }

    /** Clamp whatever the page sent to the ranges the sliders offer. */
    public static function sanitize(array $in): array {
        $p = self::neutral();
        foreach (self::KEYS as $k) {
            $v = (int)round((float)($in[$k] ?? 0));
            $p[$k] = max($k === 'sharpen' ? 0 : -100, min(100, $v));
        }
        $lv = $in['levels'] ?? null;
        if (is_array($lv) && isset($lv['lo'], $lv['hi'])) {
            $lo = max(0.0, min(0.3, (float)$lv['lo']));
            $hi = max(0.5, min(1.0, (float)$lv['hi']));
            if ($hi - $lo < 0.3) $hi = min(1.0, $lo + 0.3);
            if ($lo > 0.0 || $hi < 1.0) $p['levels'] = ['lo' => round($lo, 4), 'hi' => round($hi, 4)];
        }
        $c = $in['crop'] ?? null;
        if (is_array($c) && isset($c['x'], $c['y'], $c['w'], $c['h'])) {
            $x = max(0.0, min(0.98, (float)$c['x']));
            $y = max(0.0, min(0.98, (float)$c['y']));
            $w = max(0.02, min(1.0 - $x, (float)$c['w']));
            $h = max(0.02, min(1.0 - $y, (float)$c['h']));
            // A crop that keeps (nearly) everything is no crop.
            if (!($x < 0.0005 && $y < 0.0005 && $w > 0.999 && $h > 0.999)) {
                $p['crop'] = ['x' => round($x, 6), 'y' => round($y, 6), 'w' => round($w, 6), 'h' => round($h, 6)];
            }
        }
        $spots = is_array($in['spots'] ?? null) ? array_slice(array_values($in['spots']), 0, self::MAX_SPOTS) : [];
        foreach ($spots as $s) {
            if (!is_array($s) || !isset($s['x'], $s['y'], $s['r'], $s['sx'], $s['sy'])) continue;
            $f = static fn($v) => round(max(0.0, min(1.0, (float)$v)), 6);
            $p['spots'][] = ['x' => $f($s['x']), 'y' => $f($s['y']), 'r' => round(max(0.0003, min(0.1, (float)$s['r'])), 6),
                             'sx' => $f($s['sx']), 'sy' => $f($s['sy'])];
        }
        return $p;
    }

    /** No colour change (the six sliders and levels): crop and spots aside. */
    public static function colourNeutral(array $p): bool {
        if (($p['levels'] ?? null) !== null) return false;
        foreach (self::KEYS as $k) if (($p[$k] ?? 0) !== 0) return false;
        return true;
    }

    public static function isNeutral(array $p): bool {
        return self::colourNeutral($p) && ($p['crop'] ?? null) === null && empty($p['spots']);
    }

    // ---- Crop and spots ----

    /** A point given as 0..1 of the photo as it is shown, as 0..1 of its stored frame (EXIF
     *  Orientation $o: what orient() turns the stored image into). */
    public static function toStored(float $u, float $v, int $o): array {
        return match ($o) {
            2 => [1 - $u, $v],
            3 => [1 - $u, 1 - $v],
            4 => [$u, 1 - $v],
            5 => [$v, $u],
            6 => [$v, 1 - $u],
            7 => [1 - $v, 1 - $u],
            8 => [1 - $v, $u],
            default => [$u, $v],
        };
    }

    /** The crop (shown frame, 0..1) in the stored image's pixels: ['x','y','width','height']. */
    public static function cropRect(int $w, int $h, array $c, int $o): array {
        [$s0, $t0] = self::toStored((float)$c['x'], (float)$c['y'], $o);
        [$s1, $t1] = self::toStored((float)$c['x'] + (float)$c['w'], (float)$c['y'] + (float)$c['h'], $o);
        $x0 = (int)floor(min($s0, $s1) * $w + 0.5);
        $x1 = (int)floor(max($s0, $s1) * $w + 0.5);
        $y0 = (int)floor(min($t0, $t1) * $h + 0.5);
        $y1 = (int)floor(max($t0, $t1) * $h + 0.5);
        $x0 = max(0, min($w - 1, $x0));
        $y0 = max(0, min($h - 1, $y0));
        return ['x' => $x0, 'y' => $y0, 'width' => max(1, min($w, $x1) - $x0), 'height' => max(1, min($h, $y1) - $y0)];
    }

    /** Heal every spot, in order, on the stored image (orientation $o). */
    public static function healAll(\GdImage $im, array $spots, int $o): void {
        $w = imagesx($im);
        $h = imagesy($im);
        $shownW = $o >= 5 ? $h : $w;
        foreach ($spots as $s) {
            [$cs, $ct] = self::toStored((float)$s['x'], (float)$s['y'], $o);
            [$ss, $st] = self::toStored((float)$s['sx'], (float)$s['sy'], $o);
            self::healSpot($im, $cs * $w, $ct * $h, (float)$s['r'] * $shownW,
                (int)floor(($ss - $cs) * $w + 0.5), (int)floor(($st - $ct) * $h + 0.5));
        }
    }

    /** Replace the disc of radius $r around ($cx, $cy) (pixel units; pixel x covers x..x+1) by
     *  the disc $dx, $dy away, corrected by a plane fitted to (here - there) on the ring just
     *  outside, with a feathered edge. Mirrored by enhHealSpot() in index.php. */
    public static function healSpot(\GdImage $im, float $cx, float $cy, float $r, int $dx, int $dy): void {
        $W = imagesx($im);
        $H = imagesy($im);
        $R = max(1.0, $r);
        $Ro = $R + max(2.0, $R * 0.35);
        $F = max(1.0, $R * 0.25);
        $x0 = max(0, (int)floor($cx - $Ro));
        $x1 = min($W - 1, (int)ceil($cx + $Ro));
        $y0 = max(0, (int)floor($cy - $Ro));
        $y1 = min($H - 1, (int)ceil($cy + $Ro));
        $n = 0;
        $su = $sv = $suu = $svv = $suv = 0.0;
        $sd = [0.0, 0.0, 0.0];
        $sud = [0.0, 0.0, 0.0];
        $svd = [0.0, 0.0, 0.0];
        $inner = [];
        for ($y = $y0; $y <= $y1; $y++) {
            $v = ($y + 0.5 - $cy) / $R;
            $qy = min($H - 1, max(0, $y + $dy));
            for ($x = $x0; $x <= $x1; $x++) {
                $u = ($x + 0.5 - $cx) / $R;
                $d = sqrt($u * $u + $v * $v) * $R;
                if ($d >= $Ro) continue;
                $t = imagecolorat($im, $x, $y);
                $s = imagecolorat($im, min($W - 1, max(0, $x + $dx)), $qy);
                if ($d >= $R) {
                    $n++;
                    $su += $u; $sv += $v; $suu += $u * $u; $svv += $v * $v; $suv += $u * $v;
                    for ($c = 0, $sh = 16; $c < 3; $c++, $sh -= 8) {
                        $D = (($t >> $sh) & 255) - (($s >> $sh) & 255);
                        $sd[$c] += $D; $sud[$c] += $u * $D; $svd[$c] += $v * $D;
                    }
                } else {
                    $inner[] = [$x, $y, $u, $v, $d, $t, $s];
                }
            }
        }
        if (!$inner) return;
        $A = [0.0, 0.0, 0.0];
        $B = [0.0, 0.0, 0.0];
        $C = [0.0, 0.0, 0.0];
        $det = $n * ($suu * $svv - $suv * $suv) - $su * ($su * $svv - $suv * $sv) + $sv * ($su * $suv - $suu * $sv);
        for ($c = 0; $c < 3; $c++) {
            if ($n === 0) continue;
            if (abs($det) < 1e-6) { $A[$c] = $sd[$c] / $n; continue; }
            $A[$c] = ($sd[$c] * ($suu * $svv - $suv * $suv) - $su * ($sud[$c] * $svv - $suv * $svd[$c]) + $sv * ($sud[$c] * $suv - $suu * $svd[$c])) / $det;
            $B[$c] = ($n * ($sud[$c] * $svv - $suv * $svd[$c]) - $sd[$c] * ($su * $svv - $suv * $sv) + $sv * ($su * $svd[$c] - $sud[$c] * $sv)) / $det;
            $C[$c] = ($n * ($suu * $svd[$c] - $sud[$c] * $suv) - $su * ($su * $svd[$c] - $sud[$c] * $sv) + $sd[$c] * ($su * $suv - $suu * $sv)) / $det;
        }
        imagealphablending($im, false);
        foreach ($inner as [$x, $y, $u, $v, $d, $t, $s]) {
            $a = min(1.0, ($R - $d) / $F);
            $out = 0;
            for ($c = 0, $sh = 16; $c < 3; $c++, $sh -= 8) {
                $tv = ($t >> $sh) & 255;
                $heal = (($s >> $sh) & 255) + $A[$c] + $B[$c] * $u + $C[$c] * $v;
                $o = (int)floor($tv + $a * ($heal - $tv) + 0.5);
                $out |= ($o < 0 ? 0 : ($o > 255 ? 255 : $o)) << $sh;
            }
            imagesetpixel($im, $x, $y, $out);
        }
    }

    /** A print on a flatbed scan: the photo inside a near-white bed on two or more sides, with a
     *  straight edge. $im is the photo as shown (preview size). Returns the print as 0..1 of the
     *  image {x, y, w, h}, or null when it does not look like one (an ordinary photo, a white
     *  sky, a product on white). A thin dark or light line along an edge (the scanner's lid)
     *  is trimmed off. */
    public static function detectPrint(\GdImage $im): ?array {
        $W = imagesx($im);
        $H = imagesy($im);
        if ($W < 60 || $H < 60) return null;
        $step = 2;
        $bed = [];
        for ($y = 0, $j = 0; $y < $H; $y += $step, $j++) {
            $row = [];
            for ($x = 0; $x < $W; $x += $step) {
                $c = imagecolorat($im, $x, $y);
                $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                $row[] = (($r * 77 + $g * 150 + $b * 29) >> 8) >= 215 && max($r, $g, $b) - min($r, $g, $b) <= 30 ? 1 : 0;
            }
            $bed[$j] = $row;
        }
        $ny = count($bed);
        $nx = count($bed[0]);
        $rowF = static function (int $j, int $c0, int $c1) use ($bed): float {
            $s = 0; for ($i = $c0; $i <= $c1; $i++) $s += $bed[$j][$i];
            return $s / ($c1 - $c0 + 1);
        };
        $colF = static function (int $i, int $r0, int $r1) use ($bed): float {
            $s = 0; for ($j = $r0; $j <= $r1; $j++) $s += $bed[$j][$i];
            return $s / ($r1 - $r0 + 1);
        };
        [$r0, $r1, $c0, $c1] = [0, $ny - 1, 0, $nx - 1];
        for ($it = 0; $it < 3; $it++) {
            $a = 0; while ($a < $ny - 1 && $rowF($a, $c0, $c1) >= 0.97) $a++;
            $b = $ny - 1; while ($b > $a && $rowF($b, $c0, $c1) >= 0.97) $b--;
            [$r0, $r1] = [$a, $b];
            $a = 0; while ($a < $nx - 1 && $colF($a, $r0, $r1) >= 0.97) $a++;
            $b = $nx - 1; while ($b > $a && $colF($b, $r0, $r1) >= 0.97) $b--;
            [$c0, $c1] = [$a, $b];
        }
        $margins = ['l' => $c0 / $nx, 'r' => ($nx - 1 - $c1) / $nx, 't' => $r0 / $ny, 'b' => ($ny - 1 - $r1) / $ny];
        $sides = array_filter($margins, static fn($m) => $m >= 0.015);
        if (count($sides) < 2) return null;
        $area = ($c1 - $c0 + 1) * ($r1 - $r0 + 1) / ($nx * $ny);
        if ($area < 0.08 || $area > 0.95) return null;
        // A straight edge: just inside each bed side, the line is the photo, not more bed.
        $in = 2;
        foreach ($sides as $k => $_m) {
            $f = match ($k) {
                'l' => $colF(min($c1, $c0 + $in), $r0, $r1),
                'r' => $colF(max($c0, $c1 - $in), $r0, $r1),
                't' => $rowF(min($r1, $r0 + $in), $c0, $c1),
                'b' => $rowF(max($r0, $r1 - $in), $c0, $c1),
            };
            if ($f > 0.5) return null;
        }
        // To preview pixels, then trim a scanner line along any edge (a line far darker or lighter
        // than the photo just inside it).
        $X0 = $c0 * $step; $X1 = min($W - 1, $c1 * $step + $step - 1);
        $Y0 = $r0 * $step; $Y1 = min($H - 1, $r1 * $step + $step - 1);
        $lineMean = static function (bool $col, int $k, int $a, int $b) use ($im): float {
            $s = 0; $n = 0;
            for ($t = $a; $t <= $b; $t += 3) {
                $c = $col ? imagecolorat($im, $k, $t) : imagecolorat($im, $t, $k);
                $s += (($c >> 16) & 255) * 0.299 + (($c >> 8) & 255) * 0.587 + ($c & 255) * 0.114; $n++;
            }
            return $n ? $s / $n : 0.0;
        };
        $trim = static function (bool $col, int $edge, int $dir, int $a, int $b, int $max) use ($lineMean): int {
            for ($k = 0; $k < $max; $k++) {
                $ref = 0.0;
                for ($q = 1; $q <= 6; $q++) $ref += $lineMean($col, $edge + $dir * ($k + $q), $a, $b);
                if (abs($lineMean($col, $edge + $dir * $k, $a, $b) - $ref / 6) <= 35) return $k;
            }
            return $max;
        };
        $mx = max(2, (int)round(0.015 * $W));
        $my = max(2, (int)round(0.015 * $H));
        $X0 += $trim(true, $X0, 1, $Y0, $Y1, $mx);
        $X1 -= $trim(true, $X1, -1, $Y0, $Y1, $mx);
        $Y0 += $trim(false, $Y0, 1, $X0, $X1, $my);
        $Y1 -= $trim(false, $Y1, -1, $X0, $X1, $my);
        if ($X1 - $X0 < 20 || $Y1 - $Y0 < 20) return null;
        return ['x' => round($X0 / $W, 6), 'y' => round($Y0 / $H, 6), 'w' => round(($X1 - $X0 + 1) / $W, 6), 'h' => round(($Y1 - $Y0 + 1) / $H, 6)];
    }

    /** After "Replace the original" with a crop: the photo's face boxes (0..1 of the photo as
     *  shown) moved into the new frame; a face the crop cut out is forgotten. The scan that
     *  follows (Db::rescanFaces) matches the faces it finds to these, names and all. */
    private static function cropFaces(string $id, array $c): void {
        $pdo = Db::get();
        $q = $pdo->prepare('SELECT id, x, y, w, h FROM face WHERE image_id = :id');
        $q->execute([':id' => $id]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        $upd = $pdo->prepare('UPDATE face SET x = :x, y = :y, w = :w, h = :h WHERE id = :id');
        $gone = [];
        foreach ($rows as $f) {
            $x = ((float)$f['x'] - $c['x']) / $c['w'];
            $y = ((float)$f['y'] - $c['y']) / $c['h'];
            $w = (float)$f['w'] / $c['w'];
            $h = (float)$f['h'] / $c['h'];
            $mx = $x + $w / 2;
            $my = $y + $h / 2;
            if ($mx < 0 || $mx > 1 || $my < 0 || $my > 1) { $gone[] = (int)$f['id']; continue; }
            $x2 = min(1.0, $x + $w); $y2 = min(1.0, $y + $h);
            $x = max(0.0, $x); $y = max(0.0, $y);
            $upd->execute([':x' => $x, ':y' => $y, ':w' => $x2 - $x, ':h' => $y2 - $y, ':id' => (int)$f['id']]);
        }
        if ($gone) {
            $ph = implode(',', $gone);
            $pdo->exec("DELETE FROM face_reject WHERE face_id IN ($ph)");
            $pdo->exec("DELETE FROM face WHERE id IN ($ph)");
        }
        // Metadata regions not found as faces were kept in the old frame; the file's regions are
        // left out of the cropped photo, so they go too (Embed metadata writes the named faces back).
        $pdo->prepare('UPDATE images SET regions_extra = NULL WHERE id = :id')->execute([':id' => $id]);
    }

    /** The photo's faces as boxes 0..1 of the photo as shown (Find dust leaves them alone). */
    private static function faceBoxes(string $id): array {
        try {
            $q = Db::get()->prepare('SELECT x, y, w, h FROM face WHERE image_id = :id AND ignored = 0');
            $q->execute([':id' => $id]);
            return array_map(static fn($f) => [round((float)$f['x'], 4), round((float)$f['y'], 4), round((float)$f['w'], 4), round((float)$f['h'], 4)],
                $q->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /** Slider values to the numbers the curves use (mirrored by enhKnobs()). */
    private static function knobs(array $p): array {
        $b = $p['brightness'] / 100;
        return [
            'k' => 2 ** (2.5 * $b) - 1,            // brightness: slope of the midtone curve at black is 1+k
            'c' => $p['contrast'] / 100 * 0.8,     // contrast: S-curve strength, monotonic for |c| <= 1
            'T' => $p['warmth'] / 100 * 0.4,       // warmth: log gain, red up / blue down
            'N' => $p['tint'] / 100 * 0.3,         // tint: log gain, green down (magenta) / up (green)
            's' => 1 + $p['saturation'] / 100,     // saturation factor around luma
            'a' => $p['sharpen'] / 100,            // unsharp-mask amount
        ];
    }

    /** White-balance gains, scaled so a mid grey keeps its brightness. */
    private static function gains(float $T, float $N): array {
        $g = [exp($T), exp(-$N), exp(-$T)];
        $n = self::W[0] * $g[0] + self::W[1] * $g[1] + self::W[2] * $g[2];
        return [$g[0] / $n, $g[1] / $n, $g[2] / $n];
    }

    /** Per-channel curves L[ch][0..255] -> 0..255 (float). Mirrored by enhCurves(). */
    public static function curves(array $p): array {
        $q = self::knobs($p);
        $g = self::gains($q['T'], $q['N']);
        $lo = $p['levels'] !== null ? $p['levels']['lo'] : 0.0;
        $hi = $p['levels'] !== null ? $p['levels']['hi'] : 1.0;
        $span = $hi - $lo;
        $k = $q['k'];
        $c = $q['c'];
        $L = [[], [], []];
        for ($ch = 0; $ch < 3; $ch++) {
            for ($v = 0; $v < 256; $v++) {
                $x = ($g[$ch] * $v / 255 - $lo) / $span;
                $x = $x < 0 ? 0.0 : ($x > 1 ? 1.0 : $x);
                if ($k != 0.0) $x = (1 + $k) * $x / (1 + $k * $x);
                if ($c != 0.0) $x = $x + $c * (2 * $x - 1) * $x * (1 - $x);
                $L[$ch][$v] = 255 * $x;
            }
        }
        return $L;
    }

    /** Integer tables: T[c][k][v] (colour, incl. the sharpening's own-pixel term) and U[k][v]
     *  (the blurred pixel's term), both scaled by FP. Mirrored by enhTables(). */
    public static function tables(array $p): array {
        $L = self::curves($p);
        $q = self::knobs($p);
        $s = $q['s'];
        $a = $q['a'];
        $T = [];
        $U = [];
        for ($c = 0; $c < 3; $c++) {
            for ($k = 0; $k < 3; $k++) {
                $m = ($c === $k ? $s : 0.0) + (1 - $s) * self::W[$k] + $a * self::W[$k];
                for ($v = 0; $v < 256; $v++) $T[$c][$k][$v] = (int)floor(self::FP * $m * $L[$k][$v] + 0.5);
            }
        }
        for ($k = 0; $k < 3; $k++) {
            $m = $a * self::W[$k];
            for ($v = 0; $v < 256; $v++) $U[$k][$v] = (int)floor(self::FP * $m * $L[$k][$v] + 0.5);
        }
        return [$T, $U];
    }

    // ---- Pixels ----

    /** Enhance $im in place. $blur (same size as $im, read shifted by $bx,$by) is needed when
     *  sharpen > 0; see blurFor(). */
    public static function apply(\GdImage $im, array $p, ?\GdImage $blur = null, int $bx = 0, int $by = 0): void {
        [$T, $U] = self::tables($p);
        if ($p['sharpen'] <= 0) $blur = null;
        // Pack the three output channels into one integer, 21 bits each, so one sum per pixel
        // does all three: field c = bias + sum_k T[c][k][in_k] - sum_k U[k][blur_k].
        $lowest = 0;
        $highest = 0;
        for ($c = 0; $c < 3; $c++) {
            $min = 0;
            $max = 0;
            for ($k = 0; $k < 3; $k++) {
                $min += min($T[$c][$k]) - ($blur ? max($U[$k]) : 0);
                $max += max($T[$c][$k]) - ($blur ? min($U[$k]) : 0);
            }
            $lowest = min($lowest, $min);
            $highest = max($highest, $max);
        }
        $bias = -$lowest;
        $top = $highest + $bias;
        if ($top >= (1 << 21)) throw new RuntimeException('Enhance settings out of range');
        $sh2 = 1 << 42;
        $sh1 = 1 << 21;
        $all = $sh2 + $sh1 + 1;
        $tp = [[], [], []];
        $up = [[], [], []];
        for ($k = 0; $k < 3; $k++) {
            $base = $k === 0 ? $bias * $all : 0;
            for ($v = 0; $v < 256; $v++) {
                $tp[$k][$v] = $base + $T[0][$k][$v] * $sh2 + $T[1][$k][$v] * $sh1 + $T[2][$k][$v];
                $up[$k][$v] = $U[$k][$v] * $all;
            }
        }
        // field -> clamped 0..255, already shifted into place
        $cr = [];
        $cg = [];
        $cb = [];
        for ($i = 0; $i <= $top; $i++) {
            $v = (int)floor(($i - $bias + self::FP / 2) / self::FP);
            $v = $v < 0 ? 0 : ($v > 255 ? 255 : $v);
            $cr[$i] = $v << 16;
            $cg[$i] = $v << 8;
            $cb[$i] = $v;
        }
        [$t0, $t1, $t2] = $tp;
        $m = 0x1FFFFF;
        $w = imagesx($im);
        $h = imagesy($im);
        imagealphablending($im, false);
        if ($blur === null) {
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $c = imagecolorat($im, $x, $y);
                    $s = $t0[($c >> 16) & 255] + $t1[($c >> 8) & 255] + $t2[$c & 255];
                    imagesetpixel($im, $x, $y, $cr[$s >> 42] | $cg[($s >> 21) & $m] | $cb[$s & $m]);
                }
            }
            return;
        }
        [$u0, $u1, $u2] = $up;
        $bw = imagesx($blur);
        $bh = imagesy($blur);
        $xs = [];
        for ($x = 0; $x < $w; $x++) $xs[$x] = min($bw - 1, max(0, $x - $bx));
        for ($y = 0; $y < $h; $y++) {
            $yy = min($bh - 1, max(0, $y - $by));
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                $d = imagecolorat($blur, $xs[$x], $yy);
                $s = $t0[($c >> 16) & 255] + $t1[($c >> 8) & 255] + $t2[$c & 255]
                   - $u0[($d >> 16) & 255] - $u1[($d >> 8) & 255] - $u2[$d & 255];
                imagesetpixel($im, $x, $y, $cr[$s >> 42] | $cg[($s >> 21) & $m] | $cb[$s & $m]);
            }
        }
    }

    /** The blurred copy the unsharp mask subtracts, at screen scale: GD's 3x3 Gaussian on the
     *  preview-size image, enlarged back to full size. Returns [image, shiftX, shiftY]: GD's
     *  filtered enlargement lands (f-1)/2 pixels up and to the left, so apply() reads it back
     *  shifted by that much. $ratio: the preview's scale (preview / full size) when $im is a crop
     *  of the photo the preview showed whole; by default $im is the whole photo. */
    public static function blurFor(\GdImage $im, ?float $ratio = null): array {
        $w = imagesx($im);
        $h = imagesy($im);
        $ratio ??= min(1.0, self::PREVIEW_MAX / max($w, $h));
        if ($ratio >= 1 / 1.1) {
            $b = imagecreatetruecolor($w, $h);
            imagecopy($b, $im, 0, 0, 0, 0, $w, $h);
            imagefilter($b, IMG_FILTER_GAUSSIAN_BLUR);
            return [$b, 0, 0];
        }
        $small = self::fit($im, max(1, (int)round(max($w, $h) * $ratio)));
        imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        imagesetinterpolation($small, IMG_BELL);
        $b = imagescale($small, $w, $h, IMG_BELL);
        if (!$b) throw new RuntimeException('Not enough memory to sharpen this photo');
        $bx = (int)round(($w / imagesx($small) - 1) / 2);
        $by = (int)round(($h / imagesy($small) - 1) / 2);
        $small = null;
        return [$b, $bx, $by];
    }

    /** Scale to fit $max (longest side), with GD's area-averaging resampler. */
    public static function fit(\GdImage $im, int $max): \GdImage {
        $w = imagesx($im);
        $h = imagesy($im);
        $r = min(1.0, $max / max($w, $h));
        $nw = max(1, (int)round($w * $r));
        $nh = max(1, (int)round($h * $r));
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        return $out;
    }

    /** The image as displayed for EXIF Orientation 1..8 (all eight, mirrored ones too). */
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

    /** Decode a photo for enhancing. Returns [GdImage in stored orientation (opaque truecolour),
     *  EXIF orientation 1..8, whether it carries an EXIF thumbnail]. */
    public static function load(string $path): array {
        $info = @getimagesize($path);
        if (!$info) throw new RuntimeException('This file is not a picture Photo Finder can read.');
        [$w, $h, $type] = $info;
        if ($w * $h > self::MAX_PIXELS) {
            throw new RuntimeException(sprintf('This picture is too large to enhance (%.0f megapixels; the limit is %d).', $w * $h / 1e6, self::MAX_PIXELS / 1e6));
        }
        $im = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_GIF => @imagecreatefromgif($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            IMAGETYPE_BMP => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false,
            default => false,
        };
        if (!$im) {
            throw new RuntimeException('Photo Finder cannot enhance ' . strtoupper(pathinfo($path, PATHINFO_EXTENSION)) . ' files. JPEG, PNG, WebP, GIF and BMP work.');
        }
        if (!imageistruecolor($im)) imagepalettetotruecolor($im);
        if ($type !== IMAGETYPE_JPEG) {
            // Transparent areas become white: the result is a JPEG.
            $bg = imagecreatetruecolor($w, $h);
            imagefilledrectangle($bg, 0, 0, $w - 1, $h - 1, 0xFFFFFF);
            imagealphablending($bg, true);
            imagecopy($bg, $im, 0, 0, 0, 0, $w, $h);
            $im = null;
            $im = $bg;
        }
        $orient = 1;
        $thumb = false;
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $e = @exif_read_data($path, null, true);
            if (is_array($e)) {
                $o = (int)($e['IFD0']['Orientation'] ?? 1);
                $orient = $o >= 1 && $o <= 8 ? $o : 1;
                $thumb = isset($e['THUMBNAIL']) || isset($e['COMPUTED']['Thumbnail.FileType']);
            }
        }
        return [$im, $orient, $thumb];
    }

    private static function encode(\GdImage $im, int $quality): string {
        ob_start();
        imagejpeg($im, null, $quality);
        $bytes = (string)ob_get_clean();
        if ($bytes === '') throw new RuntimeException('JPEG encoding failed');
        return $bytes;
    }

    // ---- Auto ----

    /** Auto settings from a small copy of the photo (any orientation). */
    public static function auto(\GdImage $s): array {
        $w = imagesx($s);
        $h = imagesy($s);
        $px = [];
        $gw = [0.0, 0.0, 0.0];
        $gwn = 0;
        $sh = [0.0, 0.0, 0.0];
        $shn = 0;
        $lh = array_fill(0, 256, 0);       // luma of unclipped pixels
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($s, $x, $y) & 0xFFFFFF;
                $px[] = $c;
                $r = $c >> 16;
                $g = ($c >> 8) & 255;
                $b = $c & 255;
                if (max($r, $g, $b) >= 250) continue;        // clipped: says nothing about the light
                $l = ($r * 77 + $g * 150 + $b * 29) >> 8;
                $lh[$l]++;
                if ($l >= 20 && $l <= 235) { $gw[0] += $r; $gw[1] += $g; $gw[2] += $b; $gwn++; }
                if ($l >= 10 && $l <= 60) { $sh[0] += $r; $sh[1] += $g; $sh[2] += $b; $shn++; }
            }
        }
        $n = count($px);

        // White balance: the colour of the light, estimated three ways: the shadows (luma 10-60),
        // grey world (the midtones) and white patch (the brightest unclipped 2%). A colour cast
        // from the light tints all three; a colourful scene does not: a sunset's silhouettes are
        // not orange, a blue sky has no shadows, a red wall is not the brightest thing. So only a
        // correction all three agree on is used, the smallest of the three, damped and clamped.
        // No shadows to check against (high-key, sky, snow): no correction.
        $toTN = static function (array $e): array {
            $e = array_map(static fn($v) => log(max(1.0, $v)), $e);
            return [($e[2] - $e[0]) / 2, $e[1] - ($e[0] + $e[2]) / 2];
        };
        $T = 0.0;
        $N = 0.0;
        $unclipped = array_sum($lh);
        if ($gwn > $n * 0.05 && $shn > $n * 0.02 && $unclipped > 0) {
            [$Ts, $Ns] = $toTN([$sh[0] / $shn, $sh[1] / $shn, $sh[2] / $shn]);
            [$Tg, $Ng] = $toTN([$gw[0] / $gwn, $gw[1] / $gwn, $gw[2] / $gwn]);
            $want = max(1, (int)ceil($unclipped * 0.02));
            $acc = 0;
            $lt = 255;
            for (; $lt > 0; $lt--) { $acc += $lh[$lt]; if ($acc >= $want) break; }
            $wp = [0.0, 0.0, 0.0];
            $wpn = 0;
            foreach ($px as $c) {
                $r = $c >> 16; $g = ($c >> 8) & 255; $b = $c & 255;
                if (max($r, $g, $b) >= 250 || (($r * 77 + $g * 150 + $b * 29) >> 8) < $lt) continue;
                $wp[0] += $r; $wp[1] += $g; $wp[2] += $b; $wpn++;
            }
            [$Tw, $Nw] = $wpn ? $toTN([$wp[0] / $wpn, $wp[1] / $wpn, $wp[2] / $wpn]) : [0.0, 0.0];
            $agree = static function (float ...$v): float {
                foreach ($v as $x) if ($x * $v[0] <= 0) return 0.0;
                usort($v, static fn($a, $b) => abs($a) <=> abs($b));
                return $v[0];
            };
            $T = $agree($Tg, $Tw, $Ts) * 0.8;
            $N = $agree($Ng, $Nw, $Ns) * 0.8;
        }
        $T = abs($T) < 0.02 ? 0.0 : max(-0.25, min(0.25, $T));
        $N = abs($N) < 0.015 ? 0.0 : max(-0.12, min(0.12, $N));
        $p = self::neutral();
        $p['warmth'] = (int)round($T / 0.4 * 100);
        $p['tint'] = (int)round($N / 0.3 * 100);

        // Levels: per-channel 0.5% / 99.5% points of the white-balanced photo. One black and
        // one white point for all three channels (darkest and brightest of the three), so the
        // stretch adds contrast without shifting colours; colour is the white balance's job.
        $q = self::knobs($p);
        $g = self::gains($q['T'], $q['N']);
        $hist = [array_fill(0, 1024, 0), array_fill(0, 1024, 0), array_fill(0, 1024, 0)];
        foreach ($px as $c) {
            $hist[0][min(1023, (int)($g[0] * ($c >> 16) / 255 * 1023 + 0.5))]++;
            $hist[1][min(1023, (int)($g[1] * (($c >> 8) & 255) / 255 * 1023 + 0.5))]++;
            $hist[2][min(1023, (int)($g[2] * ($c & 255) / 255 * 1023 + 0.5))]++;
        }
        $pct = static function (array $hs, float $f): float {
            $need = array_sum($hs) * $f;
            $acc = 0;
            foreach ($hs as $i => $cnt) { $acc += $cnt; if ($acc >= $need) return $i / 1023; }
            return 1.0;
        };
        $lo = min($pct($hist[0], 0.005), $pct($hist[1], 0.005), $pct($hist[2], 0.005));
        $hi = max($pct($hist[0], 0.995), $pct($hist[1], 0.995), $pct($hist[2], 0.995));
        $lo = min($lo, 0.10);                    // never crush more than this
        $hi = max($hi, 0.6);
        if ($hi - $lo < 0.5) $hi = min(1.0, $lo + 0.5);   // stretch at most 2x
        if ($lo > 0.004 || $hi < 0.996) $p['levels'] = ['lo' => round($lo, 4), 'hi' => round($hi, 4)];

        // Brightness: move the median towards a normal exposure, part of the way.
        $L = self::curves($p);
        $lum = [];
        $chroma = 0.0;
        foreach ($px as $c) {
            $r = $L[0][$c >> 16]; $gg = $L[1][($c >> 8) & 255]; $b = $L[2][$c & 255];
            $lum[] = (0.299 * $r + 0.587 * $gg + 0.114 * $b) / 255;
            $chroma += (max($r, $gg, $b) - min($r, $gg, $b)) / 255;
        }
        sort($lum);
        $med = $lum[intdiv($n, 2)];
        $p995 = $lum[min($n - 1, (int)($n * 0.995))];
        $dark = 0;
        foreach ($lum as $v) { if ($v >= 0.1) break; $dark++; }
        $dark /= $n;
        $k = 0.0;
        if ($med < 0.30) {
            $m = max($med, 0.02);
            $t = $m + (0.42 - $m) * 0.75;
            $k = ($t - $m) / ($m * (1 - $t));
            if ($p995 > 0.85 && $dark > 0.5) $k = min($k, 2.0);   // night or low-key: brighten gently
            $k = min($k, 4.0);
        } elseif ($med > 0.62) {
            $t = $med - ($med - 0.55) * 0.6;
            $k = max(-0.4, ($t - $med) / ($med * (1 - $t)));
        }
        $p['brightness'] = (int)round(max(-100, min(100, log(1 + $k, 2) / 2.5 * 100)));

        // Contrast: a gentle S-curve for flat photos (small spread of brightness).
        $kk = self::knobs($p)['k'];
        $sum = 0.0;
        $sq = 0.0;
        foreach ($lum as $v) { $v = (1 + $kk) * $v / (1 + $kk * $v); $sum += $v; $sq += $v * $v; }
        $sd = sqrt(max(0.0, $sq / $n - ($sum / $n) ** 2));
        $p['contrast'] = $dark > 0.5 ? 0 : ($sd < 0.16 ? 20 : ($sd < 0.20 ? 10 : 0));

        // Saturation: a small lift, less for photos that are already colourful, none for B&W.
        $chroma /= $n;
        $p['saturation'] = $chroma < 0.04 ? 0 : ($chroma > 0.30 ? 4 : 10);

        // Sharpening: mild; milder where brightening has lifted dark, noisy areas.
        $p['sharpen'] = $kk > 0.9 ? 15 : 30;
        return self::sanitize($p);
    }

    // ---- Colour profiles (for the preview only; the saved file copies the original's) ----

    /** The original JPEG's ICC_PROFILE APP2 segments, verbatim ('' if none). */
    private static function iccSegments(string $path): string {
        $fh = @fopen($path, 'rb');
        if (!$fh) return '';
        $out = '';
        try {
            if (fread($fh, 2) !== "\xFF\xD8") return '';
            while (!feof($fh)) {
                $hdr = fread($fh, 4);
                if (strlen($hdr) < 4 || $hdr[0] !== "\xFF") break;
                $marker = ord($hdr[1]);
                if ($marker === 0xDA || $marker === 0xD9) break;   // image data starts
                $len = unpack('n', substr($hdr, 2, 2))[1];
                if ($len < 2) break;
                if ($marker === 0xE2) {
                    $body = (string)fread($fh, $len - 2);
                    if (str_starts_with($body, "ICC_PROFILE\0")) $out .= $hdr . $body;
                } else {
                    fseek($fh, $len - 2, SEEK_CUR);
                }
            }
        } finally {
            fclose($fh);
        }
        return $out;
    }

    /** 'srgb' (or no profile), 'p3' (Display P3 / DCI-P3, wide-gamut phones) or 'other'. The
     *  profile's name is ASCII ('desc') or UTF-16BE ('mluc'), so both spellings are checked. */
    private static function iccKind(string $segments): string {
        if ($segments === '') return 'srgb';
        $has = static fn(string $s): bool => str_contains($segments, $s)
            || str_contains($segments, implode('', array_map(static fn($ch) => "\0" . $ch, str_split($s))));
        if ($has('P3')) return 'p3';
        if ($has('sRGB')) return 'srgb';
        return 'other';
    }

    /** Split a JPEG into [APPn/COM segments after SOI, everything from the first other marker]. */
    private static function jpegSplit(string $jpg): array {
        if (!str_starts_with($jpg, "\xFF\xD8")) throw new RuntimeException('Not a JPEG');
        $pos = 2;
        $len = strlen($jpg);
        while ($pos + 4 <= $len && $jpg[$pos] === "\xFF") {
            $marker = ord($jpg[$pos + 1]);
            if ($marker === 0xFF) { $pos++; continue; }                       // fill byte
            if (!(($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE)) break;
            $pos += 2 + unpack('n', substr($jpg, $pos + 2, 2))[1];
        }
        return [substr($jpg, 2, $pos - 2), substr($jpg, $pos)];
    }

    // ---- Opening the enhance view ----

    /** What the enhance view needs: the photo at preview size (displayed orientation, with the
     *  original's colour profile so it looks the same as in the lightbox) and the Auto settings. */
    public static function open(array $row): array {
        $t0 = microtime(true);
        $path = (string)$row['path'];
        [$im, $orient] = self::load($path);
        $w = imagesx($im);
        $h = imagesy($im);
        $base = self::fit($im, self::PREVIEW_MAX);
        $im = null;
        $base = self::orient($base, $orient);
        // A scanned print on a white bed: Auto crops to it and measures the colour on it alone
        // (the bed would read as a white point and a cast).
        $print = self::detectPrint($base);
        $region = $base;
        if ($print !== null) {
            $bw = imagesx($base);
            $bh = imagesy($base);
            $region = imagecrop($base, ['x' => (int)round($print['x'] * $bw), 'y' => (int)round($print['y'] * $bh),
                'width' => max(1, (int)round($print['w'] * $bw)), 'height' => max(1, (int)round($print['h'] * $bh))]) ?: $base;
        }
        $sample = self::fit($region, self::STATS_MAX);
        $region = null;
        $auto = self::auto($sample);
        if ($print !== null) $auto['crop'] = $print;
        $sample = null;
        // The preview is lossless (PNG) for an sRGB photo: a JPEG's ringing and colour blur around a
        // dark speck spread it over a 16-pixel block, which Remove spots would then seem to leave
        // behind (the save, made from the photo itself, has none). A wide-gamut photo's preview
        // is a JPEG carrying its colour profile.
        $icc = self::iccSegments($path);
        $kind = self::iccKind($icc);
        if ($kind === 'srgb') {
            ob_start();
            imagepng($base, null, 1);
            $src = 'data:image/png;base64,' . base64_encode((string)ob_get_clean());
        } else {
            [$head, $rest] = self::jpegSplit(self::encode($base, 90));
            $src = 'data:image/jpeg;base64,' . base64_encode("\xFF\xD8" . $head . $icc . $rest);
        }
        $rotated = $orient >= 5;
        return [
            'ok' => true,
            'id' => (string)$row['id'],
            'name' => basename($path),
            'width' => $rotated ? $h : $w,
            'height' => $rotated ? $w : $h,
            'preview' => [
                'width' => imagesx($base),
                'height' => imagesy($base),
                'color' => $kind,
                'src' => $src,
            ],
            'auto' => $auto,
            'neutral' => self::neutral(),
            'print' => $print,
            'faces' => self::faceBoxes((string)$row['id']),
            'can_replace' => self::canReplace($path),
            'copy_name' => basename(self::copyPath($path)),
            'seconds' => round(microtime(true) - $t0, 2),
        ];
    }

    /** Replacing writes the new pixels under the original's name in its own format: JPEG photos
     *  as JPEG, PNG ones (scans) as PNG, so the photo keeps its name, its place in the index and
     *  its kept original. */
    public static function canReplace(string $path): bool {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'], true);
    }

    public static function isPng(string $path): bool {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'png';
    }

    /** "Originals\<name> (enhanced).jpg" (the photo's Originals folder), or (enhanced 2),
     *  (enhanced 3)... Never an existing file. Enhancing a copy again counts on from it rather
     *  than nesting the suffix. */
    public static function copyPath(string $path): string {
        $stem = (string)preg_replace('/ \(enhanced(?: \d+)?\)$/i', '', pathinfo($path, PATHINFO_FILENAME));
        return pf_free_version_path(pf_originals_dir($path), $stem, 'enhanced', 'jpg');
    }

    // ---- Saving ----

    private static function exiftool(): ?string {
        $t = Exif::toolPath() ?? Exporter::autoDetect();
        return ($t !== null && is_file($t)) ? $t : null;
    }

    /** Write the enhanced photo, as a copy in the photo's Originals folder or in its place (the
     *  original is kept in the Originals folder). Spots are healed and the crop cut first, then
     *  the colour. Metadata is copied from the original with ExifTool, and the index and
     *  thumbnail are updated. The caller has checked the path against the roots. */
    public static function save(array $row, array $params, string $mode): array {
        $t0 = microtime(true);
        $times = [];
        $lap = static function (string $name) use (&$times, &$t0): void {
            $now = microtime(true);
            $times[$name] = round($now - $t0, 2);
            $t0 = $now;
        };
        $start = $t0;
        $path = (string)$row['path'];
        if (!is_file($path)) throw new RuntimeException('The photo is no longer on disk.');
        $p = self::sanitize($params);
        if (self::isNeutral($p)) throw new RuntimeException('Nothing to save: no changes are set.');
        $size = pf_image_size($path) ?? [(int)($row['width'] ?? 0), (int)($row['height'] ?? 0)];
        if ($mode === 'replace' && !self::canReplace($path)) {
            throw new RuntimeException('Replacing works for JPEG and PNG photos only. Save as a copy instead.');
        }
        $tool = self::exiftool();
        if ($tool === null) {
            throw new RuntimeException('ExifTool is needed to keep the photo\'s date, place and description. Set its path in Settings.');
        }
        // Replacing a PNG (a scan) writes a PNG, so the photo keeps its name; everything else is JPEG.
        $png = $mode === 'replace' && self::isPng($path);
        $tmp = PF_DATA . '/enhance-tmp';
        if (!is_dir($tmp) && !@mkdir($tmp, 0777, true) && !is_dir($tmp)) throw new RuntimeException('Cannot create ' . $tmp);
        $tag = bin2hex(random_bytes(6));
        $carrier = "{$tmp}/{$tag}-meta.jpg";
        $argFile = "{$tmp}/{$tag}-args.txt";
        $exifThumb = "{$tmp}/{$tag}-exifthumb.jpg";
        $out = "{$tmp}/{$tag}." . ($png ? 'png' : 'jpg');

        [$im, $orient, $hasThumb] = self::load($path);
        $lap('load');
        // The preview showed the whole photo at this scale; the sharpening keeps to it.
        $ratio = min(1.0, self::PREVIEW_MAX / max(imagesx($im), imagesy($im)));
        if ($p['spots']) {
            self::healAll($im, $p['spots'], $orient);
            $lap('spots');
        }
        $colour = !self::colourNeutral($p);
        // The sharpening's blur is made from the whole photo, as the preview's is, so a crop's
        // edge is sharpened against what lies beyond it; apply() reads it shifted by the crop.
        [$blur, $bx, $by] = $colour && $p['sharpen'] > 0 ? self::blurFor($im, $ratio) : [null, 0, 0];
        if ($blur) $lap('blur');
        if ($p['crop'] !== null) {
            $rect = self::cropRect(imagesx($im), imagesy($im), $p['crop'], $orient);
            $c = imagecrop($im, $rect);
            if (!$c) throw new RuntimeException('Could not crop the photo.');
            $im = $c;
            $c = null;
            $bx -= $rect['x'];
            $by -= $rect['y'];
            $lap('crop');
        }
        $newSize = $orient >= 5 ? [imagesy($im), imagesx($im)] : [imagesx($im), imagesy($im)];

        // ExifTool copies the original's metadata (-TagsFromFile -all:all, plus the "unsafe" EXIF
        // tags, the colour profile and the IPTC character set, without which non-ASCII IPTC text
        // is cut short). For a JPEG it writes onto a tiny stand-in JPEG while the pixels are
        // processed; its metadata segments then go in front of the new image data, so the ~2 s
        // ExifTool takes costs nothing. A PNG is written first and ExifTool then fills it in.
        // The EXIF thumbnail is replaced by one of the new pixels. The HDR gain-map and
        // motion-photo descriptions are left out: that extra data is not in the new file. A
        // cropped photo's face regions describe the old frame: left out too (People finds the
        // faces again; Embed metadata writes the named ones back). Nothing is written if the
        // copy fails: a photo without its date and place is worse.
        $args = ['-n', '-TagsFromFile', pf_norm_path($path), '-all:all', '-unsafe', '-ICC_Profile', '-IPTC:CodedCharacterSet',
                 '--XMP-hdrgm:all', '--XMP-GContainer:all', '--XMP-GCamera:all', '--ThumbnailImage', '--PreviewImage'];
        if ($p['crop'] !== null) {
            array_push($args, '--XMP-mwg-rs:all', '--XMP-MP:all', '--XMP-iptcExt:ImageRegion',
                '-ExifIFD:ExifImageWidth=' . imagesx($im), '-ExifIFD:ExifImageHeight=' . imagesy($im));
        }
        if ($hasThumb && !$png) {
            $th = self::fit($im, 160);
            if ($colour) {
                [$tb] = self::blurFor($th);
                self::apply($th, $p, $tb);
            }
            imagejpeg($th, $exifThumb, 85);
            $args[] = '-ThumbnailImage<=' . $exifThumb;
        }
        $runColour = function () use (&$im, &$blur, $p, $colour, $bx, $by, $lap): void {
            if (!$colour) return;
            self::apply($im, $p, $blur, $bx, $by);
            $blur = null;
            $lap('pixels');
        };
        try {
            if ($png) {
                $runColour();
                imagesavealpha($im, false);
                if (!imagepng($im, $out, 6)) throw new RuntimeException('Could not write ' . $out);
                $lap('encode');
                array_push($args, '-m', '-overwrite_original', pf_norm_path($out));
                file_put_contents($argFile, implode("\n", $args) . "\n");
                [, $stdout, $stderr] = pf_run_cmd([$tool, '-charset', 'filename=UTF8', '-@', $argFile]);
                $lap('metadata');
                if (!preg_match('/\b1 image files? (updated|unchanged)/i', (string)$stdout)) {
                    @unlink($out);
                    throw new RuntimeException('Could not copy the photo\'s metadata: ' . trim((string)($stderr !== '' ? $stderr : $stdout)));
                }
            } else {
                imagejpeg(imagecreatetruecolor(8, 8), $carrier, 50);
                array_push($args, '-m', '-overwrite_original', $carrier);
                file_put_contents($argFile, implode("\n", $args) . "\n");
                $proc = proc_open([$tool, '-charset', 'filename=UTF8', '-@', $argFile],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
                if (!is_resource($proc)) throw new RuntimeException('Could not start ExifTool');
                fclose($pipes[0]);
                $runColour();
                $jpg = self::encode($im, self::QUALITY);
                $lap('encode');
                $stdout = (string)stream_get_contents($pipes[1]);
                $stderr = (string)stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                $proc = null;
                $lap('metadata_wait');
                if (!preg_match('/\b1 image files? (updated|unchanged)/i', $stdout)) {
                    throw new RuntimeException('Could not copy the photo\'s metadata: ' . trim($stderr !== '' ? $stderr : $stdout));
                }
                [$meta] = self::jpegSplit((string)file_get_contents($carrier));
                [, $data] = self::jpegSplit($jpg);
                if (file_put_contents($out, "\xFF\xD8" . $meta . $data) === false) throw new RuntimeException('Could not write ' . $out);
            }
        } finally {
            if (isset($proc) && is_resource($proc)) {
                @fclose($pipes[1]);
                @fclose($pipes[2]);
                proc_close($proc);
            }
            @unlink($carrier);
            @unlink($argFile);
            @unlink($exifThumb);
        }

        $kept = null;
        $pdo = Db::get();
        if ($mode === 'replace') {
            // The original is kept in the photo's Originals folder under its own name (Clean up's
            // "Versions & originals" deletes them in bulk when the user chooses).
            $keptPath = pf_kept_original_path($path);
            if (!@rename($path, $keptPath)) {
                @unlink($out);
                throw new RuntimeException('Could not rename the original to keep it (is it open in another program?). Nothing was changed.');
            }
            if (!self::moveInto($out, $path)) {
                @rename($keptPath, $path);
                throw new RuntimeException('Could not put the enhanced photo in the original\'s place. Nothing was changed.');
            }
            $keptId = self::indexCopy($row, $keptPath);
            Db::setGalleryHidden($keptId);   // listed in Clean up's "Versions & originals", not the gallery
            Thumb::ensureThumb($keptId, $keptPath);
            $kept = self::rowForPage($keptId);
            $id = (string)$row['id'];
            clearstatcache(true, $path);
            Db::upsertPending($id, $path, (int)filesize($path), (int)filemtime($path));
            Db::touchUpdated($id);
            if ($p['crop'] !== null) {
                self::cropFaces($id, $p['crop']);
                // Its face regions were left out of the file: Embed metadata writes them again.
                $pdo->prepare('UPDATE images SET exported_at = NULL WHERE id = :id')->execute([':id' => $id]);
            }
            Db::rescanFaces($id);
            Db::setReplacedWith($id, 'enhanced');
            $pdo->prepare('UPDATE images SET width = :w, height = :h, analyzed_at = NULL WHERE id = :id')
                ->execute([':w' => $newSize[0], ':h' => $newSize[1], ':id' => $id]);
            $dest = $path;
        } else {
            $dest = self::copyPath($path);
            if (!self::moveInto($out, $dest)) {
                @unlink($out);
                throw new RuntimeException('Could not write ' . $dest);
            }
            $id = self::indexCopy($row, $dest);
            if ($p['crop'] !== null) {
                $pdo->prepare('UPDATE images SET width = :w, height = :h WHERE id = :id')
                    ->execute([':w' => $newSize[0], ':h' => $newSize[1], ':id' => $id]);
            }
        }
        Fixes::add($id, Fixes::forEnhance($p, $size, $newSize));
        $lap('write_index');
        self::writeGridThumb($id, $im, $orient);
        $im = null;
        $lap('thumbnail');
        $times['total'] = round(microtime(true) - $start, 2);
        return [
            'ok' => true,
            'mode' => $mode,
            'name' => basename($dest),
            'image' => self::rowForPage($id),
            'kept' => $kept,
            'seconds' => $times,
            'stats' => Db::stats(),
        ];
    }

    private static function moveInto(string $from, string $to): bool {
        if (@rename($from, $to)) return true;
        if (@copy($from, $to)) { @unlink($from); return true; }
        return false;
    }

    /** Index the copy the way a scan would, carrying over the original's description, tags,
     *  people, text, date and place so no AI call is needed. Returns the new id.
     *  (Also used by Deblur for its "(deblurred)" / "(restored)" copies.) */
    public static function indexCopy(array $orig, string $dest): string {
        $id = pf_path_id($dest);
        clearstatcache(true, $dest);
        Db::upsertPending($id, $dest, (int)filesize($dest), (int)filemtime($dest));
        $pdo = Db::get();
        $pdo->beginTransaction();
        try {
            $now = time();
            // Embedded metadata came along with the copy, so it is as current as the original's.
            $pdo->prepare(
                "UPDATE images SET (width, height, taken_at, description, tags, text_in_image, faces, indexed_at,
                        status, error, description_manual, lat, lon, gps_alt, described_by, redescribe,
                        fixes, exported_at, export_error) =
                   (SELECT width, height, taken_at, description, tags, text_in_image, faces, :now,
                        CASE WHEN status = 'ok' THEN 'ok' ELSE 'pending' END, NULL, description_manual,
                        lat, lon, gps_alt, described_by, 0, fixes,
                        CASE WHEN status = 'ok' AND exported_at IS NOT NULL AND exported_at >= indexed_at THEN :now2 ELSE NULL END,
                        NULL
                    FROM images WHERE id = :orig)
                 WHERE id = :id"
            )->execute([':now' => $now, ':now2' => $now, ':orig' => (string)$orig['id'], ':id' => $id]);
            $pdo->prepare('DELETE FROM images_fts WHERE id = :id')->execute([':id' => $id]);
            $pdo->prepare(
                "INSERT INTO images_fts (id, description, tags, text_in_image, faces, filename)
                 SELECT id, COALESCE(description,''), COALESCE(tags,''), COALESCE(text_in_image,''), COALESCE(faces,''), :fn
                 FROM images WHERE id = :id AND status = 'ok'"
            )->execute([':id' => $id, ':fn' => Db::filenameTokens($dest)]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** The grid thumbnail, as Thumb::ensureThumb makes it, from the enhanced pixels. */
    private static function writeGridThumb(string $id, \GdImage $im, int $orient): void {
        if (!is_dir(PF_THUMBS)) @mkdir(PF_THUMBS, 0777, true);
        $t = self::orient(self::fit($im, 280), $orient);
        imagejpeg($t, PF_THUMBS . '/' . $id . '.jpg', 80);
    }

    /** The row the page's grid and lightbox use, plus v (file time) to refresh cached images. */
    public static function rowForPage(string $id): array {
        $r = Db::getById($id) ?? [];
        $r['sort_date'] = ($r['taken_at'] ?? '') !== '' ? $r['taken_at'] : (($r['folder_year'] ?? '') !== '' ? $r['folder_year'] : null);
        $r['v'] = (int)($r['mtime'] ?? time());
        return $r;
    }
}
