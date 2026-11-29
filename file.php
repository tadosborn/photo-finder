<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/Db.php';
require_once __DIR__ . '/lib/Video.php';

$id = preg_replace('/[^a-f0-9]/i', '', (string)($_GET['id'] ?? ''));
if (!$id) { http_response_code(400); exit; }

$row = Db::getById($id);
if (!$row || !is_file($row['path'])) { http_response_code(404); exit; }

$settings = pf_load_settings();
if (!pf_path_inside_roots($row['path'], $settings['photo_dirs'])) {
    http_response_code(403); exit;
}

$file = $row['path'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$type = pf_mime_for_ext($ext);
// ?play=1: a video's playback copy (H.264 MP4) for one a browser cannot play as it is.
if (!empty($_GET['play'])) {
    $file = Video::playPath($id);
    if (!is_file($file)) { http_response_code(404); exit; }
    $type = 'video/mp4';
}

$size = filesize($file);
header('Content-Type: ' . $type);
header('Cache-Control: public, max-age=3600');
header('Content-Disposition: inline; filename="' . basename($row['path']) . '"');
header('Accept-Ranges: bytes');

// Byte ranges: a video player asks for parts of the file as it plays and seeks.
$start = 0; $end = $size - 1;
if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
    else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
}
header('Content-Length: ' . ($end - $start + 1));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;

$fh = fopen($file, 'rb');
if (!$fh) exit;
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh) && !connection_aborted()) {
    $chunk = fread($fh, (int)min(1048576, $left));
    if ($chunk === false || $chunk === '') break;
    echo $chunk;
    $left -= strlen($chunk);
    flush();
}
fclose($fh);
