<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/version.php';   // PF_VERSION, in the download's User-Agent
require_once __DIR__ . '/Thumb.php';

/**
 * Videos: found, described and shown alongside the photos.
 *
 * FFmpeg (a free tool, GPL; the Gyan.dev "essentials" Windows build) is downloaded once, the first
 * time a video needs it, from its GitHub release, and kept only if its SHA-256 matches. Only
 * ffmpeg.exe is kept. It reads a video's length and size, takes the frames the AI describes (four,
 * sent as one 2x2 picture, so every AI provider works and a video costs about what a photo does),
 * makes the gallery thumbnail and the viewer's poster, and makes a playback copy (H.264 MP4) of a
 * video a browser cannot play as it is (.avi, .wmv, HEVC...). The original file is never changed.
 */
final class Video {
    public const EXTS = ['mp4', 'm4v', 'mov', '3gp', 'avi', 'wmv', 'mkv', 'webm', 'mts', 'm2ts', 'mpg', 'mpeg'];
    /** Containers and codecs every current browser plays as they are. */
    public const WEB_EXTS = ['mp4', 'm4v', 'mov', 'webm'];
    public const WEB_CODECS = ['h264', 'vp8', 'vp9', 'av1'];
    /** Where ExifTool can write a description into the file (Embed metadata). */
    public const WRITABLE_EXTS = ['mp4', 'm4v', 'mov', '3gp'];

    public const FFMPEG = [
        'version' => '9.1',
        'url' => 'https://github.com/GyanD/codexffmpeg/releases/download/9.1/ffmpeg-9.1-essentials_build.zip',
        'sha256' => 'b9bbbb3acece000cbeec994f856649354e52c773807841e78908374b24d658fd',
        'bytes' => 119467219,
        'exe' => 'ffmpeg-9.1-essentials_build/bin/ffmpeg.exe',
        'license' => 'ffmpeg-9.1-essentials_build/LICENSE',
    ];
    /** Playback copies: at most 1080p, so a 4K HEVC clip converts in reasonable time. */
    public const PLAY_MAX_SIDE = 1920;
    /** A failed FFmpeg download is not retried for this long. */
    public const SETUP_RETRY_SECONDS = 3600;
    /** Black space between the frames of the AI's 2x2 sheet. */
    public const SHEET_GAP = 6;

    public static function isVideo(string $path): bool {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTS, true);
    }

    public static function dir(): string { return PF_DATA . '/video'; }
    private static function toolDir(): string { return self::dir() . '/ffmpeg-' . self::FFMPEG['version']; }
    private static function setupFile(): string { return self::dir() . '/setup.json'; }

    public static function ffmpeg(): ?string {
        $f = self::toolDir() . '/ffmpeg.exe';
        return is_file($f) && is_file(self::toolDir() . '/ready.json') ? $f : null;
    }

    public static function ready(): bool { return self::ffmpeg() !== null; }

    /** {state: none|downloading|ready|failed, bytes, total, error, at} for Settings. */
    public static function setupStatus(): array {
        if (self::ready()) return ['state' => 'ready', 'version' => self::FFMPEG['version'], 'total' => self::FFMPEG['bytes']];
        $s = is_file(self::setupFile()) ? json_decode((string)@file_get_contents(self::setupFile()), true) : null;
        $s = is_array($s) ? $s : ['state' => 'none'];
        $s['total'] = self::FFMPEG['bytes'];
        // A download that stopped (the worker was killed) is not still running.
        if (($s['state'] ?? '') === 'downloading' && time() - (int)($s['at'] ?? 0) > 300) $s['state'] = 'failed';
        return $s;
    }

    private static function writeSetup(array $s): void {
        if (!is_dir(self::dir())) @mkdir(self::dir(), 0777, true);
        $s['at'] = time();
        @file_put_contents(self::setupFile(), json_encode($s));
    }

    /** May the worker try the download now (not ready, and no failure in the last hour)? */
    public static function setupDue(): bool {
        if (self::ready()) return false;
        $s = self::setupStatus();
        return !(($s['state'] ?? '') === 'failed' && time() - (int)($s['at'] ?? 0) < self::SETUP_RETRY_SECONDS);
    }

    /** Download FFmpeg, check its SHA-256, keep ffmpeg.exe and its licence. Throws on failure. */
    public static function setup(): void {
        if (self::ready()) return;
        $dir = self::dir();
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $zip = $dir . '/ffmpeg-' . self::FFMPEG['version'] . '.zip';
        self::writeSetup(['state' => 'downloading', 'bytes' => 0]);
        try {
            $last = 0;
            $fh = fopen($zip . '.part', 'wb');
            if (!$fh) throw new RuntimeException('Cannot write ' . $zip);
            $ch = curl_init(self::FFMPEG['url']);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true,
                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 120,
                CURLOPT_USERAGENT => 'PhotoFinder/' . PF_VERSION, CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => function ($c, $total, $now) use (&$last) {
                    if (time() - $last >= 2) { $last = time(); self::writeSetup(['state' => 'downloading', 'bytes' => (int)$now]); }
                    return 0;
                },
            ]);
            pf_curl_tls($ch);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            fclose($fh);
            if (!$ok) throw new RuntimeException('The FFmpeg download failed (' . $err . ').');
            $sha = hash_file('sha256', $zip . '.part');
            if (!hash_equals(self::FFMPEG['sha256'], (string)$sha)) {
                throw new RuntimeException('The FFmpeg download did not match its published checksum, so it was not used.');
            }
            $tool = self::toolDir();
            if (!is_dir($tool)) @mkdir($tool, 0777, true);
            $z = new ZipArchive();
            if ($z->open($zip . '.part') !== true) throw new RuntimeException('Cannot open the FFmpeg download.');
            foreach (['exe' => 'ffmpeg.exe', 'license' => 'LICENSE.txt'] as $k => $name) {
                $in = $z->getStream(self::FFMPEG[$k]);
                if (!$in) { $z->close(); throw new RuntimeException('The FFmpeg download has no ' . self::FFMPEG[$k] . '.'); }
                $out = fopen($tool . '/' . $name . '.part', 'wb');
                stream_copy_to_stream($in, $out);
                fclose($in); fclose($out);
                @unlink($tool . '/' . $name);
                rename($tool . '/' . $name . '.part', $tool . '/' . $name);
            }
            $z->close();
            file_put_contents($tool . '/ready.json', json_encode(['version' => self::FFMPEG['version'], 'sha256' => $sha, 'at' => time()]));
            self::writeSetup(['state' => 'ready']);
        } catch (Throwable $e) {
            self::writeSetup(['state' => 'failed', 'error' => $e->getMessage()]);
            throw $e;
        } finally {
            @unlink($zip . '.part');
        }
    }

    /** Runs FFmpeg with a time limit (a damaged file must not hang the worker). [exit, stderr]. */
    public static function run(array $args, int $timeout = 120): array {
        $ff = self::ffmpeg();
        if ($ff === null) throw new RuntimeException('Video support (FFmpeg) is not set up yet.');
        $tmp = self::dir() . '/tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0777, true);
        $errFile = $tmp . '/ff-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.txt';
        $proc = proc_open(array_merge([$ff, '-hide_banner', '-nostdin'], $args),
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', $errFile, 'w']],
            $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) throw new RuntimeException('FFmpeg could not be started.');
        $t0 = microtime(true);
        $exit = -1;
        while (true) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
            if (microtime(true) - $t0 > $timeout) { proc_terminate($proc); $exit = -2; break; }
            usleep(50_000);
        }
        proc_close($proc);
        $err = (string)@file_get_contents($errFile);
        @unlink($errFile);
        if ($exit === -2) throw new RuntimeException('FFmpeg took longer than ' . $timeout . ' s on this video.');
        return [$exit, $err];
    }

    /** Length, size and codec from FFmpeg's own report on the file. */
    public static function probe(string $path): array {
        [, $err] = self::run(['-i', $path], 60);   // no output file: FFmpeg reports the input and stops
        $out = ['duration' => null, 'width' => 0, 'height' => 0, 'codec' => '', 'rotation' => 0, 'audio' => ''];
        if (preg_match('/Duration: (\d+):(\d+):(\d+(?:\.\d+)?)/', $err, $m)) {
            $out['duration'] = round((int)$m[1] * 3600 + (int)$m[2] * 60 + (float)$m[3], 2);
        }
        if (preg_match('/Stream #\S+.*?: Video: ([a-z0-9_]+)[^\n]*?, (\d{2,5})x(\d{2,5})/', $err, $m)) {
            $out['codec'] = $m[1];
            $out['width'] = (int)$m[2];
            $out['height'] = (int)$m[3];
        }
        if (preg_match('/Stream #\S+.*?: Audio: ([a-z0-9_]+)/', $err, $m)) $out['audio'] = $m[1];
        if (preg_match('/rotation of (-?\d+(?:\.\d+)?) degrees/', $err, $m)) $out['rotation'] = (int)round((float)$m[1]);
        if ($out['width'] === 0 && !str_contains($err, 'Video:')) {
            throw new RuntimeException('FFmpeg found no video picture in this file.');
        }
        // As shown: a phone video recorded sideways is stored landscape with a rotation.
        if (abs($out['rotation']) === 90 || abs($out['rotation']) === 270) {
            [$out['width'], $out['height']] = [$out['height'], $out['width']];
        }
        return $out;
    }

    /** One frame at $t seconds, upright, at most $maxSide px, as a JPEG file. */
    public static function frame(string $path, float $t, string $dest, int $maxSide): void {
        $scale = "scale='if(gt(iw,ih),min({$maxSide},iw),-2)':'if(gt(iw,ih),-2,min({$maxSide},ih))'";
        @unlink($dest);
        [$exit, $err] = self::run(['-ss', sprintf('%.3f', max(0, $t)), '-i', $path, '-frames:v', '1', '-vf', $scale, '-q:v', '3', '-y', $dest], 90);
        if (!is_file($dest) || filesize($dest) === 0) {
            if ($t > 0) { self::frame($path, 0, $dest, $maxSide); return; }   // e.g. a damaged end: the first frame
            throw new RuntimeException('FFmpeg could not take a frame from this video: ' . self::lastLine($err));
        }
    }

    /** Where the gallery thumbnail and the viewer's poster of a video are kept. */
    public static function posterPath(string $id): string { return self::dir() . '/posters/' . $id . '.jpg'; }
    public static function playPath(string $id): string { return self::dir() . '/play/' . $id . '.mp4'; }

    /**
     * Everything indexing needs from a video: the 2x2 sheet of four frames for the AI (at most
     * $maxDim), the thumbnail and poster (from the first of them), and its length and size.
     * @return array{bytes:string,width:int,height:int,full_width:int,full_height:int,duration:?float,codec:string}
     */
    public static function prepareForApi(string $id, string $path, int $maxDim): array {
        $p = self::probe($path);
        $d = (float)($p['duration'] ?? 0);
        $times = $d > 1 ? [0.1 * $d, 0.35 * $d, 0.6 * $d, 0.85 * $d] : [0, 0, 0, 0];
        $tmp = self::dir() . '/tmp/' . $id;
        if (!is_dir($tmp)) @mkdir($tmp, 0777, true);
        $cell = (int)floor(($maxDim - self::SHEET_GAP) / 2);   // two frames and the gap within $maxDim
        $frames = [];
        try {
            foreach ($times as $i => $t) {
                $f = $tmp . '/f' . $i . '.jpg';
                if ($i > 0 && $t === $times[0]) { copy($frames[0], $f); } else { self::frame($path, $t, $f, max($cell, 1280)); }
                $frames[] = $f;
            }
            self::savePoster($id, $frames[0]);
            $sheet = self::sheet($frames, $cell);
        } finally {
            foreach (glob($tmp . '/*') ?: [] as $f) @unlink($f);
            @rmdir($tmp);
        }
        return ['bytes' => $sheet['bytes'], 'width' => $sheet['width'], 'height' => $sheet['height'],
                'full_width' => $p['width'], 'full_height' => $p['height'], 'duration' => $p['duration'], 'codec' => $p['codec']];
    }

    /** The poster (at most 1280 px) and the gallery thumbnail (Thumb's 280 px) from one frame. */
    private static function savePoster(string $id, string $frame): void {
        $poster = self::posterPath($id);
        if (!is_dir(dirname($poster))) @mkdir(dirname($poster), 0777, true);
        copy($frame, $poster);
        Thumb::ensureThumb($id, $poster);
    }

    /** Four frames in a 2x2 grid, each at most $cell px on its long side, as one JPEG. */
    public static function sheet(array $frames, int $cell): array {
        $ims = [];
        foreach ($frames as $f) { $im = @imagecreatefromjpeg($f); if ($im) $ims[] = $im; }
        if (!$ims) throw new RuntimeException('No frames could be read from this video.');
        while (count($ims) < 4) $ims[] = $ims[count($ims) - 1];
        $w0 = imagesx($ims[0]); $h0 = imagesy($ims[0]);
        $r = min(1, $cell / max($w0, $h0));
        $cw = max(1, (int)round($w0 * $r)); $ch = max(1, (int)round($h0 * $r));
        $gap = self::SHEET_GAP;
        $out = imagecreatetruecolor($cw * 2 + $gap, $ch * 2 + $gap);
        imagefill($out, 0, 0, imagecolorallocate($out, 0, 0, 0));
        foreach ($ims as $i => $im) {
            imagecopyresampled($out, $im, ($i % 2) * ($cw + $gap), intdiv($i, 2) * ($ch + $gap), 0, 0, $cw, $ch, imagesx($im), imagesy($im));
        }
        ob_start();
        imagejpeg($out, null, 85);
        $bytes = (string)ob_get_clean();
        return ['bytes' => $bytes, 'width' => imagesx($out), 'height' => imagesy($out)];
    }

    /** Does a browser need a playback copy (container or codec it cannot play)? */
    public static function needsPlayCopy(string $path, string $codec): bool {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return !in_array($ext, self::WEB_EXTS, true) || ($codec !== '' && !in_array($codec, self::WEB_CODECS, true));
    }

    /** Make the playback copy: H.264 + AAC MP4, upright, at most PLAY_MAX_SIDE, ready to stream. */
    public static function makePlayCopy(string $id, string $path, int $timeout = 1800): string {
        $dest = self::playPath($id);
        if (is_file($dest) && filemtime($dest) >= filemtime($path)) return $dest;
        if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0777, true);
        $max = self::PLAY_MAX_SIDE;
        $part = $dest . '.part.mp4';
        @unlink($part);
        [$exit, $err] = self::run(['-i', $path,
            '-vf', "scale='if(gt(iw,ih),min({$max},iw),-2)':'if(gt(iw,ih),-2,min({$max},ih))',format=yuv420p",
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-threads', '2',
            '-c:a', 'aac', '-b:a', '160k', '-movflags', '+faststart', '-y', $part], $timeout);
        if ($exit !== 0 || !is_file($part) || filesize($part) === 0) {
            @unlink($part);
            throw new RuntimeException('The playback copy could not be made: ' . self::lastLine($err));
        }
        @unlink($dest);
        rename($part, $dest);
        return $dest;
    }

    /** The video's own files Photo Finder made (poster, playback copy), when it is deleted. */
    public static function forget(string $id): void {
        @unlink(self::posterPath($id));
        @unlink(self::playPath($id));
    }

    private static function lastLine(string $err): string {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $err))));
        return $lines ? substr((string)end($lines), 0, 200) : 'no details';
    }

    /** "1:05", "12:40", "1:02:03". */
    public static function formatDuration(?float $s): string {
        if ($s === null) return '';
        $s = (int)round($s);
        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }
}
