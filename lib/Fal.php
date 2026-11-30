<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';

/**
 * fal.ai: one account and key for several photo-repair AI services (Topaz, SeedVR2, OpenAI's image
 * model and others), over plain HTTPS. Used by Fix blur's cloud AI (lib/Deblur.php) next to Google
 * Gemini. The user's own key (settings 'fal_api_key'); fal bills that account, prepaid.
 *
 * A request: the photo goes to fal's file store (upload(): a short-lived upload token, then the
 * bytes), the job is queued (run(): submit, then the status address fal gives until COMPLETED, then
 * its result), and the picture is fetched (download()). fal's own client does the same
 * (fal_client: _upload_v3, queue submit/status/result).
 *
 * Tests point it at a mock with settings 'fal_rest_url', 'fal_cdn_url' and 'fal_queue_url' (https, or
 * an address on this PC), as 'gemini_url' does for Gemini.
 */
final class Fal {
    public const REST_URL = 'https://rest.fal.ai';
    public const CDN_URL = 'https://v3.fal.media';
    public const QUEUE_URL = 'https://queue.fal.run';
    /** Hosts a status, result or picture address may be on (fal's answers name them). */
    private const HOSTS = ['fal.run', 'fal.media', 'fal.ai'];

    public static function key(?array $s = null): string {
        $s ??= pf_load_settings();
        return trim((string)($s['fal_api_key'] ?? ''));
    }

    public static function configured(): bool {
        return self::key() !== '';
    }

    /** The JPEG $bytes in fal's file store; returns its address, for a model's image_url. */
    public static function upload(string $bytes, string $name = 'photo.jpg'): string {
        $s = pf_load_settings();
        [$code, $body] = self::http('POST', self::url($s, 'fal_rest_url', self::REST_URL) . '/storage/auth/token?storage_type=fal-cdn-v3',
            self::auth($s, ['Accept: application/json', 'Content-Type: application/json']), '{}');
        $t = json_decode($body, true);
        if ($code !== 200 || !is_array($t) || empty($t['token'])) throw self::error($code, $body, 'sending the photo');
        [$code, $body] = self::http('POST', self::url($s, 'fal_cdn_url', self::CDN_URL) . '/files/upload',
            ['Authorization: ' . ($t['token_type'] ?? 'Bearer') . ' ' . $t['token'], 'Content-Type: image/jpeg', 'X-Fal-File-Name: ' . preg_replace('/[^\w.-]/', '_', $name)],
            $bytes, 300);
        $u = json_decode($body, true);
        $url = is_array($u) ? (string)($u['access_url'] ?? '') : '';
        if ($code >= 300 || $url === '') throw self::error($code, $body, 'sending the photo');
        return self::checked($s, $url);
    }

    /** Run fal model $model on $input and return its answer. $tick(): false cancels (throws
     *  DeblurCancelled when that class exists, RuntimeException otherwise). */
    public static function run(string $model, array $input, ?callable $tick = null, int $maxSeconds = 900): array {
        if (!preg_match('~^[a-z0-9][a-z0-9._-]*(/[a-z0-9._-]+)+$~i', $model)) throw new InvalidArgumentException('Unknown fal model.');
        $s = pf_load_settings();
        [$code, $body] = self::http('POST', self::url($s, 'fal_queue_url', self::QUEUE_URL) . '/' . $model,
            self::auth($s, ['Content-Type: application/json']), json_encode($input));
        $q = json_decode($body, true);
        if ($code >= 300 || !is_array($q) || empty($q['status_url']) || empty($q['response_url'])) throw self::error($code, $body, 'starting the AI');
        $status = self::checked($s, (string)$q['status_url']);
        $result = self::checked($s, (string)$q['response_url']);
        $t0 = time();
        while (true) {
            if ($tick !== null && !$tick()) {
                throw class_exists('DeblurCancelled') ? new DeblurCancelled() : new RuntimeException('Cancelled.');
            }
            [$code, $body] = self::http('GET', $status, self::auth($s, []));
            $st = json_decode($body, true);
            if ($code >= 300 && $code !== 202) throw self::error($code, $body, 'waiting for the AI');
            if (is_array($st) && ($st['status'] ?? '') === 'COMPLETED') break;
            if (time() - $t0 > $maxSeconds) throw new RuntimeException('fal.ai had no result after ' . round($maxSeconds / 60) . ' minutes.');
            usleep(1_500_000);
        }
        [$code, $body] = self::http('GET', $result, self::auth($s, []));
        $r = json_decode($body, true);
        if ($code >= 300 || !is_array($r)) throw self::error($code, $body, 'getting the result');
        return $r;
    }

    /** The picture at $url (an address in a model's answer). */
    public static function download(string $url): string {
        $s = pf_load_settings();
        [$code, $body] = self::http('GET', self::checked($s, $url), [], null, 300);
        if ($code !== 200 || !@getimagesizefromstring($body)) throw new RuntimeException('fal.ai returned something that is not a picture.');
        return $body;
    }

    /** Whether the key works: [ok, message]. Asks for an upload token (free; fails on a bad key or an
     *  empty balance, with fal's reason). */
    public static function check(): array {
        $s = pf_load_settings();
        if (self::key($s) === '') return [false, 'No fal.ai API key is set.'];
        try {
            [$code, $body] = self::http('POST', self::url($s, 'fal_rest_url', self::REST_URL) . '/storage/auth/token?storage_type=fal-cdn-v3',
                self::auth($s, ['Accept: application/json', 'Content-Type: application/json']), '{}');
            if ($code === 200) return [true, 'The key works.'];
            return [false, self::error($code, $body, 'checking the key')->getMessage()];
        } catch (Throwable $e) {
            return [false, $e->getMessage()];
        }
    }

    // ---- helpers ----

    private static function auth(array $s, array $headers): array {
        $key = self::key($s);
        if ($key === '') throw new RuntimeException('No fal.ai API key is set (Settings > Fix blur).');
        return array_merge(['Authorization: Key ' . $key], $headers);
    }

    /** fal's answer as a plain-English error. fal says why in "detail" (a string, or a list of
     *  {msg} for a bad input). */
    private static function error(int $code, string $body, string $doing): RuntimeException {
        $j = json_decode($body, true);
        $d = is_array($j) ? ($j['detail'] ?? $j['error'] ?? '') : '';
        if (is_array($d)) $d = implode('; ', array_map(fn($x) => is_array($x) ? (string)($x['msg'] ?? json_encode($x)) : (string)$x, $d));
        $d = trim((string)$d);
        if (stripos($d, 'balance') !== false) {
            return new RuntimeException('Your fal.ai balance is empty: add credit at fal.ai/dashboard/billing.');
        }
        if ($code === 401 || $code === 403) {
            return new RuntimeException('fal.ai refused the key' . ($d !== '' ? ': ' . $d : '') . ' (Settings > Fix blur).');
        }
        return new RuntimeException('fal.ai answered HTTP ' . $code . ' while ' . $doing . ($d !== '' ? ': ' . mb_substr($d, 0, 300) : '.'));
    }

    /** Endpoint base $default, or the test override settings[$k] (https, or an address on this PC). */
    private static function url(array $s, string $k, string $default): string {
        $u = rtrim(trim((string)($s[$k] ?? '')), '/');
        if ($u === '') return $default;
        $p = parse_url($u);
        $host = strtolower((string)($p['host'] ?? ''));
        if (($p['scheme'] ?? '') === 'https' || in_array($host, ['127.0.0.1', 'localhost'], true)) return $u;
        throw new RuntimeException($k . ' must be https.');
    }

    /** An address from fal's answers, only if it is https on fal's own hosts (or the test mock's). */
    private static function checked(array $s, string $u): string {
        $p = parse_url($u);
        $host = strtolower((string)($p['host'] ?? ''));
        if (($p['scheme'] ?? '') === 'https') {
            foreach (self::HOSTS as $h) if ($host === $h || str_ends_with($host, '.' . $h)) return $u;
        }
        foreach (['fal_rest_url', 'fal_cdn_url', 'fal_queue_url'] as $k) {
            $o = trim((string)($s[$k] ?? ''));
            if ($o !== '' && strtolower((string)parse_url($o, PHP_URL_HOST)) === $host
                && in_array($host, ['127.0.0.1', 'localhost'], true)) return $u;
        }
        throw new RuntimeException('fal.ai pointed to an unexpected address.');
    }

    /** [HTTP code, body]. */
    private static function http(string $method, string $url, array $headers, ?string $body = null, int $timeout = 120): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
                                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => false]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        pf_curl_tls($ch);
        $r = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($r === false) throw new RuntimeException('Could not reach fal.ai (' . $err . ').');
        return [$code, (string)$r];
    }
}
