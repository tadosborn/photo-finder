<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Describer.php';
require_once __DIR__ . '/Thumb.php';
require_once __DIR__ . '/Faces.php';
require_once __DIR__ . '/Exif.php';
require_once __DIR__ . '/Cleanup.php';
require_once __DIR__ . '/Video.php';
require_once __DIR__ . '/Places.php';
require_once __DIR__ . '/Pets.php';

final class Indexer {
    /** How often the worker looks for new photos in the photo folders (Settings > Folders). */
    public const WATCH_SECONDS = 60;

    /** path id => size of new files seen once: a file is added on the next look, when its size
     *  has not changed (OneDrive or a phone may still be writing it). */
    private static array $watchSeen = [];

    /** How many of the last watchFolders() additions were videos (for the worker's log line). */
    public static int $lastWatchVideos = 0;

    /** "3 new photos", "1 new photo and 2 new videos". */
    public static function newItemsText(int $added, int $videos): string {
        $p = $added - $videos;
        $parts = [];
        if ($p > 0) $parts[] = $p . ' new photo' . ($p === 1 ? '' : 's');
        if ($videos > 0) $parts[] = $videos . ' new video' . ($videos === 1 ? '' : 's');
        return implode(' and ', $parts);
    }

    /** Look in the photo folders for photos the index does not have yet and queue them, so new
     *  pictures (the phone's camera roll syncing into OneDrive) are added without anyone clicking
     *  Scan folders. Cheap enough to run every minute: one directory walk and one read of the
     *  known ids; nothing is written for photos already indexed, and ExifTool runs only for the
     *  new ones. Returns the number of photos added. */
    public static function watchFolders(array $dirs, array $excludedDirs = [], bool $videos = true): int {
        $excludedSet = self::excludedSet($excludedDirs);
        $known = [];
        foreach (Db::get()->query('SELECT id FROM images UNION SELECT id FROM index_removed', PDO::FETCH_COLUMN, 0) as $id) $known[$id] = true;

        $seen = [];
        $add = [];   // abs path => [id, size, mtime]
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) continue;
            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iter as $fileInfo) {
                $path = $fileInfo->getPathname();
                // Originals folders hold what Photo Finder keeps (indexed as it saves them), not new photos.
                if (!pf_is_media_file($path, $videos) || pf_in_originals($path) || self::isExcluded($path, $excludedSet)) continue;
                if (isset($known[pf_path_id(pf_norm_path($path))])) continue;
                if (!$fileInfo->isFile()) continue;
                $abs = pf_norm_path(realpath($path) ?: $path);
                $id = pf_path_id($abs);
                if (isset($known[$id])) continue;
                $size = (int)$fileInfo->getSize();
                $seen[$id] = $size;
                if ((self::$watchSeen[$id] ?? -1) === $size && $size > 0) {
                    $add[$abs] = [$id, $size, (int)$fileInfo->getMTime()];
                }
            }
        }
        self::$watchSeen = $seen;   // new files not added yet; forget ones that went away

        $metaBuffer = [];
        $added = 0;
        self::$lastWatchVideos = 0;
        foreach ($add as $abs => [$id, $size, $mtime]) {
            if (Db::upsertPending($id, $abs, $size, $mtime)) {
                $added++;
                if (Video::isVideo($abs)) self::$lastWatchVideos++;
                $metaBuffer[$abs] = $id;
                unset(self::$watchSeen[$id]);
            }
            if (count($metaBuffer) >= 50) { self::flushMetaBuffer($metaBuffer); $metaBuffer = []; }
        }
        if ($metaBuffer) self::flushMetaBuffer($metaBuffer);
        return $added;
    }

    /** New photos are described by themselves only while this few are waiting: a day of phone
     *  pictures, not a whole library (a fresh install, a big folder just added, a cleared
     *  index), which waits for Start indexing so the AI's cost is the user's call. */
    public const AUTO_DESCRIBE_MAX = 500;

    /** Start describing the new photos found by the folder watch or Scan folders, if an AI is
     *  set up and no more than AUTO_DESCRIBE_MAX are waiting. Returns whether it started. */
    public static function autoStart(array $settings): bool {
        if (Describer::fromSettings($settings)[0] === null) return false;
        $waiting = (int)Db::get()->query("SELECT COUNT(*) FROM images WHERE status = 'pending' AND description_manual = 0")->fetchColumn();
        if ($waiting > self::AUTO_DESCRIBE_MAX) return false;
        Db::workerSetActive(1);
        return true;
    }

    /** Lower-cased folder names to skip (Settings > Folders > Folder names to skip). */
    private static function excludedSet(array $excludedDirs): array {
        $set = [];
        foreach ($excludedDirs as $e) {
            $e = strtolower(trim((string)$e, " \t\n\r\0/\\"));
            if ($e !== '') $set[$e] = true;
        }
        return $set;
    }

    private static function isExcluded(string $path, array $excludedSet): bool {
        if (!$excludedSet) return false;
        foreach (preg_split('#[\\\\/]+#', $path) ?: [] as $seg) {
            if (isset($excludedSet[strtolower($seg)])) return true;
        }
        return false;
    }

    // ------------------------------------------------------------ a photo that kills the worker

    /** The photo the worker is reading, so that if PHP dies on it (a fatal error no catch sees,
     *  e.g. running out of memory) the next start knows which one. */
    private static function currentFile(): string { return PF_DATA . '/worker-current.json'; }

    /** How many worker deaths on the same photo before it is skipped. */
    public const CRASH_LIMIT = 2;

    /** At worker start: if the last run died while reading a photo, count it; on the
     *  CRASH_LIMIT-th death on that photo, set it aside so the rest of the queue goes on (before
     *  this, the worker restarted every two minutes and died on the same photo each time).
     *  A new photo is marked as an error (Settings > Errors lists it); a re-describe keeps its old
     *  description. Returns a line for the log, or null. */
    public static function recoverFromCrash(): ?string {
        $f = self::currentFile();
        if (!is_file($f)) return null;
        $m = json_decode((string)@file_get_contents($f), true);
        if (!is_array($m) || empty($m['id'])) { @unlink($f); return null; }
        $m['crashes'] = (int)($m['crashes'] ?? 0) + 1;
        $base = basename((string)($m['path'] ?? ''));
        if ($m['crashes'] < self::CRASH_LIMIT) {
            @file_put_contents($f, json_encode($m, JSON_UNESCAPED_SLASHES));
            return 'The last run stopped while reading ' . $base . '; trying it once more.';
        }
        @unlink($f);
        $msg = 'Photo Finder stopped while reading this photo ' . $m['crashes'] . ' times, so it was set aside. It may be damaged or too large.';
        $row = Db::getById((string)$m['id']);
        if ($row && ($row['status'] ?? '') === 'ok') Db::markRedescribeFailed((string)$m['id'], $msg);
        elseif ($row) Db::markError((string)$m['id'], $msg);
        return 'Set aside ' . $base . ': the worker stopped while reading it ' . $m['crashes'] . ' times.';
    }

    private static function markCurrent(string $id, string $path): void {
        $f = self::currentFile();
        $prev = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        $crashes = is_array($prev) && ($prev['id'] ?? '') === $id ? (int)($prev['crashes'] ?? 0) : 0;
        @file_put_contents($f, json_encode(['id' => $id, 'path' => $path, 'crashes' => $crashes, 'since' => time()], JSON_UNESCAPED_SLASHES));
    }

    private static function clearCurrent(): void { @unlink(self::currentFile()); }

    public static function scan(array $dirs, array $excludedDirs = [], bool $videos = true): array {
        $found = 0;
        $newFiles = 0;
        $skippedDirs = [];
        $excludedHits = 0;
        $metaGps = 0; $metaDate = 0; $metaFaces = 0;
        $metaBuffer = []; // path => id; flushed in chunks of 50 to ExifTool
        $excludedSet = self::excludedSet($excludedDirs);

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                $skippedDirs[] = $dir;
                continue;
            }
            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $dir,
                    FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS
                ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iter as $fileInfo) {
                if (!$fileInfo->isFile()) continue;
                $path = $fileInfo->getPathname();
                if (!pf_is_media_file($path, $videos) || pf_in_originals($path)) continue;   // Photo Finder's own (see watchFolders)
                // Skip if any segment of the path is in the exclude set
                if (self::isExcluded($path, $excludedSet)) { $excludedHits++; continue; }
                $found++;
                $abs = pf_norm_path(realpath($path) ?: $path);
                $id = pf_path_id($abs);
                if (Db::upsertPending($id, $abs, $fileInfo->getSize(), $fileInfo->getMTime())) {
                    $newFiles++;
                }
                $metaBuffer[$abs] = $id;
                if (count($metaBuffer) >= 50) {
                    $r = self::flushMetaBuffer($metaBuffer);
                    $metaGps += $r['gps']; $metaDate += $r['date']; $metaFaces += $r['faces'];
                    $metaBuffer = [];
                }
            }
        }
        if ($metaBuffer) {
            $r = self::flushMetaBuffer($metaBuffer);
            $metaGps += $r['gps']; $metaDate += $r['date']; $metaFaces += $r['faces'];
        }
        return [
            'found' => $found,
            'new_files' => $newFiles,
            'new_or_changed' => $newFiles, // legacy alias for older UI builds
            'skipped_dirs' => $skippedDirs,
            'excluded_hits' => $excludedHits,
            'meta_gps' => $metaGps,
            'meta_date' => $metaDate,
            'meta_faces' => $metaFaces,
        ];
    }

    /** Verbose per-photo lines: tags + faces + OCR (line 1), and date + GPS + dims (line 2).
     *  Each line is skipped if it would be empty, to keep the log scannable. */
    private static function logVerboseAnalysis(array $analysis, ?array $exif, int $w, int $h): void {
        $tags = isset($analysis['tags']) && is_array($analysis['tags']) ? $analysis['tags'] : [];
        $faces = $analysis['faces'] ?? [];
        if (!is_array($faces)) $faces = $faces ? [(string)$faces] : [];
        $ocr = trim((string)($analysis['text_in_image'] ?? ''));

        $line1 = [];
        if ($tags)  $line1[] = 'tags: ' . implode(', ', array_slice($tags, 0, 12))
                              . (count($tags) > 12 ? ' (+' . (count($tags) - 12) . ')' : '');
        if ($faces) $line1[] = 'people: ' . implode(', ', $faces);
        if ($ocr !== '') {
            $shortOcr = mb_strlen($ocr) > 80 ? mb_substr($ocr, 0, 80) . '…' : $ocr;
            $line1[] = 'OCR: "' . $shortOcr . '"';
        }
        if ($line1) pf_log('      ' . implode(' · ', $line1));

        $line2 = [];
        if (!empty($exif['taken_at'])) $line2[] = '📅 ' . str_replace('T', ' ', (string)$exif['taken_at']);
        if (!empty($exif['lat']) && !empty($exif['lon'])) {
            $line2[] = sprintf('📍 %.4f, %.4f', (float)$exif['lat'], (float)$exif['lon']);
        }
        if ($w > 0 && $h > 0) $line2[] = sprintf('📐 %d×%d', $w, $h);
        if ($line2) pf_log('      ' . implode(' · ', $line2));
    }

    /** Refresh GPS / capture date / face names for the given [path => id] map,
     *  via a single ExifTool batch call. Updates the DB in place.
     *  Never touches description/tags/status — Claude is NOT called here. */
    private static function flushMetaBuffer(array $idByPath): array {
        if (!$idByPath) return ['gps' => 0, 'date' => 0, 'faces' => 0];
        $gps = 0; $date = 0; $faces = 0;
        $exif = Exif::extractBatch(array_keys($idByPath));
        foreach ($exif as $path => $e) {
            $id = $idByPath[$path] ?? null;
            if (!$id) continue;
            if ($e['lat'] !== null || $e['alt'] !== null || $e['taken_at']) {
                Db::updateExif($id, $e['lat'], $e['lon'], $e['alt'], $e['taken_at']);
                if ($e['lat'] !== null) $gps++;
                if ($e['taken_at']) $date++;
            }
            // Only overwrite faces when the file actually has named regions —
            // an empty result must not clobber manually-entered names from the editor.
            if (!empty($e['faces'])) {
                Db::updateMetaFaces($id, $e['faces']);
                $faces++;
            }
        }
        return ['gps' => $gps, 'date' => $date, 'faces' => $faces];
    }

    /** Remove already-indexed photos that match the current excluded_dirs.
     *  Returns the number of rows removed. */
    public static function purgeExcluded(array $excludedDirs): int {
        if (!$excludedDirs) return 0;
        $excludedSet = [];
        foreach ($excludedDirs as $e) {
            $e = strtolower(trim((string)$e, " \t\n\r\0/\\"));
            if ($e !== '') $excludedSet[$e] = true;
        }
        if (!$excludedSet) return 0;

        $pdo = Db::get();
        $toDelete = [];
        $rows = $pdo->query('SELECT id, path FROM images')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            foreach (preg_split('#[\\\\/]+#', $r['path']) ?: [] as $seg) {
                if (isset($excludedSet[strtolower($seg)])) {
                    $toDelete[] = $r['id'];
                    break;
                }
            }
        }
        if (!$toDelete) return 0;

        $pdo->beginTransaction();
        $chunks = array_chunk($toDelete, 200);
        foreach ($chunks as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $pdo->prepare("DELETE FROM images_fts WHERE id IN ($placeholders)")->execute($chunk);
            $pdo->prepare("DELETE FROM images WHERE id IN ($placeholders)")->execute($chunk);
        }
        $pdo->commit();
        return count($toDelete);
    }

    private static function hasDescription(?array $analysis): bool {
        return $analysis !== null && trim((string)($analysis['description'] ?? '')) !== '';
    }

    public static function processBatch(array $settings, int $limit): array {
        [$client, $why] = Describer::fromSettings($settings);
        if ($client === null) {
            return ['processed' => 0, 'errors' => 0, 'message' => $why, 'needs_setup' => true];
        }
        $maxDim = (int)$settings['max_image_dim'];
        $label = $client->label();

        // Videos wait while video support is off, or FFmpeg could not be downloaded in the last hour.
        $videosOk = !empty($settings['videos']) && (Video::ready() || Video::setupDue());
        $items = Db::nextPending($limit, $videosOk);
        $processed = 0;
        $errors = 0;
        $messages = [];

        foreach ($items as $item) {
            $id = $item['id'];
            $path = $item['path'];
            $base = basename($path);
            $isVideo = ($item['media'] ?? 'photo') === 'video' || Video::isVideo($path);
            if ($isVideo && !Video::ready()) {
                if (!$videosOk) continue;
                // The first video: FFmpeg is downloaded once (Settings > Photo folders shows it).
                pf_log('Setting up video support: downloading FFmpeg ' . Video::FFMPEG['version'] . ' (' . round(Video::FFMPEG['bytes'] / 1048576) . ' MB, once)...');
                try {
                    Video::setup();
                    pf_log('  ✓ video support ready');
                } catch (Throwable $se) {
                    pf_log('  ✗ ' . $se->getMessage() . ' Videos wait; trying again in an hour.');
                    $videosOk = false;
                    continue;
                }
            }
            try {
                if (!is_file($path)) {
                    Db::markError($id, 'File missing: ' . $path);
                    pf_log('  ✗ ' . $base . ': file missing');
                    $errors++;
                    continue;
                }
                pf_log('→ analyzing ' . $base . ' with ' . $label);
                self::markCurrent($id, $path);
                $t0 = microtime(true);
                // A video goes to the AI as one picture of four of its frames (Video::sheet).
                $prepped = $isVideo ? Video::prepareForApi($id, $path, $maxDim) : Thumb::prepareForApi($path, $maxDim);
                // Who the user named in it (People) and where it was taken (Places, from its GPS):
                // the description uses their names and the place.
                $place = '';
                try { $place = Places::forPhoto($id); } catch (Throwable $e) { pf_log('  (place not looked up: ' . $e->getMessage() . ')'); }
                // And the owner's pets that can be in it (Pets, by its year): named only when they match.
                $pets = [];
                try { $pets = Pets::forPhoto($id, $settings); } catch (Throwable $e) { pf_log('  (pets not read: ' . $e->getMessage() . ')'); }
                $analysis = $client->analyzeImage($prepped['bytes'], $isVideo ? [] : Db::peopleForPrompt($id), $isVideo, $place, $pets);
                if (trim((string)($analysis['description'] ?? '')) === '') {
                    throw new RuntimeException('The AI returned an empty description.');
                }
                // The photo's own size, not the (smaller) copy the AI was sent: Clean up's Small
                // list, its best-copy choice and Enlarge go by it.
                Db::markIndexed($id, $analysis, $prepped['full_width'], $prepped['full_height'], $label);
                if ($isVideo) Db::setVideoInfo($id, $prepped['duration'], $prepped['codec']);
                $e = Exif::extractBatch([$path])[$path] ?? null;
                if ($e) Db::updateExif($id, $e['lat'], $e['lon'], $e['alt'], $e['taken_at']);
                if ($isVideo) {
                    // A browser cannot play this one as it is (.avi, HEVC...): make the playback copy
                    // now, so the viewer plays it at once. Its failure never fails the video.
                    if (Video::needsPlayCopy($path, $prepped['codec'])) {
                        try {
                            $tc = microtime(true);
                            Video::makePlayCopy($id, $path);
                            pf_log('  ▶ playback copy made (' . round(microtime(true) - $tc, 1) . 's)');
                        } catch (Throwable $pe) {
                            pf_log('  (playback copy not made for ' . $base . ': ' . $pe->getMessage() . ')');
                        }
                    }
                } else {
                    Thumb::ensureThumb($id, $path);
                    // Clean up: measure sharpness, exposure and the duplicate hashes from the new
                    // thumbnail (local, no AI). It must never fail the photo.
                    try {
                        Cleanup::analyzeAndStore($id);
                    } catch (Throwable $ce) {
                        pf_log('  (clean-up analysis skipped for ' . $base . ': ' . $ce->getMessage() . ')');
                    }
                }
                $desc = (string)($analysis['description'] ?? '');
                if (mb_strlen($desc) > 100) $desc = mb_substr($desc, 0, 100) . '…';
                pf_log('  ✓ ' . $base . ' (' . round(microtime(true) - $t0, 1) . 's): ' . $desc);
                self::logVerboseAnalysis($analysis, $e, $prepped['width'], $prepped['height']);
                $processed++;
            } catch (Throwable $e) {
                if (($item['status'] ?? '') === 'ok') {
                    Db::markRedescribeFailed($id, $e->getMessage());   // keeps the old description
                } else {
                    Db::markError($id, $e->getMessage());
                }
                pf_log('  ✗ ' . $base . ': ' . $e->getMessage());
                $errors++;
                $messages[] = $base . ': ' . $e->getMessage();
            }
            self::clearCurrent();
        }
        return [
            'processed' => $processed,
            'errors' => $errors,
            'messages' => $messages,
        ];
    }
}
