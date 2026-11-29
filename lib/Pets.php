<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/Db.php';

/**
 * The user's pets (Settings > Pets): each a name, what it looks like ("white dog, floppy ears"),
 * and the years it can be in photos (from, optionally until). The describing AI is told the pets
 * that can be in a photo of that year and names one only when the animal clearly matches its
 * description (Describer::userText), so "Chester" is in the description and tags, searched and
 * embedded as a keyword. People's face models know human faces only; pets are recognised by the
 * AI from the owner's description.
 *
 * Saving pets queues the photos that may show one of these animals (a dog, cat... or a pet's name
 * in their description or tags, in the pets' years) to be described again (Start indexing).
 */
final class Pets {
    public const MAX = 20;

    /** Words for animals people keep: a photo whose description or tags have one of these (or a
     *  pet's name) may show a pet. Dogs and cats always; the others when a pet's description
     *  uses them. */
    private const ANIMALS = ['dog', 'dogs', 'puppy', 'puppies', 'cat', 'cats', 'kitten', 'kittens'];
    private const OTHER_ANIMALS = ['horse', 'horses', 'pony', 'rabbit', 'rabbits', 'bunny', 'hamster', 'guinea pig', 'parrot',
        'bird', 'birds', 'budgie', 'cockatiel', 'fish', 'goldfish', 'turtle', 'tortoise', 'lizard', 'gecko', 'snake', 'ferret',
        'goat', 'goats', 'chicken', 'chickens', 'duck', 'ducks', 'pig', 'donkey', 'llama', 'alpaca', 'cow', 'sheep'];

    /** $in (from the page) as a clean list: name (required, 40 characters), looks (200), from and
     *  until (years or null). At most MAX; names are unique. */
    public static function clean(array $in): array {
        $out = [];
        $now = (int)date('Y');
        foreach (array_slice($in, 0, self::MAX * 2) as $p) {
            if (!is_array($p)) continue;
            $name = mb_substr(trim(preg_replace('/[\s,;]+/u', ' ', (string)($p['name'] ?? '')) ?? ''), 0, 40);
            if ($name === '' || isset($out[mb_strtolower($name)])) continue;
            $looks = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($p['looks'] ?? '')) ?? ''), 0, 200);
            $year = static function ($v) use ($now): ?int {
                $v = (int)$v;
                return $v >= 1900 && $v <= $now + 1 ? $v : null;
            };
            $from = $year($p['from'] ?? null);
            $until = $year($p['until'] ?? null);
            if ($from !== null && $until !== null && $until < $from) [$from, $until] = [$until, $from];
            $out[mb_strtolower($name)] = ['name' => $name, 'looks' => $looks, 'from' => $from, 'until' => $until];
            if (count($out) >= self::MAX) break;
        }
        return array_values($out);
    }

    /** The pets in settings. */
    public static function all(?array $settings = null): array {
        $s = $settings ?? pf_load_settings();
        return self::clean(is_array($s['pets'] ?? null) ? $s['pets'] : []);
    }

    /** The pets that can be in a photo taken in $year (null: unknown, so any of them). */
    public static function forYear(array $pets, ?int $year): array {
        if ($year === null) return $pets;
        return array_values(array_filter($pets, static fn($p) => ($p['from'] === null || $year >= $p['from']) && ($p['until'] === null || $year <= $p['until'])));
    }

    /** The year photo $id was taken (its capture date, else its folder's year), or null. */
    public static function photoYear(string $id): ?int {
        $st = Db::get()->prepare("SELECT COALESCE(NULLIF(taken_at, ''), NULLIF(folder_year, '')) FROM images WHERE id = :id");
        $st->execute([':id' => $id]);
        $d = (string)($st->fetchColumn() ?: '');
        return preg_match('/^(1[89]|20)\d\d/', $d, $m) ? (int)$m[0] : null;
    }

    /** The pets the AI is told about for photo $id. */
    public static function forPhoto(string $id, ?array $settings = null): array {
        $pets = self::all($settings);
        return $pets ? self::forYear($pets, self::photoYear($id)) : [];
    }

    /** Words that mark a photo as maybe showing one of $pets: dogs and cats, the other animals
     *  their descriptions name, and their names. */
    private static function words(array $pets): array {
        $w = self::ANIMALS;
        foreach ($pets as $p) {
            $looks = ' ' . mb_strtolower($p['looks']) . ' ';
            foreach (self::OTHER_ANIMALS as $a) if (preg_match('/(?<![\p{L}])' . preg_quote($a, '/') . '(?![\p{L}])/u', $looks)) $w[] = $a;
            $w[] = mb_strtolower($p['name']);
        }
        return array_values(array_unique($w));
    }

    /** Queues the described photos that may show one of $pets (an animal word or a pet's name as a
     *  whole word in their description or tags), taken in the pets' years (or undated), to be
     *  described again, unless their description was written by hand. Returns how many. */
    public static function queueAnimalPhotos(array $pets): int {
        if (!$pets) return 0;
        $words = self::words($pets);
        $pdo = Db::get();
        $like = implode(' OR ', array_map(static fn($i) => "lower(COALESCE(description,'') || ' ' || COALESCE(tags,'')) LIKE :w$i", array_keys($words)));
        $st = $pdo->prepare("SELECT id, description, tags, COALESCE(NULLIF(taken_at, ''), NULLIF(folder_year, '')) d FROM images
            WHERE status = 'ok' AND COALESCE(description_manual, 0) = 0 AND COALESCE(redescribe, 0) = 0 AND ($like)");
        foreach ($words as $i => $w) $st->bindValue(":w$i", '%' . $w . '%');
        $st->execute();
        $re = '/(?<![\p{L}])(' . implode('|', array_map(static fn($w) => preg_quote($w, '/'), $words)) . ')(?![\p{L}])/u';
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!preg_match($re, mb_strtolower((string)$r['description'] . ' ' . str_replace(',', ' ', (string)$r['tags'])))) continue;
            $year = preg_match('/^(1[89]|20)\d\d/', (string)$r['d'], $m) ? (int)$m[0] : null;
            if (!self::forYear($pets, $year)) continue;
            $ids[] = (string)$r['id'];
        }
        $q = $pdo->prepare('UPDATE images SET redescribe = 1, error = NULL WHERE id = :id');
        $pdo->beginTransaction();
        foreach ($ids as $id) $q->execute([':id' => $id]);
        $pdo->commit();
        return count($ids);
    }
}
