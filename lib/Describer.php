<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';

/**
 * What every AI backend does for Photo Finder: describe one photo.
 *
 * Backends (Settings > "How photos are described"):
 *   anthropic  Anthropic's Claude API with the user's own API key        (lib/Claude.php)
 *   openai     any OpenAI-compatible cloud service with the user's key   (lib/OpenAICompat.php)
 *   local      an OpenAI-compatible server on THIS PC (Ollama, LM Studio) (lib/OpenAICompat.php)
 *
 * The app ships no keys of its own: every backend uses what the user enters in Settings.
 */
interface PhotoDescriber {
    /** $people: who is in the photo, left to right, as the user named them in People (null for a
     *  face not named); [] when nobody is named. See Describer::userText().
     *  @return array{description:string,tags:string[],text_in_image:string} */
    /** $video: the picture is Video::sheet(), four frames from one video in a 2x2 grid.
     *  $place: where it was taken, from its GPS (Places::label: "Loveland, Colorado, United
     *  States"); '' when unknown. */
    public function analyzeImage(string $jpegBytes, array $people = [], bool $video = false, string $place = '', array $pets = []): array;

    /** Stored with each photo so a later switch of model can re-describe only what changed. */
    public function label(): string;
}

final class Describer {
    public const PROMPT = <<<TXT
        You are an image cataloging assistant building a searchable photo library.
        For each image, return ONLY a JSON object with these keys:
        - "description": one or two sentences (max ~200 chars) factually describing the scene, subjects, setting, colors, mood, and notable details. Be specific and concrete.
        - "tags": array of 8-20 lowercase single-word or short-phrase keywords for search (objects, scene, colors, activity, time-of-day, season, weather, emotions, style). Include synonyms a person might search.
        - "text_in_image": any readable text visible in the image (signs, labels, screenshots, captions). Empty string if none.
        Never guess who someone is from how they look. Name a person only when the request names them (the photo's owner identified them); refer to everyone else with descriptive labels (e.g. "man with beard", "two children", "elderly woman").
        Return strictly valid JSON. No markdown fences. No prose outside the JSON.
        TXT;

    public const USER_TEXT = 'Catalog this image. Return JSON only.';

    /** A video is sent as one picture: four frames from it, in order, in a 2x2 grid (Video::sheet). */
    public const VIDEO_TEXT = 'This picture shows four frames from one video, in order: top left, top right, bottom left, bottom right. Catalog the video as a whole (what happens, where, who or what is in it, any text shown in it); do not describe it as a grid, collage or set of frames. Return JSON only.';

    /** The request text: with the people the owner named in People (left to right; null = a face
     *  not named), so the description says "Tad and Jane at the beach", not "a man and a woman",
     *  and where it was taken ($place, from its GPS), so it says "at a lake near Loveland,
     *  Colorado". The place is the nearest town, not a landmark: the AI is told not to make one up. */
    public static function userText(array $people = [], bool $video = false, string $place = '', array $pets = []): string {
        $text = $video ? self::VIDEO_TEXT : self::USER_TEXT;
        if (!$video && array_filter($people, static fn($n) => $n !== null && $n !== '')) {
            $list = implode(', ', array_map(static fn($n) => $n === null || $n === '' ? '(someone not named)' : (string)$n, $people));
            $who = count($people) === 1 ? "The person in this photo, as named by its owner: {$list}."
                                        : "The people in this photo, as named by its owner, from left to right: {$list}.";
            $text .= ' ' . $who . ' Use their names for them in the description and add each name to the tags.';
        }
        $place = trim(preg_replace('/\s+/', ' ', $place) ?? $place);
        if ($place !== '') {
            $what = $video ? 'video' : 'photo';
            $text .= " This {$what} was taken in or near {$place} (from its GPS position). Say where it was taken in the description, naturally,"
                   . ' and add the town and the state or region to the tags. Do not name a specific landmark, venue or address unless it is clearly visible.';
        }
        // The owner's pets that can be in it (Pets::forPhoto: by the photo's year).
        $list = [];
        foreach ($pets as $p) {
            $n = trim(preg_replace('/\s+/', ' ', (string)($p['name'] ?? '')) ?? '');
            $l = trim(preg_replace('/\s+/', ' ', (string)($p['looks'] ?? '')) ?? '');
            if ($n !== '') $list[] = $l !== '' ? "{$n} ({$l})" : $n;
        }
        if ($list) {
            // The decision stays out of the text: an earlier wording got "the cat is not Twister,
            // so it is described plainly" into a description (1.0.29), which a search then found.
            $text .= ' The owner\'s pets: ' . implode('; ', $list) . '. If one of these animals is in it and clearly matches its description,'
                   . ' call it by its name in the description and add the name to the tags. Otherwise describe any animal plainly and do not'
                   . ' mention these pets or their names at all; never say which pet an animal is or is not.';
        }
        return $text;
    }

    /** JSON Schema of the answer (used where the backend can enforce it). */
    public static function schema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'description' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'text_in_image' => ['type' => 'string'],
            ],
            'required' => ['description', 'tags', 'text_in_image'],
            'additionalProperties' => false,
        ];
    }

    /** Backend chosen in Settings, with names from earlier versions mapped forward. */
    public static function backendOf(array $settings): string {
        $b = (string)($settings['backend'] ?? '');
        if ($b === 'api') return 'anthropic';          // 1.0.0 - 1.0.2 name
        // Not chosen yet: the free option on this PC is the default.
        return in_array($b, ['anthropic', 'openai', 'local'], true) ? $b : 'local';
    }

    /**
     * The describer for the current settings, or a message saying what is missing.
     * @return array{0:?PhotoDescriber,1:string}
     */
    public static function fromSettings(array $s): array {
        require_once __DIR__ . '/Claude.php';
        require_once __DIR__ . '/OpenAICompat.php';
        switch (self::backendOf($s)) {
            case 'anthropic':
                $key = trim((string)($s['api_key'] ?? ''));
                if ($key === '') return [null, 'Enter your Anthropic API key in Settings.'];
                return [new Claude($key, (string)($s['model'] ?? Claude::DEFAULT_MODEL)), ''];
            case 'openai':
                $url = trim((string)($s['openai_base_url'] ?? ''));
                $model = trim((string)($s['openai_model'] ?? ''));
                if ($url === '' || $model === '') return [null, 'Enter the service address and model name in Settings.'];
                return [new OpenAICompat($url, (string)($s['openai_api_key'] ?? ''), $model, false), ''];
            case 'local':
                $url = trim((string)($s['local_base_url'] ?? ''));
                $model = trim((string)($s['local_model'] ?? ''));
                if ($url === '' || $model === '') {
                    return [null, 'Photo Finder uses a free AI model on this PC by default. Open Settings to set it up (Ollama and a model, both free), or choose a cloud option.'];
                }
                if (!OpenAICompat::isLoopbackUrl($url)) {
                    return [null, 'The local option only accepts an address on this PC (localhost / 127.0.0.1).'];
                }
                return [new OpenAICompat($url, '', $model, true), ''];
        }
        return [null, 'Open Settings and choose how photos are described.'];
    }

    /**
     * Turn a model's text answer into the analysis array. Tolerates markdown fences,
     * prose around the object and trailing commas, which local models often add.
     * @return array{description:string,tags:string[],text_in_image:string}
     */
    public static function parse(string $text): array {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t) ?? $t;
        $obj = json_decode($t, true);
        if (!is_array($obj)) {
            $start = strpos($t, '{');
            $end = strrpos($t, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $slice = substr($t, $start, $end - $start + 1);
                $obj = json_decode($slice, true);
                if (!is_array($obj)) {
                    $obj = json_decode(preg_replace('/,\s*([}\]])/', '$1', $slice) ?? $slice, true);
                }
            }
        }
        if (!is_array($obj)) {
            throw new RuntimeException('The AI did not return JSON: ' . mb_substr($text, 0, 160));
        }
        $tags = $obj['tags'] ?? [];
        if (is_string($tags)) $tags = preg_split('/\s*,\s*/', $tags) ?: [];
        if (!is_array($tags)) $tags = [];
        $tags = array_values(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), $tags), fn($x) => $x !== ''));
        $textIn = $obj['text_in_image'] ?? '';
        if (is_array($textIn)) $textIn = implode("\n", array_map('strval', $textIn));
        return [
            'description' => trim((string)($obj['description'] ?? '')),
            'tags' => $tags,
            'text_in_image' => trim((string)$textIn),
        ];
    }

    /** A small generated test photo, for Settings > "Test". */
    public static function testImage(): string {
        $im = imagecreatetruecolor(320, 200);
        imagefill($im, 0, 0, imagecolorallocate($im, 135, 190, 235));               // sky
        imagefilledrectangle($im, 0, 140, 319, 199, imagecolorallocate($im, 60, 150, 70)); // grass
        imagefilledellipse($im, 260, 50, 60, 60, imagecolorallocate($im, 250, 200, 40));  // sun
        imagefilledrectangle($im, 60, 90, 150, 160, imagecolorallocate($im, 180, 60, 50)); // house
        imagefilledpolygon($im, [50, 90, 105, 50, 160, 90], imagecolorallocate($im, 90, 50, 40)); // roof
        imagestring($im, 5, 70, 170, 'HELLO', imagecolorallocate($im, 255, 255, 255));
        ob_start();
        imagejpeg($im, null, 85);
        return (string)ob_get_clean();
    }
}
