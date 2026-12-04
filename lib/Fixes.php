<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';

/**
 * What was done to a photo: every fix that made its pixels, oldest first, kept in images.fixes as
 * JSON. The gallery marks a fixed photo with it, the photo view lists it, and Show filters by it.
 *
 * An entry ("fix"):
 *   at        when (Unix time)
 *   what      the fix in words: "Blur removed", "Enlarged 4×", "Colour corrected", "Enhanced",
 *             "Blur removed by cloud AI, colour corrected" (a batch's "All fixes")
 *   where     "on this PC", "by cloud AI", "on this PC, then by cloud AI", or "" when `what` says it
 *   detail    the settings in words, when there were any: "brightness +6, warmth −4, levels"
 *             ("colour: ..." for an All fixes version)
 *   via       the tool: "Fix blur", "Enlarge", "Enhance", "Batch", or "" (not recorded)
 *   pick      "auto" (the AI's pick, used automatically by its batch), "ai" (the AI's pick, chosen in
 *             the review), or ""
 *   steps     what kinds of change, for Show's filters: blur, colour, enlarge, cloud, smaller
 *   from, to  the photo's size before and after, [w, h] upright
 *   settings  Enhance or colour-correction settings (Enhance::sanitize), when there were any
 *   note      for photos fixed before this was recorded (backfill): what is not known
 *
 * A photo's saved versions and kept originals carry the fixes their pixels have: a version, the
 * photo's fixes plus its own (Enhance::indexCopy copies the row, then add()); a kept original,
 * the photo's fixes before it was replaced. Restore the original gives the photo back the kept
 * original's (normally none).
 */
final class Fixes {
    public const STEPS = ['blur', 'colour', 'enlarge', 'cloud', 'smaller'];

    /** A photo's fixes, from its images.fixes value. */
    public static function decode(mixed $json): array {
        if (is_array($json)) return $json;
        $l = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        return is_array($l) ? array_values(array_filter($l, 'is_array')) : [];
    }

    /** Add fix $fix to photo $id's list. */
    public static function add(string $id, array $fix): void {
        $pdo = Db::get();
        $q = $pdo->prepare('SELECT fixes FROM images WHERE id = :id');
        $q->execute([':id' => $id]);
        $cur = $q->fetchColumn();
        $q->closeCursor();
        if ($cur === false) return;
        $list = self::decode($cur);
        $list[] = $fix;
        $pdo->prepare('UPDATE images SET fixes = :f WHERE id = :id')
            ->execute([':f' => json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':id' => $id]);
    }

    /** Set photo $id's list outright (Restore the original). */
    public static function set(string $id, array $list): void {
        Db::get()->prepare('UPDATE images SET fixes = :f WHERE id = :id')
            ->execute([':f' => $list ? json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, ':id' => $id]);
    }

    /** A Fix blur / Enlarge / batch version of kind $kind (Deblur::KINDS), from its job record $job,
     *  that took the photo from size $from to $to. */
    public static function forKind(string $kind, array $job, array $from, array $to, array $how = []): array {
        $batch = isset($job['batch']);
        $engine = (string)($job['batch_engine'] ?? '');
        $scale = self::scale($from, $to);
        $enl = 'Enlarged' . ($scale >= 1.5 ? ' ' . $scale . '×' : '');
        [$what, $where, $steps] = match ($kind) {
            'local'                   => ['Blur removed', 'on this PC', ['blur']],
            'cloud'                   => ['Blur removed', 'by cloud AI', ['blur', 'cloud']],
            'chain'                   => ['Blur removed', 'on this PC, then by cloud AI', ['blur', 'cloud']],
            'up_local', 'up_local_2x' => [$enl, 'on this PC', ['enlarge']],
            'up_cloud'                => [$enl, 'by cloud AI', ['enlarge', 'cloud']],
            'color'                   => ['Colour corrected', 'on this PC', ['colour']],
            // fal.ai services (1.0.37): SeedVR2 also enlarges small photos; Topaz Recover keeps the size.
            'seedvr'                  => ['Blur removed' . ($scale >= 1.5 ? ', enlarged ' . $scale . '×' : ''), 'by cloud AI (SeedVR2, fal.ai)',
                                          $scale >= 1.5 ? ['blur', 'enlarge', 'cloud'] : ['blur', 'cloud']],
            'topaz'                   => ['Blur removed', 'by cloud AI (Topaz Recover, fal.ai)', ['blur', 'cloud']],
            default                  => self::allFixes((string)($job['label'] ?? ''), $engine, (array)($job['batch_steps'] ?? [])),
        };
        if (($job['size'] ?? '') === '4K' && str_contains($where, 'cloud AI')) $where .= ' at 4K';
        $set = is_array($job['settings'] ?? null) && ($kind === 'color' || str_starts_with($kind, 'fixed')) ? $job['settings'] : null;
        $t = $set ? self::settingsText($set) : '';
        $detail = $t === '' ? '' : ($kind === 'color' ? $t : 'colour: ' . $t);
        return array_merge(self::entry($what, $where, $batch ? 'Batch' : (str_starts_with($kind, 'up_') ? 'Enlarge' : 'Fix blur'), $steps, $from, $to, $set, $detail), $how);
    }

    /** An Enhance with settings $p (Enhance::sanitize). */
    public static function forEnhance(array $p, array $from, array $to): array {
        $crop = ($p['crop'] ?? null) !== null;
        $spots = count($p['spots'] ?? []);
        $colour = class_exists('Enhance') ? !Enhance::colourNeutral($p) : true;
        $what = $colour ? 'Enhanced' : ($crop && $spots ? 'Cropped, spots removed' : ($crop ? 'Cropped' : 'Spots removed'));
        // The record keeps how many spots, not each one.
        $set = $p;
        if (array_key_exists('spots', $set)) $set['spots'] = $spots;
        $f = self::entry($what, '', 'Enhance', $colour ? ['colour'] : [], $from, $to, $set, self::settingsText($p));
        // Fewer pixels because the user cropped is not a fix that lost detail ("now smaller than
        // the original" finds those): Enhance changes the size only by cropping.
        if ($crop) $f['steps'] = array_values(array_diff($f['steps'], ['smaller']));
        return $f;
    }

    private static function entry(string $what, string $where, string $via, array $steps, array $from, array $to, ?array $set, string $detail = ''): array {
        $from = self::size($from);
        $to = self::size($to);
        if ($from && $to && $to[0] * $to[1] < $from[0] * $from[1]) $steps[] = 'smaller';
        if ($from && $to && $to[0] * $to[1] > $from[0] * $from[1] * 1.5 && !in_array('enlarge', $steps, true)) $steps[] = 'enlarge';
        $f = ['at' => time(), 'what' => $what, 'where' => $where, 'via' => $via, 'pick' => '', 'steps' => array_values(array_unique($steps)),
              'from' => $from, 'to' => $to];
        if ($detail !== '') $f['detail'] = $detail;
        if ($set) $f['settings'] = $set;
        if (defined('PF_VERSION')) $f['app'] = PF_VERSION;
        return $f;
    }

    /** A batch's "All fixes" version, from its label ("Batch: All fixes: blur removed, colour
     *  corrected, enlarged 4×", Deblur::batchOne). */
    private static function allFixes(string $label, string $engine, array $batchSteps): array {
        $parts = trim((string)preg_replace('/^(Batch:\s*)?(All fixes:\s*)?/i', '', $label));
        $steps = [];
        if ($parts !== '' && strcasecmp($parts, 'All fixes') !== 0) {
            if (stripos($parts, 'blur') !== false) $steps[] = 'blur';
            if (stripos($parts, 'colour') !== false) $steps[] = 'colour';
            if (stripos($parts, 'enlarged') !== false) $steps[] = 'enlarge';
            if (stripos($parts, 'cloud AI') !== false) $steps[] = 'cloud';
            return [ucfirst($parts), stripos($parts, 'cloud AI') === false && !in_array($engine, ['cloud', 'chain', 'quick'], true) ? 'on this PC' : '', $steps];
        }
        // Which of the batch's fixes it holds is not recorded: the batch's own steps.
        foreach ($batchSteps as $s) $steps[] = ['deblur' => 'blur', 'color' => 'colour', 'enlarge' => 'enlarge'][$s] ?? null;
        if ($engine === 'cloud' || $engine === 'chain' || ($engine === 'quick' && in_array('deblur', $batchSteps, true))) $steps[] = 'cloud';
        return ['All fixes of its batch', '', array_values(array_filter($steps))];
    }

    /** Enhance settings in words, as its sliders name them: "brightness +12, warmth −5, levels". */
    public static function settingsText(array $p): string {
        $out = [];
        if (($p['crop'] ?? null) !== null) $out[] = 'cropped';
        $n = is_array($p['spots'] ?? null) ? count($p['spots']) : (int)($p['spots'] ?? 0);
        if ($n > 0) $out[] = $n . ($n === 1 ? ' spot' : ' spots') . ' removed';
        foreach (['brightness', 'contrast', 'warmth', 'tint', 'saturation'] as $k) {
            $v = (int)($p[$k] ?? 0);
            if ($v !== 0) $out[] = $k . ' ' . ($v > 0 ? '+' . $v : '−' . abs($v));
        }
        if ((int)($p['sharpen'] ?? 0) > 0) $out[] = 'sharpen ' . (int)$p['sharpen'];
        if (!empty($p['levels'])) $out[] = 'levels';
        return implode(', ', $out);
    }

    private static function size(array $s): ?array {
        $w = (int)($s[0] ?? 0);
        $h = (int)($s[1] ?? 0);
        return $w > 0 && $h > 0 ? [$w, $h] : null;
    }

    /** How many times larger (long side), to one decimal place when not a whole number. */
    private static function scale(array $from, array $to): float {
        $a = max((int)($from[0] ?? 0), (int)($from[1] ?? 0));
        $b = max((int)($to[0] ?? 0), (int)($to[1] ?? 0));
        if ($a <= 0 || $b <= 0) return 0.0;
        $r = $b / $a;
        return abs($r - round($r)) < 0.05 ? (float)round($r) : round($r, 1);
    }

    /** Show's filter 'fixed:<step>' as SQL on images i, or '' for none. $step is checked against
     *  STEPS, so it is safe to inline. */
    public static function stepSql(string $step): string {
        return in_array($step, self::STEPS, true) ? " AND i.fixes LIKE '%\"{$step}\"%'" : '';
    }

    /**
     * Photos replaced before 1.0.20 kept no record of what fixed them. From what there is: the
     * label "Replace the original" stored since 1.0.18 (images.replaced_with), the current batch's
     * record of what it replaced (batch-replaced.json, with its versions' labels in batch.json),
     * and the photo's size now against its kept original's. What is not known is said so.
     */
    public static function backfill(PDO $pdo): void {
        $dir = PF_DATA . '/deblur';
        $batch = json_decode((string)@file_get_contents($dir . '/batch.json'), true);
        $rep = json_decode((string)@file_get_contents($dir . '/batch-replaced.json'), true);
        $items = [];
        if (is_array($batch) && is_array($rep) && ($rep['batch'] ?? null) === ($batch['id'] ?? false)) {
            foreach ($batch['items'] ?? [] as $it) if (isset($it['id'])) $items[(string)$it['id']] = $it;
        }
        $replaced = is_array($rep['items'] ?? null) ? $rep['items'] : [];
        $byLabel = ['deblurred' => 'local', 'restored' => 'cloud', 'deblurred, restored' => 'chain', 'enlarged' => 'up_local',
                    'enlarged 2x' => 'up_local_2x', 'AI enlarged' => 'up_cloud', 'fixed' => 'fixed', 'fixed 2x' => 'fixed_2x'];
        $rows = $pdo->query('SELECT id, path, width, height, replaced_with, updated_at, mtime FROM images WHERE replaced_with IS NOT NULL AND fixes IS NULL')
            ->fetchAll(PDO::FETCH_ASSOC);
        $keptQ = $pdo->prepare('SELECT width, height FROM images WHERE id = :id');
        $upd = $pdo->prepare('UPDATE images SET fixes = :f WHERE id = :id');
        foreach ($rows as $r) {
            $id = (string)$r['id'];
            $p = (string)$r['path'];
            $ext = pathinfo($p, PATHINFO_EXTENSION);
            $kept = pf_norm_path(dirname($p)) . '/' . pathinfo($p, PATHINFO_FILENAME) . ' (original)' . ($ext !== '' ? '.' . $ext : '');
            $keptQ->execute([':id' => pf_path_id($kept)]);
            $k = $keptQ->fetch(PDO::FETCH_ASSOC) ?: [];
            $keptQ->closeCursor();
            $from = [(int)($k['width'] ?? 0), (int)($k['height'] ?? 0)];
            $to = [(int)$r['width'], (int)$r['height']];
            $label = (string)$r['replaced_with'];
            $rec = $replaced[$id] ?? null;
            $kind = is_array($rec) ? (string)($rec['kind'] ?? '') : ($byLabel[$label] ?? '');
            if ($kind !== '') {
                $job = [];
                $it = $items[$id] ?? null;
                if ($it) {
                    $job = ['batch' => $batch['id'], 'batch_engine' => (string)($batch['engine'] ?? 'local'), 'batch_steps' => (array)($batch['steps'] ?? [])];
                    foreach ($it['versions'] ?? [] as $v) if (($v['kind'] ?? '') === $kind) $job['label'] = (string)$v['label'];
                }
                $pick = !is_array($rec) ? '' : (!empty($rec['auto']) ? 'auto' : ((string)($it['ai']['kind'] ?? '') === $kind ? 'ai' : ''));
                $f = self::forKind($kind, $job, $from, $to, ['pick' => $pick]);
                if (!$it) $f['via'] = '';   // Fix blur or a batch: not recorded
            } elseif ($label === 'enhanced') {
                // Enhance, or a batch's colour correction: both were labelled so.
                $f = self::entry('Light and colour adjusted', '', '', ['colour'], $from, $to, null);
                $f['note'] = 'By Enhance or by a batch\'s colour correction; the settings were not recorded before Photo Finder 1.0.20.';
            } else {
                $f = self::entry('Fixed', '', '', [], $from, $to, null);
                $f['note'] = 'Which fixes were used was not recorded before Photo Finder 1.0.20.';
            }
            $f['at'] = (int)($r['updated_at'] ?: $r['mtime'] ?: time());
            unset($f['app']);
            $upd->execute([':f' => json_encode([$f], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':id' => $id]);
        }
    }
}
