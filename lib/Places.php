<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/Db.php';

/**
 * Place names for photos with GPS: the town, state and country a photo was taken in, looked up
 * on this PC in lib/places.tsv.gz (GeoNames, every town of 1,000+ people; build/build_places.php
 * makes it). A photo's coordinates never leave the PC for this.
 *
 * The list is loaded once into PF_DATA/places.sqlite, by 1-degree cell, so a lookup reads only
 * the cells around the photo. The nearest town within NEAR_KM names the city; within REGION_KM
 * the nearest town's state and country still name the region (a mountain trail far from any
 * town); further out (at sea) nothing is named.
 *
 * images.place_city / place_state / place_country / place_cc hold the names; place_key the
 * coordinates and list version they were looked up for, so a photo is looked up again only when
 * its GPS or the list changes. A photo whose names change is embedded again (Embed metadata
 * writes City, State, Country and the place names as keywords) and its search entry rewritten.
 */
final class Places {
    public const NEAR_KM = 30.0;
    public const REGION_KM = 200.0;

    private static ?PDO $db = null;
    private static ?string $version = null;

    public static function dataFile(): string { return PF_ROOT . '/lib/places.tsv.gz'; }

    /** The place list's version ("V" line), or '' when the app has no place list. */
    public static function version(): string {
        if (self::$version !== null) return self::$version;
        self::$version = '';
        $g = is_file(self::dataFile()) ? @gzopen(self::dataFile(), 'rb') : false;
        if ($g) {
            $l = (string)gzgets($g);
            gzclose($g);
            if (str_starts_with($l, "V\t")) self::$version = trim(substr($l, 2)) . '/' . filesize(self::dataFile());
        }
        return self::$version;
    }

    private static function cell(float $lat, float $lon): int {
        return ((int)floor($lat) + 90) * 360 + ((int)floor($lon) + 180);
    }

    /** PF_DATA/places.sqlite, loaded from the list the first time (and when the list changes). */
    private static function db(): PDO {
        if (self::$db) return self::$db;
        $v = self::version();
        if ($v === '') throw new RuntimeException('This copy of Photo Finder has no place list (lib/places.tsv.gz).');
        $file = PF_DATA . '/places.sqlite';
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)');
        $have = $pdo->query("SELECT v FROM meta WHERE k = 'version'")->fetchColumn();
        if ($have !== $v) {
            $pdo->exec('DROP TABLE IF EXISTS p');
            $pdo->exec('DROP TABLE IF EXISTS c');
            $pdo->exec('CREATE TABLE p (cell INTEGER NOT NULL, lat REAL NOT NULL, lon REAL NOT NULL, name TEXT NOT NULL, state TEXT NOT NULL, cc TEXT NOT NULL, pop INTEGER NOT NULL)');
            $pdo->exec('CREATE TABLE c (cc TEXT PRIMARY KEY, iso3 TEXT, name TEXT)');
            $pdo->beginTransaction();
            $ip = $pdo->prepare('INSERT INTO p (cell, lat, lon, name, state, cc, pop) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ic = $pdo->prepare('INSERT OR REPLACE INTO c (cc, iso3, name) VALUES (?, ?, ?)');
            $g = gzopen(self::dataFile(), 'rb');
            while (($l = gzgets($g)) !== false) {
                $f = explode("\t", rtrim($l, "\r\n"));
                if ($f[0] === 'P' && count($f) >= 6) $ip->execute([self::cell((float)$f[1], (float)$f[2]), (float)$f[1], (float)$f[2], $f[3], $f[4], $f[5], (int)($f[6] ?? 0)]);
                elseif ($f[0] === 'C' && count($f) >= 4) $ic->execute([$f[1], $f[2], $f[3]]);
            }
            gzclose($g);
            $pdo->exec('CREATE INDEX p_cell ON p(cell)');
            $pdo->prepare("INSERT OR REPLACE INTO meta (k, v) VALUES ('version', ?)")->execute([$v]);
            $pdo->commit();
        }
        return self::$db = $pdo;
    }

    /** Kilometres between two points (equirectangular: exact enough at these distances). */
    private static function km(float $la1, float $lo1, float $la2, float $lo2): float {
        $x = deg2rad($lo2 - $lo1) * cos(deg2rad(($la1 + $la2) / 2));
        $y = deg2rad($la2 - $la1);
        return 6371.0 * sqrt($x * $x + $y * $y);
    }

    /** About how far a town of $pop people reaches from its centre, in km (a 75,000 town ~4 km,
     *  a city of 2 million ~21 km; at least 1 km). */
    public static function reachKm(int $pop): float {
        return max(1.0, 0.015 * sqrt(max(0, $pop)));
    }

    /** The place a point is in: ['city', 'state', 'country', 'cc', 'iso3', 'km'] (city '' beyond
     *  NEAR_KM), or null beyond REGION_KM of any town.
     *
     *  A point within a town's reach (reachKm, from its population) is in that town; within
     *  several, the one it is relatively closest to (a photo by the Pantheon is in Rome, though
     *  Vatican City's centre is nearer; one in Lakewood is in Lakewood, not Denver). Outside
     *  every town's reach (the countryside), the nearest town names it. */
    public static function lookup(float $lat, float $lon): ?array {
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat == 0.0 && $lon == 0.0)) return null;
        $pdo = self::db();
        $best = null; $bk = INF;            // nearest town
        $inside = null; $ir = INF; $ik = INF; // the town whose reach it is deepest in
        // Cells around the point: one cell each way first (at least about 70 km), wider only when
        // that finds nothing near enough to name the city.
        foreach ([1, 3] as $r) {
            $cells = [];
            for ($dy = -$r; $dy <= $r; $dy++) {
                for ($dx = -$r; $dx <= $r; $dx++) {
                    $la = $lat + $dy; $lo = $lon + $dx;
                    if ($la < -90 || $la >= 90) continue;
                    if ($lo < -180) $lo += 360; elseif ($lo >= 180) $lo -= 360;
                    $cells[self::cell($la, $lo)] = true;
                }
            }
            $st = $pdo->query('SELECT lat, lon, name, state, cc, pop FROM p WHERE cell IN (' . implode(',', array_keys($cells)) . ')');
            foreach ($st as $p) {
                $k = self::km($lat, $lon, (float)$p['lat'], (float)$p['lon']);
                if ($k < $bk) { $bk = $k; $best = $p; }
                $reach = self::reachKm((int)$p['pop']);
                if ($k <= $reach && $k / $reach < $ir) { $ir = $k / $reach; $inside = $p; $ik = $k; }
            }
            if ($best && $bk <= self::NEAR_KM) break;
        }
        if ($inside) { $best = $inside; $bk = $ik; }
        if (!$best || $bk > self::REGION_KM) return null;
        $c = $pdo->prepare('SELECT iso3, name FROM c WHERE cc = ?');
        $c->execute([$best['cc']]);
        $country = $c->fetch(PDO::FETCH_ASSOC) ?: ['iso3' => '', 'name' => ''];
        return ['city' => $bk <= self::NEAR_KM ? (string)$best['name'] : '', 'state' => (string)$best['state'],
                'country' => (string)$country['name'], 'cc' => (string)$best['cc'], 'iso3' => (string)$country['iso3'], 'km' => round($bk, 1)];
    }

    /** "Loveland, Colorado, United States" (the parts there are). */
    public static function label(?string $city, ?string $state, ?string $country): string {
        $parts = [];
        foreach ([$city, $state, $country] as $p) if ((string)$p !== '' && !in_array($p, $parts, true)) $parts[] = (string)$p;
        return implode(', ', $parts);
    }

    /** The place key of a row (its GPS to 4 places, then the list version), worked out by SQLite
     *  everywhere: PHP's sprintf rounds some halfway values the other way (14.26315: 14.2631 in PHP,
     *  14.2632 in SQLite), and a key that never matched was looked up again every minute (1.0.29). */
    private const KEY_SQL = "printf('%.4f,%.4f|', lat, lon) || :v";

    /** Looks up and stores the place of photo row $r (id, lat, lon, place_city, place_state,
     *  place_country). Returns the new [city, state, country] (nulls for none) and whether they
     *  differ from what was stored. */
    private static function apply(array $r): array {
        $p = self::lookup((float)$r['lat'], (float)$r['lon']);
        $new = array_map(static fn($x) => $x === '' ? null : $x, [$p['city'] ?? null, $p['state'] ?? null, $p['country'] ?? null]);
        Db::get()->prepare('UPDATE images SET place_city = :c, place_state = :s, place_country = :n, place_cc = :cc, place_key = ' . self::KEY_SQL . ' WHERE id = :id')
            ->execute([':c' => $new[0], ':s' => $new[1], ':n' => $new[2], ':cc' => $p['cc'] ?? null,
                       ':v' => self::version(), ':id' => $r['id']]);
        return [$new, $new !== [$r['place_city'] ?? null, $r['place_state'] ?? null, $r['place_country'] ?? null]];
    }

    /** Names the places of up to $max described photos whose GPS (or the place list) changed
     *  since they were named, and clears them from photos that no longer have GPS. A photo whose
     *  names change is described again with them (unless its description was written by hand),
     *  embedded again and found by them in search. Returns how many changed. */
    public static function fill(int $max = 5000): int {
        $v = self::version();
        if ($v === '') return 0;
        $pdo = Db::get();
        $gone = $pdo->query("SELECT id FROM images WHERE place_key IS NOT NULL AND (lat IS NULL OR lon IS NULL)")->fetchAll(PDO::FETCH_COLUMN);
        $st = $pdo->prepare("SELECT id, lat, lon, place_city, place_state, place_country FROM images
            WHERE status = 'ok' AND lat IS NOT NULL AND lon IS NOT NULL
              AND (place_key IS NULL OR place_key <> " . self::KEY_SQL . ") LIMIT :n");
        $st->bindValue(':v', $v);
        $st->bindValue(':n', $max, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows && !$gone) return 0;
        $changed = 0;
        // Described again with the place: photos in the gallery only. A kept original or a saved
        // version (out of the gallery) gets the names, not a new description nobody sees (1.0.29
        // re-described each one a fix made).
        $redo = $pdo->prepare("UPDATE images SET exported_at = NULL, export_error = NULL,
            redescribe = CASE WHEN status = 'ok' AND COALESCE(description_manual, 0) = 0 AND gallery_hidden = 0 THEN 1 ELSE redescribe END, error = NULL WHERE id = :id");
        $pdo->beginTransaction();
        try {
            foreach ($gone as $id) {
                $pdo->prepare('UPDATE images SET place_city = NULL, place_state = NULL, place_country = NULL, place_cc = NULL, place_key = NULL WHERE id = :id')->execute([':id' => $id]);
                Db::ftsRefresh((string)$id);
                $changed++;
            }
            foreach ($rows as $r) {
                [$new, $differs] = self::apply($r);
                if (!$differs) continue;
                if ($new !== [null, null, null]) $redo->execute([':id' => $r['id']]);
                Db::ftsRefresh((string)$r['id']);
                $changed++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $changed;
    }

    /** Where photo $id was taken, for the describing AI: "Loveland, Colorado, United States", or
     *  '' without GPS (or far from any town). Looked up now if not yet, as for a new photo. */
    public static function forPhoto(string $id): string {
        if (self::version() === '') return '';
        $st = Db::get()->prepare('SELECT id, lat, lon, place_city, place_state, place_country, place_key, ' . self::KEY_SQL . ' AS want FROM images WHERE id = :id');
        $st->execute([':id' => $id, ':v' => self::version()]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['lat'] === null || $r['lon'] === null) return '';
        if ($r['place_key'] !== $r['want']) {
            [$new] = self::apply($r);
            [$r['place_city'], $r['place_state'], $r['place_country']] = $new;
        }
        return self::label($r['place_city'], $r['place_state'], $r['place_country']);
    }

    /** ISO 3166 three-letter code of a two-letter one (IPTC's country code field takes three). */
    public static function iso3(string $cc): string {
        if ($cc === '' || self::version() === '') return '';
        $st = self::db()->prepare('SELECT iso3 FROM c WHERE cc = ?');
        $st->execute([$cc]);
        return (string)($st->fetchColumn() ?: '');
    }
}
