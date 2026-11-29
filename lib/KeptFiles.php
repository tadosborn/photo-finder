<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/Db.php';

/**
 * Since 1.0.25 a photo's kept original and its saved versions live in an "Originals" folder
 * inside the photo's own folder (pf_originals_dir), not beside it. migrate() moves what earlier
 * versions left beside the photos, once (the worker runs it at start):
 *   "<name> (original).<ext>"   -> Originals\<name>.<ext>   (the photo's own name)
 *   "<name> (original 2).<ext>" -> Originals\<name> (original 2).<ext>
 *   "<name> (enhanced).jpg" ... -> Originals\<name> (enhanced).jpg   (any version, its own name)
 * Each file's index row, search entry and faces follow it (Db::movePath), its thumbnail is
 * renamed, and the Fix blur / batch records that name it (deblur\*.json) are rewritten. A file
 * that cannot be moved (open in another program) stays where it is; Photo Finder still finds it
 * there, and the next start tries again.
 */
final class KeptFiles {
    private static function marker(): string { return PF_DATA . '/originals-moved.json'; }

    public static function migrate(): ?string {
        $prev = is_file(self::marker()) ? json_decode((string)@file_get_contents(self::marker()), true) : null;
        if (is_array($prev) && empty($prev['left'])) return null;   // done, nothing left behind
        $pdo = Db::get();
        $rows = $pdo->query("SELECT id, path FROM images
                             WHERE gallery_hidden = 1 OR path LIKE '% (original).%' OR path LIKE '% (original %).%'")->fetchAll(PDO::FETCH_ASSOC);
        $ids = []; $paths = [];
        $moved = 0; $originals = 0; $left = 0; $folders = [];
        foreach ($rows as $r) {
            $old = pf_norm_path((string)$r['path']);
            if (pf_in_originals($old) || !is_file($old)) continue;
            $name = pathinfo($old, PATHINFO_FILENAME);
            $ext = pathinfo($old, PATHINFO_EXTENSION);
            $dot = $ext !== '' ? '.' . $ext : '';
            $dir = pf_originals_dir($old);
            if (preg_match('/^(.*) \(original\)$/i', $name, $m)) {
                $target = pf_kept_original_path(pf_norm_path(dirname($old)) . '/' . $m[1] . $dot);
                $isOriginal = true;
            } else {
                if (!is_dir($dir)) @mkdir($dir, 0777, true);
                $target = $dir . '/' . $name . $dot;
                for ($n = 2; file_exists($target) && $n < 1000; $n++) $target = $dir . '/' . $name . ' (' . $n . ')' . $dot;
                $isOriginal = false;
            }
            if (file_exists($target) || !@rename($old, $target)) { $left++; continue; }
            try {
                $newId = Db::movePath((string)$r['id'], $target);
            } catch (Throwable $e) {
                @rename($target, $old);   // the index could not follow: put the file back
                $left++;
                continue;
            }
            $thumb = PF_THUMBS . '/' . $r['id'] . '.jpg';
            if (is_file($thumb)) @rename($thumb, PF_THUMBS . '/' . $newId . '.jpg');
            $ids[(string)$r['id']] = $newId;
            $paths[$old] = $target;
            $moved++;
            if ($isOriginal) $originals++;
            $folders[$dir] = true;
        }
        if ($ids) self::rewriteRecords($ids, $paths);
        @file_put_contents(self::marker(), json_encode(['at' => time(), 'moved' => $moved + (int)($prev['moved'] ?? 0),
            'originals' => $originals + (int)($prev['originals'] ?? 0), 'left' => $left]));
        if (!$moved && !$left) return null;
        return 'Moved ' . $originals . ' kept original' . ($originals === 1 ? '' : 's') . ' and ' . ($moved - $originals)
            . ' saved version' . ($moved - $originals === 1 ? '' : 's') . ' into Originals folders (' . count($folders) . ' folder'
            . (count($folders) === 1 ? '' : 's') . ')' . ($left ? '; ' . $left . ' could not be moved yet (tried again at the next start)' : '') . '.';
    }

    /** Fix blur and batch records (deblur\*.json, deblur\jobs\*.json) name saved versions by id
     *  and path: point them at the moved files. */
    private static function rewriteRecords(array $ids, array $paths): void {
        $root = PF_DATA . '/deblur';
        $files = array_merge(glob($root . '/*.json') ?: [], glob($root . '/jobs/*.json') ?: []);
        $byName = [];
        foreach ($paths as $old => $new) $byName[basename($old)] = basename($new);
        $fix = function ($v, ?string $key = null) use (&$fix, $ids, $paths, $byName) {
            if (is_array($v)) {
                $out = [];
                foreach ($v as $k => $x) $out[isset($ids[$k]) ? $ids[$k] : $k] = $fix($x, is_string($k) ? $k : null);
                return $out;
            }
            if (!is_string($v)) return $v;
            if (isset($ids[$v])) return $ids[$v];
            $n = pf_norm_path($v);
            if (isset($paths[$n])) return $paths[$n];
            // A saved version's file name ('saved'): only where it names one that moved.
            if ($key === 'saved' && isset($byName[$v])) return $byName[$v];
            return $v;
        };
        foreach ($files as $f) {
            $raw = (string)@file_get_contents($f);
            $j = json_decode($raw, true);
            if (!is_array($j)) continue;
            $new = $fix($j);
            if ($new !== $j) @file_put_contents($f, json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    }
}
