<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/Db.php';
require_once __DIR__ . '/lib/Thumb.php';
require_once __DIR__ . '/lib/Video.php';

$id = preg_replace('/[^a-f0-9]/i', '', (string)($_GET['id'] ?? ''));
if (!$id) { http_response_code(400); exit; }

$row = Db::getById($id);
if (!$row || !is_file($row['path'])) { http_response_code(404); exit; }

$settings = pf_load_settings();
if (!pf_path_inside_roots($row['path'], $settings['photo_dirs'])) {
    http_response_code(403); exit;
}

if (($row['media'] ?? 'photo') === 'video' || Video::isVideo($row['path'])) {
    // A video: its poster (a frame the worker took), large for the viewer (?poster=1) or as the
    // gallery thumbnail. Made again from the video if it went missing.
    $poster = Video::posterPath($id);
    if (!is_file($poster) && Video::ready()) {
        try {
            if (!is_dir(dirname($poster))) @mkdir(dirname($poster), 0777, true);
            $d = (float)($row['duration'] ?? 0);
            Video::frame($row['path'], $d > 1 ? 0.1 * $d : 0, $poster, 1280);
        } catch (Throwable $e) { /* below: not found */ }
    }
    if (!is_file($poster)) { http_response_code(404); exit; }
    $out = !empty($_GET['poster']) ? $poster : Thumb::ensureThumb($id, $poster);
    if (!$out) { http_response_code(500); exit; }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=86400');
    readfile($out);
    exit;
}

// ?screen=<px>: a copy the size of the screen (the slideshow), not the gallery thumbnail.
$side = (int)($_GET['screen'] ?? 0);
$thumb = $side > 0 ? Thumb::ensureScreen($id, $row['path'], min(3840, $side)) : Thumb::ensureThumb($id, $row['path']);
if (!$thumb) { http_response_code(500); exit; }

header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=86400');
readfile($thumb);
