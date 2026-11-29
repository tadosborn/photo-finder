<?php
declare(strict_types=1);

// Photo Finder background indexing worker.
// Runs in the signed-in user's context (scheduled task PhotoFinderWorker).
// Watches the SQLite DB for indexing requests from the web UI (Apache),
// processes them, and writes results back. The AI backend and its key come from Settings.

require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/Db.php';
require_once __DIR__ . '/lib/Indexer.php';
require_once __DIR__ . '/lib/KeptFiles.php';

ini_set('memory_limit', '512M');

function log_line(string $msg): void {
    $stamp = date('Y-m-d H:i:s');
    echo "[{$stamp}] {$msg}\n";
    pf_log($msg);
}

function trim_worker_log(): void {
    $f = PF_DATA . '/worker.log';
    if (!is_file($f) || filesize($f) < 2_000_000) return;
    $lines = file($f) ?: [];
    file_put_contents($f, implode('', array_slice($lines, -2000)));
}

log_line('Worker starting. PID=' . getmypid());
Db::get();
Db::workerHeartbeat('worker started');
// The last run may have died on a photo (a fatal error no catch sees): count it, and set the
// photo aside on the second death so it cannot stop the queue.
$recovered = Indexer::recoverFromCrash();
if ($recovered !== null) log_line($recovered);
// 1.0.25: kept originals and saved versions move from beside the photos into Originals folders.
try {
    $movedKept = KeptFiles::migrate();
    if ($movedKept !== null) log_line($movedKept);
} catch (Throwable $e) {
    log_line('Moving kept originals into Originals folders failed: ' . $e->getMessage());
}
// 1.0.27: photos a naming in People reached only part way (their People line, search and
// description): put right, and described again with the names.
try {
    require_once __DIR__ . '/lib/People.php';
    $healed = People::healNames();
    if ($healed) log_line("People: brought the names up to date in $healed " . ($healed === 1 ? 'photo' : 'photos') . '; they will be described again with them.');
} catch (Throwable $e) {
    log_line('Bringing the names in People up to date failed: ' . $e->getMessage());
}
// 1.0.29: where each photo with GPS was taken (Places): town, state and country, looked up on
// this PC; then searched, shown, embedded and written into its description.
function name_places(int $max): void {
    try {
        $n = Places::fill($max);
        if ($n) log_line("Places: named where $n " . ($n === 1 ? 'photo was' : 'photos were') . ' taken; they will be described again with the place (Start indexing) and embedded with it.');
    } catch (Throwable $e) {
        log_line('Naming places failed: ' . $e->getMessage());
    }
}
name_places(100000);

$idleSleep = 2;
$lastSettingsLoad = 0;
$settings = pf_load_settings();
$consecutiveErrors = 0;
$lastWatch = 0;
$lastPlaces = time();

while (true) {
    $now = time();

    if ($now - $lastSettingsLoad > 30) {
        $settings = pf_load_settings();
        $lastSettingsLoad = $now;
    }

    // New photos in the photo folders (the phone's camera roll syncing into OneDrive) are added
    // and described without anyone clicking Scan folders (Settings > Folders can turn it off).
    if (!empty($settings['watch_folders']) && $now - $lastWatch >= Indexer::WATCH_SECONDS) {
        $lastWatch = $now;
        try {
            $added = Indexer::watchFolders($settings['photo_dirs'] ?? [], $settings['excluded_dirs'] ?? [], !empty($settings['videos']));
            if ($added > 0) {
                // Describe them now, unless no AI is set up yet (the page asks for one) or a whole
                // library is waiting (Start indexing, so the cost is the user's call).
                $started = Indexer::autoStart($settings);
                log_line('Found ' . Indexer::newItemsText($added, Indexer::$lastWatchVideos) . ' in your photo folders.'
                    . ($started ? '' : ' They wait for Start indexing (more than ' . Indexer::AUTO_DESCRIBE_MAX . ' to describe, or no AI set up).'));
            }
        } catch (Throwable $e) {
            log_line('Looking for new photos failed: ' . $e->getMessage());
        }
    }
    // Photos whose GPS arrived or changed since: named every minute.
    if ($now - $lastPlaces >= 60) {
        $lastPlaces = $now;
        name_places(500);
    }

    $status = Db::workerStatus();

    if (!$status['active']) {
        Db::workerHeartbeat();
        sleep($idleSleep);
        continue;
    }

    $batchSize = max(1, min(25, (int)($settings['batch_size'] ?? 10)));
    Db::workerHeartbeat('starting batch of ' . $batchSize . ' images...');
    try {
        $r = Indexer::processBatch($settings, $batchSize);
    } catch (Throwable $e) {
        log_line('FATAL processBatch: ' . $e->getMessage());
        Db::workerHeartbeat('error: ' . substr($e->getMessage(), 0, 200), 0, 1);
        $consecutiveErrors++;
        if ($consecutiveErrors >= 5) {
            log_line('Too many consecutive errors. Deactivating.');
            Db::workerSetActive(0);
            $consecutiveErrors = 0;
        }
        sleep(5);
        continue;
    }

    if (!empty($r['message'])) {
        log_line('Batch message: ' . $r['message']);
        // "setup-required:" makes the page show the Choose-a-provider banner.
        Db::workerHeartbeat((!empty($r['needs_setup']) ? 'setup-required: ' : '') . $r['message'], 0, $r['errors']);
        Db::workerSetActive(0);
        $consecutiveErrors = 0;
        continue;
    }

    // A rejected key fails every photo: stop at once with a status the page can show.
    $authErr = false;
    if ($r['errors'] > 0 && !empty($r['messages'])) {
        foreach ($r['messages'] as $m) {
            if (stripos($m, 'not logged in') !== false
                || stripos($m, 'please run /login') !== false
                || stripos($m, 'unauthorized') !== false
                || stripos($m, 'key was rejected') !== false
                || stripos($m, 'HTTP 401') !== false) {
                $authErr = true;
                break;
            }
        }
    }
    if ($authErr) {
        log_line('The AI service rejected the API key. Stopping until Settings are fixed.');
        Db::workerHeartbeat('setup-required: the AI service rejected the API key. Check it in Settings.', 0, $r['errors']);
        Db::workerSetActive(0);
        $consecutiveErrors = 0;
        continue;
    }

    if ($r['processed'] === 0 && $r['errors'] === 0) {
        log_line('No pending work. Going idle.');
        Db::workerHeartbeat('idle: nothing to index', 0, 0);
        Db::workerSetActive(0);
        $consecutiveErrors = 0;
        sleep($idleSleep);
        continue;
    }

    $stats = Db::stats();
    $msg = sprintf('batch: +%d processed, +%d errors. Pending=%d',
        $r['processed'], $r['errors'], $stats['pending']);
    log_line($msg);
    Db::workerHeartbeat($msg, $r['processed'], $r['errors']);
    $consecutiveErrors = ($r['processed'] > 0) ? 0 : ($consecutiveErrors + 1);

    if ($consecutiveErrors >= 5) {
        log_line('5 batches with no progress. Pausing.');
        Db::workerSetActive(0);
        $consecutiveErrors = 0;
    }

    trim_worker_log();
}
