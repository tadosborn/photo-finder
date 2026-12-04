<?php
declare(strict_types=1);

require_once __DIR__ . '/util.php';
require_once __DIR__ . '/version.php';   // PF_VERSION (user agent); deblur-setup.php loads nothing else that defines it
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Exif.php';
require_once __DIR__ . '/Exporter.php';
require_once __DIR__ . '/Thumb.php';
require_once __DIR__ . '/Enhance.php';
require_once __DIR__ . '/Fixes.php';

/**
 * Fix blur and Enlarge: a sharper, or a larger, version of a photo, on this PC or with Google's Gemini.
 *
 * Kinds of result (KINDS), each a background job of its own:
 *   local     Fix blur on this PC: the NAFNet deblurring model (MIT licence, from OpenCV's model
 *             zoo) on ONNX Runtime, run by deblur.py under its own Python. Good on camera shake
 *             and motion blur; it cannot bring back a photo that is out of focus. About 2 minutes
 *             per 3 MP photo on a typical processor.
 *   cloud     Fix blur with Gemini image editing (Interactions API) and the user's own Google AI
 *             key. The model redraws the photo, so faces and text can come out different. It
 *             sends the photo to Google and costs a few cents (billed by Google).
 *   chain     Two steps: Gemini works on the 'local' result instead of the original.
 *   up_local  Enlarge on this PC, 4x (2x for photos over ENLARGE_X4_SIDE): Real-ESRGAN General
 *             x4v3 (BSD-3-Clause) on the same runtime, run by enlarge.py. Seconds per photo.
 *   up_cloud  Enlarge with Gemini, redrawn at 2K.
 *
 * The on-PC runtime (Python embeddable, onnxruntime, numpy, Pillow and the NAFNet model, about
 * 139 MB) is downloaded on first use into data/deblur; the enlarging model (UPSCALE, 4 MB) when
 * Enlarge is first used. Every file is checked against the SHA-256 pinned here.
 *
 * Each job is deblur-job.php in the background, started through ShellExecute (pf-helper
 * "launch", as pull-model.php is) so it inherits none of the web server's handles; it keeps
 * going when the window is closed and is independent of every other photo's jobs. The work on
 * this PC runs at idle priority, so the app and everything else stay responsive. A job writes
 * its state to data/deblur/jobs/<id>-<kind>.json and its result to <id>-<kind>.jpg, then saves
 * the result as "<name> (<SUFFIX>).jpg" beside the original (with the original's metadata,
 * indexed like an Enhance copy). The page polls status() and shows every version side by side;
 * "Replace the original" puts the chosen one in the original's place (the original, and that
 * version's now-duplicate copy, go to the Recycle Bin).
 *
 * On this PC the pixels stay in the file's stored orientation (no EXIF rotation is applied) and
 * the result carries the original's Orientation tag, so it shows the right way up and the tag,
 * copied along on save, stays right. Gemini is sent the photo upright and its result is saved
 * with Orientation 1.
 */
final class Deblur {
    public const PACK_VERSION = 1;
    /** The on-PC runtime, pinned. 'kind': python = embeddable zip, wheel = unpacked into site-packages. */
    public const PACK = [
        ['name' => 'Python 3.13.14', 'kind' => 'python', 'file' => 'python-3.13.14-embed-amd64.zip', 'size' => 10964839,
         'url' => 'https://www.python.org/ftp/python/3.13.14/python-3.13.14-embed-amd64.zip',
         'sha256' => '90b4e5b9898b72d744650524bff92377c367f44bd5fbd09e3148656c080ad907'],
        ['name' => 'ONNX Runtime 1.32.0', 'kind' => 'wheel', 'file' => 'onnxruntime-1.32.0-cp313-cp313-win_amd64.whl', 'size' => 16697937,
         'url' => 'https://files.pythonhosted.org/packages/6f/ee/a776ccc71ba54de3739c20c7c815d9695c55db1d08e2b3c621452676c23f/onnxruntime-1.32.0-cp313-cp313-win_amd64.whl',
         'sha256' => 'c7f9aa98036ba2a47aa041a4a8c6d0a1f7bfe1bde44c131dcd15ce334f2f148d'],
        ['name' => 'NumPy 2.5.5', 'kind' => 'wheel', 'file' => 'numpy-2.5.5-cp313-cp313-win_amd64.whl', 'size' => 12573354,
         'url' => 'https://files.pythonhosted.org/packages/45/74/bb9161943fb65caf24e4bb04c788f5c7815e6cb78ac595e7f46781033c82/numpy-2.5.5-cp313-cp313-win_amd64.whl',
         'sha256' => 'e0608d1585557b68dcb6a70a41654f7536567960afad79d91752d2863b242b68'],
        ['name' => 'Pillow 13.0.0', 'kind' => 'wheel', 'file' => 'pillow-13.0.0-cp313-cp313-win_amd64.whl', 'size' => 7284777,
         'url' => 'https://files.pythonhosted.org/packages/d7/ed/1b16fb66a37e1b9e41370b93b2c614c7da761a5b2a41dc333f7af4639962/pillow-13.0.0-cp313-cp313-win_amd64.whl',
         'sha256' => '9dda0788a9932776a75d8bcc020076edc308ce2508b51f6739a45e3158b3fc42'],
        ['name' => 'NAFNet deblurring model', 'kind' => 'model', 'file' => 'deblurring_nafnet_2025may.onnx', 'size' => 91736251,
         'url' => 'https://huggingface.co/opencv/deblurring_nafnet/resolve/main/deblurring_nafnet_2025may.onnx',
         'sha256' => '07263f416febecce10193dd648e950b22e397cf521eedab1a114ef77b2bc9587'],
    ];
    /** People (lib/People.php, faces.py): OpenCV model zoo's face detector (YuNet, MIT) and face
     *  recogniser (SFace, Apache 2.0), installed beside the runtime in runtime/faces. */
    public const FACES = [
        ['name' => 'YuNet face detection model', 'kind' => 'face', 'file' => 'face_detection_yunet_2023mar.onnx', 'size' => 232589,
         'url' => 'https://huggingface.co/opencv/face_detection_yunet/resolve/main/face_detection_yunet_2023mar.onnx',
         'sha256' => '8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4'],
        ['name' => 'SFace face recognition model', 'kind' => 'face', 'file' => 'face_recognition_sface_2021dec.onnx', 'size' => 38696353,
         'url' => 'https://huggingface.co/opencv/face_recognition_sface/resolve/main/face_recognition_sface_2021dec.onnx',
         'sha256' => '0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79'],
    ];
    /** The enlarging model (Qualcomm AI Hub's ONNX export of Real-ESRGAN General x4v3): a zip
     *  holding the .onnx and its weights (.data), which must stay side by side. */
    public const UPSCALE = ['name' => 'Real-ESRGAN enlarging model', 'kind' => 'upscale', 'file' => 'real_esrgan_general_x4v3-onnx-float.zip', 'size' => 4541448,
        'url' => 'https://qaihub-public-assets.s3.us-west-2.amazonaws.com/qai-hub-models/models/real_esrgan_general_x4v3/releases/v0.67.0/real_esrgan_general_x4v3-onnx-float.zip',
        'sha256' => '4f3619c89eb0727ff9170b977578d160fa4d696680a0cac4c7f870b52973033b'];
    /** 'color' and 'fixed' come only from a batch (runBatch): a batch's colour correction and its
     *  "all fixes" version. A batch's blur removal and enlargement are 'local' and 'up_local'. */
    public const KINDS = ['local', 'cloud', 'chain', 'up_local', 'up_cloud', 'color', 'up_local_2x', 'fixed', 'fixed_2x', 'seedvr', 'topaz'];
    /** The kinds a batch makes ('_2x': the 2x size of a 4x enlargement, for the AI to choose between). */
    public const BATCH_KINDS = ['local', 'color', 'up_local_2x', 'up_local', 'fixed_2x', 'fixed', 'cloud', 'seedvr', 'topaz', 'chain', 'up_cloud'];
    /** How a batch fixes blur and enlarges: on this PC (free), on this PC then cloud AI (both kept,
     *  to compare), or cloud AI only. Colour correction is always on this PC. */
    public const BATCH_ENGINES = ['local', 'chain', 'cloud', 'quick'];
    private const CLOUD_KINDS = ['cloud', 'chain', 'up_cloud', 'seedvr', 'topaz'];
    /** fal.ai services a Quick batch can add (lib/Fal.php), each a version of its own: SeedVR2 on photos
     *  up to SEEDVR_MAX_PIXELS (enlarged to about SEEDVR_LONG_SIDE px; above that size it distorted faces
     *  in testing), Topaz Recover on photos over 2K (it keeps the size; Gemini would return them smaller).
     *  Prices: fal.ai's model pages, Nov 2026. */
    public const FAL_SERVICES = [
        'seedvr' => ['model' => 'fal-ai/seedvr/upscale/image', 'label' => 'SeedVR2', 'price_mp' => 0.001],
        'topaz'  => ['model' => 'topaz/restore/image', 'label' => 'Topaz Recover', 'price_4mp' => 0.08],
    ];
    public const SEEDVR_MAX_PIXELS = 3_200_000;
    public const SEEDVR_LONG_SIDE = 2400;
    public const SUFFIX = ['local' => 'deblurred', 'cloud' => 'restored', 'chain' => 'deblurred, restored',
                           'up_local' => 'enlarged', 'up_cloud' => 'AI enlarged', 'color' => 'enhanced', 'up_local_2x' => 'enlarged 2x',
                           'fixed' => 'fixed', 'fixed_2x' => 'fixed 2x', 'seedvr' => 'SeedVR2', 'topaz' => 'Topaz'];
    /** Enlarge takes photos up to ENLARGE_MAX_SIDE px on the long side: 4x up to ENLARGE_X4_SIDE,
     *  2x above it, so a result is at most 4800 px (and the job's memory stays near 300 MB). */
    public const ENLARGE_MAX_SIDE = 2400;
    public const ENLARGE_X4_SIDE = 1200;
    /** Gemini draws "2K" pictures (2048 px for a square one; 2400 × 1792 for 4:3, as it returned
     *  for real photos): only photos under 2048 px on the long side gain from its enlargement. */
    public const CLOUD_ENLARGE_SIDE = 2048;
    /** Gemini's 2K pictures are 4.2-4.3 MP (2528 x 1696 for 3:2, 2400 x 1792 for 4:3, 2752 x 1536 for
     *  16:9, 2048 x 2048 for 1:1): a photo with more pixels would come back smaller. Such photos are
     *  "over 2K": batches leave them out of cloud AI (the user chooses them one by one in Compare, where
     *  they are sent at 4K if the model offers it), and a batch never replaces an original with a
     *  smaller version by itself. */
    public const CLOUD_2K_PIXELS = 4_300_000;
    /** The largest side sent to Gemini for a 4K picture. */
    private const CLOUD_MAX_SIDE_4K = 4096;

    /** Gemini image-editing models offered in Settings (prices from Google's pricing page, Nov 2026). */
    public const GEMINI_MODELS = [
        'gemini-nano-banana-2.1' => ['label' => 'Nano Banana 2.1, 2K', 'size' => '2K', 'cost' => 'about $0.05 per photo', 'price' => 0.05,
            // For a photo over 2K (CLOUD_2K_PIXELS), chosen in Compare: 4K, $0.113 per picture (Google's pricing page, Nov 2026).
            'large' => ['label' => 'Nano Banana 2.1, 4K', 'size' => '4K', 'cost' => 'about $0.11 per photo, at 4K', 'price' => 0.113]],
        'gemini-3.1-flash-lite-image' => ['label' => 'Nano Banana 2 Lite, 1K (cheaper, smaller)', 'size' => '1K', 'cost' => 'about $0.03 per photo', 'price' => 0.03],
    ];
    public const GEMINI_DEFAULT = 'gemini-nano-banana-2.1';
    public const GEMINI_URL = 'https://generativelanguage.googleapis.com/v1beta/interactions';
    private const GEMINI_RATIOS = ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'];
    private const CLOUD_MAX_SIDE = 3072;
    private const KEEP = 'Keep everything else exactly the same: the same people, faces, expressions, poses, clothing, '
        . 'objects, text, colours, lighting, framing and composition. Do not add, remove or restyle anything.';
    private const PROMPTS = [
        'cloud' => 'Restore this photo: remove the blur from camera shake, motion or focus so it looks sharp and '
            . 'natural, as if the picture had been taken correctly. ' . self::KEEP,
        'chain' => 'This photo has already been partly deblurred. Finish restoring it: remove any blur that remains '
            . 'and any halos, ringing or smeared texture left by the earlier sharpening, so it looks sharp and '
            . 'natural, as if the picture had been taken correctly. ' . self::KEEP,
        'up_cloud' => 'This is a small, low-resolution photo. Redraw it at a higher resolution: sharp and natural, '
            . 'with fine detail in faces, hair, fabric and textures, and without blur, noise, pixelation or JPEG '
            . 'compression blocks. ' . self::KEEP,
    ];

    // ---- Paths ----

    public static function dir(): string { return PF_DATA . '/deblur'; }
    public static function packDir(): string { return self::dir() . '/runtime'; }
    private static function jobsDir(): string { return self::dir() . '/jobs'; }
    private static function setupFile(): string { return self::dir() . '/setup.json'; }
    public static function python(): string { return self::packDir() . '/python/python.exe'; }
    public static function model(): string { return self::packDir() . '/model/' . self::PACK[4]['file']; }
    public static function jobFile(string $id, string $kind, string $ext): string {
        return self::jobsDir() . '/' . $id . '-' . $kind . '.' . $ext;
    }
    public static function packBytes(): int { return array_sum(array_column(self::PACK, 'size')); }
    private static function upscaleDir(): string { return self::packDir() . '/upscale'; }
    public static function upscaleModel(): string {
        return self::upscaleDir() . '/real_esrgan_general_x4v3-onnx-float/real_esrgan_general_x4v3_onnx/real_esrgan_general_x4v3.onnx';
    }

    // ---- The on-PC runtime ----

    public static function isReady(): bool {
        $r = json_decode((string)@file_get_contents(self::packDir() . '/ready.json'), true);
        return is_array($r) && ($r['version'] ?? 0) === self::PACK_VERSION && is_file(self::python()) && is_file(self::model());
    }

    private static function upscaleInstalled(): bool {
        $r = json_decode((string)@file_get_contents(self::upscaleDir() . '/ready.json'), true);
        return is_array($r) && ($r['sha256'] ?? '') === self::UPSCALE['sha256'] && is_file(self::upscaleModel());
    }

    /** Enlarge on this PC: the runtime and the enlarging model. */
    public static function isUpscaleReady(): bool { return self::isReady() && self::upscaleInstalled(); }

    public static function facesDir(): string { return self::packDir() . '/faces'; }
    private static function facesInstalled(): bool {
        foreach (self::FACES as $m) {
            if (!is_file(self::facesDir() . '/' . $m['file']) || filesize(self::facesDir() . '/' . $m['file']) !== $m['size']) return false;
        }
        return true;
    }
    /** People on this PC: the runtime and the two face models. */
    public static function isFacesReady(): bool { return self::isReady() && self::facesInstalled(); }

    /** What a setup for 'deblur' (the runtime), 'enlarge' (the runtime and the enlarging model) or
     *  'faces' (the runtime and the face models) still has to download. */
    private static function setupItems(string $which): array {
        $items = self::isReady() ? [] : self::PACK;
        if ($which === 'enlarge' && !self::upscaleInstalled()) $items[] = self::UPSCALE;
        if ($which === 'faces' && !self::facesInstalled()) array_push($items, ...self::FACES);
        return $items;
    }

    public static function setupBytes(string $which): int {
        return array_sum(array_column(self::setupItems($which), 'size'));
    }

    public static function setupStatus(): ?array {
        $s = json_decode((string)@file_get_contents(self::setupFile()), true);
        if (!is_array($s)) return null;
        if (empty($s['done']) && empty($s['error']) && ($s['updated'] ?? 0) < time() - 120) {
            $s['error'] = 'The download stopped. Try again.';
        }
        return $s;
    }

    /** $which: 'deblur' (the runtime) or 'enlarge' (the runtime, if missing, and the enlarging model). */
    public static function startSetup(string $which = 'deblur'): void {
        if (!in_array($which, ['deblur', 'enlarge', 'faces'], true)) throw new InvalidArgumentException('Unknown setup.');
        $bytes = self::setupBytes($which);
        if ($bytes === 0) return;
        $st = self::setupStatus();
        if ($st && empty($st['done']) && empty($st['error'])) throw new RuntimeException('The download is already running.');
        self::writeJson(self::setupFile(), ['status' => 'starting', 'which' => $which, 'done' => false, 'error' => '', 'got' => 0, 'total' => $bytes, 'updated' => time()]);
        self::launch(self::phpExe(), [self::win(PF_ROOT . '/deblur-setup.php'), self::win(PF_DATA), $which]);
    }

    /** Runs in deblur-setup.php: download, check and unpack what $which needs. A file already in
     *  PF_DEBLUR_CACHE (a folder) with the right SHA-256 is copied instead of downloaded. */
    public static function runSetup(string $which = 'deblur'): void {
        $items = self::setupItems($which);
        $total = array_sum(array_column($items, 'size'));
        $state = ['status' => 'downloading', 'which' => $which, 'done' => false, 'error' => '', 'got' => 0, 'total' => $total, 'file' => '', 'updated' => time()];
        $save = function () use (&$state): void { $state['updated'] = time(); self::writeJson(self::setupFile(), $state); };
        $dl = self::dir() . '/download';
        try {
            foreach ([$dl, self::packDir()] as $d) if (!is_dir($d) && !@mkdir($d, 0777, true)) throw new RuntimeException("Cannot create $d");
            $before = 0;
            foreach ($items as $f) {
                $state['file'] = $f['name'];
                $dest = $dl . '/' . $f['file'];
                if (!(is_file($dest) && hash_file('sha256', $dest) === $f['sha256'])) {
                    $cache = (string)getenv('PF_DEBLUR_CACHE');
                    $cached = $cache !== '' ? $cache . '/' . $f['file'] : '';
                    if ($cached !== '' && is_file($cached) && hash_file('sha256', $cached) === $f['sha256']) {
                        copy($cached, $dest);
                    } else {
                        self::download($f['url'], $dest, function (int $got) use (&$state, $before, $save): void {
                            $state['got'] = $before + $got;
                            if (time() !== $state['updated']) $save();
                        });
                    }
                    if (hash_file('sha256', $dest) !== $f['sha256']) {
                        @unlink($dest);
                        throw new RuntimeException($f['name'] . ' did not download correctly (checksum mismatch). Try again.');
                    }
                }
                $before += $f['size'];
                $state['got'] = $before;
                $save();
            }
            $state['status'] = 'installing';
            $save();
            $rt = self::packDir();
            $kinds = array_column($items, 'kind');
            if (in_array('python', $kinds, true)) {
                if (is_dir($rt . '/python')) self::rmTree($rt . '/python');
                @mkdir($rt . '/model', 0777, true);
                foreach (self::PACK as $f) {
                    $src = $dl . '/' . $f['file'];
                    if ($f['kind'] === 'python') self::unzip($src, $rt . '/python');
                    elseif ($f['kind'] === 'wheel') self::unzip($src, $rt . '/python/Lib/site-packages');
                    elseif (!copy($src, self::model())) throw new RuntimeException('Could not install the model.');
                }
                // The embeddable Python only searches the folders its ._pth file lists.
                $pth = glob($rt . '/python/python3*._pth')[0] ?? null;
                if (!$pth) throw new RuntimeException('Python did not unpack correctly.');
                if (!str_contains((string)file_get_contents($pth), 'Lib\\site-packages')) file_put_contents($pth, "Lib\\site-packages\n", FILE_APPEND);
                self::writeJson($rt . '/ready.json', ['version' => self::PACK_VERSION, 'installed' => time()]);
            }
            if (in_array('upscale', $kinds, true)) {
                if (is_dir(self::upscaleDir())) self::rmTree(self::upscaleDir());
                self::unzip($dl . '/' . self::UPSCALE['file'], self::upscaleDir());
                if (!is_file(self::upscaleModel())) throw new RuntimeException('The enlarging model did not unpack correctly.');
                self::writeJson(self::upscaleDir() . '/ready.json', ['sha256' => self::UPSCALE['sha256'], 'installed' => time()]);
            }
            if (in_array('face', $kinds, true)) {
                @mkdir(self::facesDir(), 0777, true);
                foreach (self::FACES as $m) {
                    if (!copy($dl . '/' . $m['file'], self::facesDir() . '/' . $m['file'])) throw new RuntimeException('Could not install the ' . $m['name'] . '.');
                }
            }
            foreach ($items as $f) @unlink($dl . '/' . $f['file']);   // unpacked; the downloads are no longer needed
            $state['status'] = 'done';
            $state['done'] = true;
            $save();
        } catch (Throwable $e) {
            $state['error'] = $e->getMessage();
            $save();
        }
    }

    private static function download(string $url, string $dest, callable $progress): void {
        $fh = fopen($dest . '.part', 'wb');
        if (!$fh) throw new RuntimeException('Cannot write ' . $dest);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 120,
            CURLOPT_USERAGENT => 'PhotoFinder/' . PF_VERSION, CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => function ($c, $dlTotal, $dlNow) use ($progress) { $progress((int)$dlNow); return 0; },
        ]);
        pf_curl_tls($ch);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if (!$ok) { @unlink($dest . '.part'); throw new RuntimeException('Download failed (' . $err . '). Check the internet connection and try again.'); }
        @unlink($dest);
        rename($dest . '.part', $dest);
    }

    private static function unzip(string $zip, string $to): void {
        $z = new ZipArchive();
        if ($z->open($zip) !== true) throw new RuntimeException('Cannot open ' . basename($zip));
        if (!is_dir($to)) @mkdir($to, 0777, true);
        if (!$z->extractTo($to)) { $z->close(); throw new RuntimeException('Cannot unpack ' . basename($zip)); }
        $z->close();
    }

    private static function rmTree(string $dir): void {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($dir);
    }

    // ---- Jobs ----

    public static function hasCloudKey(): bool {
        return trim((string)(pf_load_settings()['gemini_api_key'] ?? '')) !== '';
    }

    public static function cloudModel(): string {
        $m = (string)(pf_load_settings()['gemini_model'] ?? '');
        return isset(self::GEMINI_MODELS[$m]) ? $m : self::GEMINI_DEFAULT;
    }

    /** Enlarging uses a 2K model: the chosen one if it draws at 2K, else the default. */
    public static function upCloudModel(): string {
        $m = self::cloudModel();
        return self::GEMINI_MODELS[$m]['size'] === '2K' ? $m : self::GEMINI_DEFAULT;
    }

    /** Whether, and how much, photo $row can be enlarged; width/height are its own size as shown,
     *  read from the file (the index may hold an older, smaller figure; see Cleanup). */
    public static function enlargeInfo(array $row): array {
        [$w, $h] = pf_image_size((string)$row['path']) ?? [(int)($row['width'] ?? 0), (int)($row['height'] ?? 0)];
        $long = max($w, $h);
        $scale = $long <= self::ENLARGE_X4_SIDE ? 4 : 2;
        return ['ok' => $long > 0 && $long <= self::ENLARGE_MAX_SIDE, 'cloud_ok' => $long > 0 && $long < self::CLOUD_ENLARGE_SIDE,
                'scale' => $scale, 'width' => $w, 'height' => $h, 'max_side' => self::ENLARGE_MAX_SIDE];
    }

    /** Start a job of $kind (see KINDS) for photo $row. */
    public static function start(array $row, string $kind): void {
        if (!in_array($kind, ['local', 'cloud', 'chain', 'up_local', 'up_cloud'], true)) throw new InvalidArgumentException('Unknown kind.');   // the rest come from batches
        $id = (string)$row['id'];
        $st = self::jobStatus($id, $kind);
        if (($st['state'] ?? '') === 'running') throw new RuntimeException('Already working on this photo.');
        // Check everything before recording a job, so a refusal leaves no "running" state behind.
        $cloud = in_array($kind, self::CLOUD_KINDS, true);
        if ($kind === 'local' && !self::isReady()) throw new RuntimeException('Fix blur is not set up on this PC yet.');
        if ($kind === 'up_local' && !self::isUpscaleReady()) throw new RuntimeException('Enlarging is not set up on this PC yet.');
        if ($cloud && !self::hasCloudKey()) throw new RuntimeException('Add a Google Gemini API key in Settings > Fix blur first.');
        if ($kind === 'chain' && (self::jobStatus($id, 'local')['state'] ?? '') !== 'done') {
            throw new RuntimeException('Fix it on this PC first: the cloud AI then works on that result.');
        }
        if ($kind === 'up_local' || $kind === 'up_cloud') {
            $e = self::enlargeInfo($row);
            $limit = $kind === 'up_local' ? self::ENLARGE_MAX_SIDE : self::CLOUD_ENLARGE_SIDE - 1;
            if (!($kind === 'up_local' ? $e['ok'] : $e['cloud_ok'])) {
                throw new RuntimeException("This photo is already {$e['width']}×{$e['height']}: " . ($kind === 'up_local' ? 'enlarging on this PC' : 'the cloud AI')
                    . ' is for photos up to ' . number_format($limit) . ' px on the long side.');
            }
        }
        if (!is_dir(self::jobsDir())) @mkdir(self::jobsDir(), 0777, true);
        $jf = self::jobFile($id, $kind, 'json');
        @unlink(self::jobFile($id, $kind, 'jpg'));
        self::writeJson($jf, ['state' => 'running', 'done' => 0, 'total' => 0, 'started' => time(), 'updated' => time()]);
        // The job saves its result as a copy itself (runJob). Marked in a file of its own: deblur.py,
        // enlarge.py and runCloud each write the whole state file, so a flag in it would be lost.
        touch(self::jobFile($id, $kind, 'auto'));
        try {
            self::launch(self::phpExe(), [self::win(PF_ROOT . '/deblur-job.php'), $id, self::win(PF_DATA), $kind]);
        } catch (Throwable $e) {
            @unlink(self::jobFile($id, $kind, 'auto'));
            self::writeJson($jf, ['state' => 'error', 'error' => $e->getMessage(), 'updated' => time()]);
            throw $e;
        }
    }

    /** Runs in deblur-job.php, in the background: make the result, then save it as a copy next
     *  to the original, whether or not anyone is looking (every version is kept; the window
     *  then only decides which, if any, replaces the original). */
    public static function runJob(string $id, string $kind): void {
        if (!in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('Unknown kind.');
        try {
            if (in_array($kind, self::CLOUD_KINDS, true)) self::runCloud($id, $kind);
            else self::runLocal($id, $kind);
            if ((self::jobStatus($id, $kind)['state'] ?? '') !== 'done') return;
            try {
                $row = Db::getById($id);
                if (!$row) throw new RuntimeException('The photo is no longer in the index.');
                self::save($row, $kind, 'copy');
            } catch (Throwable $e) {
                $j = self::jobStatus($id, $kind);
                unset($j['autosave']);
                $j['save_error'] = $e->getMessage();
                self::writeJson(self::jobFile($id, $kind, 'json'), $j);
            }
        } finally {
            @unlink(self::jobFile($id, $kind, 'auto'));   // saved, failed to save, or nothing to save
        }
    }

    /** deblur.py or enlarge.py under the runtime's Python (which drops itself to idle priority). */
    private static function runLocal(string $id, string $kind): void {
        $jf = self::jobFile($id, $kind, 'json');
        $row = Db::getById($id);
        if (!$row || !is_file((string)$row['path'])) {
            self::writeJson($jf, ['state' => 'error', 'error' => 'The photo is no longer on disk.', 'updated' => time()]);
            return;
        }
        $cmd = $kind === 'local'
            ? [self::python(), '-I', PF_ROOT . '/deblur.py', self::model(), (string)$row['path'], self::jobFile($id, $kind, 'jpg'), $jf]
            : [self::python(), '-I', PF_ROOT . '/enlarge.py', self::upscaleModel(), (string)$row['path'], self::jobFile($id, $kind, 'jpg'), $jf,
               (string)self::enlargeInfo($row)['scale']];
        [, , $err] = pf_run_cmd(array_map([self::class, 'win'], $cmd));
        if ((self::jobStatus($id, $kind)['state'] ?? '') === 'running') {   // it ended without saying how
            $last = trim((string)strrchr("\n" . trim($err), "\n"));
            self::writeJson($jf, ['state' => 'error', 'error' => 'It stopped without finishing' . ($last !== '' ? ': ' . mb_substr($last, 0, 200) : '.'), 'updated' => time()]);
        }
    }

    /** The picture a finished job shows and saves: its own file, or (a batch keeps no second
     *  copy) the copy it saved next to the original. '' if neither is there. */
    public static function resultFile(string $id, string $kind, ?array $j = null): string {
        $f = self::jobFile($id, $kind, 'jpg');
        if (is_file($f)) return $f;
        $j ??= json_decode((string)@file_get_contents(self::jobFile($id, $kind, 'json')), true) ?: [];
        $sp = (string)($j['saved_path'] ?? '');
        return $sp !== '' && is_file($sp) ? $sp : '';
    }

    public static function jobStatus(string $id, string $kind): array {
        $j = json_decode((string)@file_get_contents(self::jobFile($id, $kind, 'json')), true);
        if (!is_array($j)) return ['state' => 'none'];
        // On this PC the job writes progress after every tile; a cloud job writes only when Google
        // answers, which may take up to its 240 s time-out.
        $quiet = in_array($kind, self::CLOUD_KINDS, true) ? 300 : 180;
        if (($j['state'] ?? '') === 'running' && ($j['updated'] ?? 0) < time() - $quiet) {
            $j['state'] = 'error';
            $j['error'] = 'It stopped without finishing. Try again.';
        }
        if (($j['state'] ?? '') === 'done' && self::resultFile($id, $kind, $j) === '') $j = ['state' => 'none'];
        // 'autosave': the job will save its result itself (the page waits for 'saved'). A job that
        // died between its result and its copy left the marker behind: say so after two minutes.
        unset($j['autosave']);
        if (is_file(self::jobFile($id, $kind, 'auto')) && ($j['state'] ?? '') !== 'none') {
            if (($j['state'] ?? '') === 'done' && empty($j['saved']) && empty($j['save_error']) && ($j['updated'] ?? 0) < time() - 120) {
                $j['save_error'] = 'The copy was not saved (the job stopped).';
            } else {
                $j['autosave'] = true;
            }
        }
        return $j;
    }

    /** Everything the Fix blur / Enlarge window shows for one photo. */
    public static function status(string $id): array {
        $m = self::cloudModel();
        $um = self::upCloudModel();
        $row = Db::getById($id);
        $large = $row && self::overTwoK($row) && isset(self::GEMINI_MODELS[$m]['large']);
        $cm = $large ? self::GEMINI_MODELS[$m]['large'] : self::GEMINI_MODELS[$m];
        $out = [
            'ready' => self::isReady(),
            'up_ready' => self::isUpscaleReady(),
            'setup' => self::setupStatus(),
            'download_mb' => (int)round(self::packBytes() / 1048576),
            'up_download_mb' => max(1, (int)round(self::setupBytes('enlarge') / 1048576)),
            'cloud_key' => self::hasCloudKey(),
            'cloud_model' => $cm['label'],
            'cloud_cost' => $cm['cost'],
            'cloud_4k' => $large,
            'up_cloud_model' => self::GEMINI_MODELS[$um]['label'],
            'up_cloud_cost' => self::GEMINI_MODELS[$um]['cost'],
            'enlarge' => $row ? self::enlargeInfo($row) : null,
        ];
        foreach (self::KINDS as $k) $out[$k] = self::jobStatus($id, $k);
        $pick = json_decode((string)@file_get_contents(self::jobFile($id, 'ai', 'json')), true);
        $out['ai_pick'] = is_array($pick) && isset($pick['kind']) ? $pick : null;
        return $out;
    }

    public static function discard(string $id): void {
        foreach (self::KINDS as $k) {
            if ((self::jobStatus($id, $k)['state'] ?? '') === 'running') continue;
            @unlink(self::jobFile($id, $k, 'jpg'));
            @unlink(self::jobFile($id, $k, 'json'));
            @unlink(self::jobFile($id, $k, 'auto'));
        }
        @unlink(self::jobFile($id, 'ai', 'json'));
    }

    // ---- Cloud: Gemini image editing ----

    /** A 'cloud', 'chain' or 'up_cloud' job (runJob, in deblur-job.php). */
    public static function runCloud(string $id, string $kind = 'cloud'): void {
        if (!in_array($kind, ['cloud', 'chain', 'up_cloud'], true)) throw new InvalidArgumentException('Unknown kind.');
        $jf = self::jobFile($id, $kind, 'json');
        $state = ['state' => 'running', 'started' => time(), 'updated' => time()];
        try {
            $row = Db::getById($id);
            if (!$row || !is_file((string)$row['path'])) throw new RuntimeException('The photo is no longer on disk.');
            $src = (string)$row['path'];
            if ($kind === 'chain') {   // the second step works on the first step's result
                $src = self::resultFile($id, 'local');   // its own file, or (from a batch) its saved copy
                if ((self::jobStatus($id, 'local')['state'] ?? '') !== 'done' || $src === '') {
                    throw new RuntimeException('The result from this PC is gone. Fix it on this PC again first.');
                }
            }
            // One photo, chosen by the user: a photo over 2K is drawn at 4K (when the model offers it).
            [$bin, $info, $model, $size] = self::cloudImage($src, $kind, self::overTwoK($row));
            $out = self::jobFile($id, $kind, 'jpg');
            file_put_contents($out, $bin);
            $state = ['state' => 'done', 'started' => $state['started'], 'seconds' => time() - $state['started'], 'model' => $model,
                      'size' => $size, 'width' => (int)$info[0], 'height' => (int)$info[1], 'updated' => time()];
        } catch (Throwable $e) {
            $state = ['state' => 'error', 'error' => $e->getMessage(), 'updated' => time()];
        }
        self::writeJson($jf, $state);
    }

    /** Photo $row is over 2K (CLOUD_2K_PIXELS): Gemini's 2K picture of it would be smaller. */
    public static function overTwoK(array $row): bool {
        [$w, $h] = pf_image_size((string)($row['path'] ?? '')) ?? [(int)($row['width'] ?? 0), (int)($row['height'] ?? 0)];
        return $w * $h > self::CLOUD_2K_PIXELS;
    }

    /** Photo file $src sent to Google's Gemini for $kind ('cloud' / 'chain': remove blur, 'up_cloud':
     *  enlarge), upright; $large (a photo over 2K) asks for the model's 4K size when it has one.
     *  Returns [JPEG bytes, getimagesize of them, model, size asked for]. */
    private static function cloudImage(string $src, string $kind, bool $large = false, ?int $o = null): array {
        $s = pf_load_settings();
        $key = trim((string)($s['gemini_api_key'] ?? ''));
        if ($key === '') throw new RuntimeException('No Google Gemini API key is set.');
        $model = $kind === 'up_cloud' ? self::upCloudModel() : self::cloudModel();
        $big = $large && isset(self::GEMINI_MODELS[$model]['large']);
        $size = $big ? self::GEMINI_MODELS[$model]['large']['size'] : self::GEMINI_MODELS[$model]['size'];
        [$jpeg, $w, $h] = self::cloudInput($src, $big ? self::CLOUD_MAX_SIDE_4K : self::CLOUD_MAX_SIDE, $o);
        $body = [
            'model' => $model,
            'input' => [
                ['type' => 'text', 'text' => self::PROMPTS[$kind]],
                ['type' => 'image', 'mime_type' => 'image/jpeg', 'data' => base64_encode($jpeg)],
            ],
            'response_format' => ['type' => 'image', 'mime_type' => 'image/jpeg', 'aspect_ratio' => self::nearestRatio($w, $h),
                                  'image_size' => $size],
        ];
        $url = self::geminiUrl($s);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 240,
        ]);
        pf_curl_tls($ch);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) throw new RuntimeException('Could not reach Google (' . $err . ').');
        $j = json_decode((string)$resp, true);
        if ($code !== 200) {
            $msg = is_array($j) ? (string)($j['error']['message'] ?? '') : '';
            throw new RuntimeException('Google answered HTTP ' . $code . ($msg !== '' ? ': ' . $msg : '.'));
        }
        $img = is_array($j) ? self::findImage($j) : null;
        if ($img === null) {
            $text = is_array($j) ? self::findText($j) : '';
            throw new RuntimeException('Google returned no picture' . ($text !== '' ? ': ' . mb_substr($text, 0, 200) : '.'));
        }
        $bin = base64_decode($img, true);
        if ($bin === false || !@getimagesizefromstring($bin)) throw new RuntimeException('Google returned something that is not a picture.');
        $info = getimagesizefromstring($bin);
        if (($info[2] ?? 0) !== IMAGETYPE_JPEG) {          // asked for JPEG; convert if it sent PNG
            $gd = imagecreatefromstring($bin);
            if (!$gd) throw new RuntimeException('Could not read the picture Google returned.');
            ob_start();
            imagejpeg($gd, null, 95);
            $bin = (string)ob_get_clean();
            $info = getimagesizefromstring($bin);
        }
        return [$bin, $info, $model, $size];
    }

    /** settings 'gemini_url' overrides the endpoint for tests (https, or an address on this PC). */
    private static function geminiUrl(array $s): string {
        $u = trim((string)($s['gemini_url'] ?? ''));
        if ($u === '') return self::GEMINI_URL;
        $p = parse_url($u);
        $host = strtolower((string)($p['host'] ?? ''));
        if (($p['scheme'] ?? '') === 'https' || in_array($host, ['127.0.0.1', 'localhost'], true)) return $u;
        throw new RuntimeException('gemini_url must be https.');
    }

    /** Photo file $src with its blur removed by fal.ai service $kind (FAL_SERVICES: 'seedvr', 'topaz'),
     *  sent upright at its own size ($o: the Orientation to apply when the file carries none, as for a
     *  file made on this PC). $tick(): false cancels. Returns the result as JPEG bytes, upright. */
    private static function falImage(string $src, string $kind, ?int $o, callable $tick): string {
        require_once __DIR__ . '/Fal.php';
        $svc = self::FAL_SERVICES[$kind] ?? null;
        if ($svc === null) throw new InvalidArgumentException('Unknown fal.ai service.');
        $info = @getimagesize($src);
        if (!$info) throw new RuntimeException('This photo cannot be read.');
        [$jpeg, $w, $h] = self::cloudInput($src, max((int)$info[0], (int)$info[1], 1), $o);
        $url = Fal::upload($jpeg, 'photo.jpg');
        $input = $kind === 'seedvr'
            ? ['image_url' => $url, 'upscale_mode' => 'factor', 'output_format' => 'jpg',
               'upscale_factor' => round(max(1.0, min(10.0, self::SEEDVR_LONG_SIDE / max($w, $h, 1))), 2)]
            : ['image_url' => $url, 'model' => 'Recover 3', 'output_format' => 'jpeg'];
        $r = Fal::run($svc['model'], $input, $tick);
        $u = (string)($r['image']['url'] ?? '');
        if ($u === '') throw new RuntimeException($svc['label'] . ' returned no picture.');
        $bin = Fal::download($u);
        if ((getimagesizefromstring($bin)[2] ?? 0) !== IMAGETYPE_JPEG) {   // asked for JPEG; convert anything else
            $gd = @imagecreatefromstring($bin);
            if (!$gd) throw new RuntimeException('Could not read the picture ' . $svc['label'] . ' returned.');
            ob_start();
            imagejpeg($gd, null, 95);
            $bin = (string)ob_get_clean();
        }
        return $bin;
    }

    /** The photo as a JPEG of at most CLOUD_MAX_SIDE px, turned the way it is shown (its EXIF
     *  Orientation applied), so the AI sees it upright and draws it upright; save() then marks
     *  the result Orientation 1. */
    private static function cloudInput(string $path, int $max = self::CLOUD_MAX_SIDE, ?int $o = null): array {
        $info = @getimagesize($path);
        if (!$info) throw new RuntimeException('This photo cannot be read.');
        [$w, $h] = $info;
        // $o: the rotation to apply when the file itself does not say (a file made on this PC from a
        // rotated original carries no EXIF; the caller passes the original's Orientation).
        $o ??= self::orientation($path);
        if ($o === 1 && $info[2] === IMAGETYPE_JPEG && max($w, $h) <= $max && filesize($path) < 12_000_000) {
            return [(string)file_get_contents($path), $w, $h];
        }
        Thumb::reserveMemory((int)$w, (int)$h);
        $src = @imagecreatefromstring((string)file_get_contents($path));
        if (!$src) throw new RuntimeException('This photo cannot be read.');
        $im = Enhance::orient(Enhance::fit($src, $max), $o);
        ob_start();
        imagejpeg($im, null, 92);
        return [(string)ob_get_clean(), imagesx($im), imagesy($im)];
    }

    /** EXIF Orientation 1..8 of a JPEG (1 for anything else). */
    private static function orientation(string $path): int {
        $o = function_exists('exif_read_data') ? (int)(@exif_read_data($path)['Orientation'] ?? 1) : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    private static function nearestRatio(int $w, int $h): string {
        $r = $w / max(1, $h);
        $best = '1:1';
        $bestD = INF;
        foreach (self::GEMINI_RATIOS as $s) {
            [$a, $b] = array_map('intval', explode(':', $s));
            $d = abs(log($r / ($a / $b)));
            if ($d < $bestD) { $bestD = $d; $best = $s; }
        }
        return $best;
    }

    /** The first image block's base64 data anywhere in the response (steps[].content[] with
     *  type "image" in the documented shape; any nested {"type":"image","data":...} otherwise). */
    private static function findImage(array $a): ?string {
        if (($a['type'] ?? '') === 'image' && is_string($a['data'] ?? null) && $a['data'] !== '') return $a['data'];
        foreach ($a as $v) {
            if (is_array($v) && ($found = self::findImage($v)) !== null) return $found;
        }
        return null;
    }

    private static function findText(array $a): string {
        if (($a['type'] ?? '') === 'text' && is_string($a['text'] ?? null)) return trim($a['text']);
        foreach ($a as $v) {
            if (is_array($v) && ($t = self::findText($v)) !== '') return $t;
        }
        return '';
    }

    // ---- Saving ----

    /** "Originals\<name> (<SUFFIX>).jpg" (the photo's Originals folder), never an existing file.
     *  The same suffix is not repeated ("X (enlarged).jpg" enlarged again is "X (enlarged 2).jpg");
     *  a different one is added ("X (deblurred).jpg" enlarged is "X (deblurred) (enlarged).jpg"). */
    public static function copyPath(string $path, string $kind, ?string $suffix = null): string {
        $suffix ??= self::SUFFIX[$kind];
        $stem = (string)preg_replace('/ \(' . preg_quote($suffix, '/') . '(?: \d+)?\)$/i', '', pathinfo($path, PATHINFO_FILENAME));
        return pf_free_version_path(pf_originals_dir($path), $stem, $suffix, 'jpg');
    }

    /** Write the job's result with the original's metadata: as a copy next to the original
     *  ('copy'), or in its place ('replace': the original goes to the Recycle Bin first, the
     *  photo keeps its name, description and place in the index). $how goes into the fix's record
     *  (Fixes): ['pick' => 'auto'|'ai'] when it is the AI's pick. */
    public static function save(array $row, string $kind, string $mode = 'copy', array $how = []): array {
        if (!in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('Unknown kind.');
        if ($mode === 'replace' && !Enhance::canReplace((string)$row['path'])) {
            throw new RuntimeException('Replacing works for JPEG and PNG photos only. Save as a copy instead.');
        }
        $id = (string)$row['id'];
        $job = self::jobStatus($id, $kind);
        $res = self::resultFile($id, $kind, $job);
        if (($job['state'] ?? '') !== 'done' || $res === '') throw new RuntimeException('There is no result to save yet.');
        if ($mode === 'copy' && !empty($job['saved'])) throw new RuntimeException('This result is already saved as "' . $job['saved'] . '".');
        $path = (string)$row['path'];
        if (!is_file($path)) throw new RuntimeException('The photo is no longer on disk.');
        $fromSize = pf_image_size($path) ?? [(int)($row['width'] ?? 0), (int)($row['height'] ?? 0)];
        $tool = Exif::toolPath() ?? Exporter::autoDetect();
        if ($tool === null || !is_file($tool)) throw new RuntimeException('ExifTool is needed to keep the photo\'s date, place and description.');

        $tmp = self::jobFile($id, $kind, 'save.jpg');
        if (!copy($res, $tmp)) throw new RuntimeException('Could not prepare the copy.');
        if ($mode === 'replace' && Enhance::isPng($path)) {
            // A PNG photo (a scan) stays a PNG under its own name: the result's pixels, losslessly.
            ini_set('memory_limit', '1536M');
            $png = self::jobFile($id, $kind, 'save.png');
            $px = @imagecreatefromjpeg($tmp);
            @unlink($tmp);
            if (!$px || !imagepng($px, $png, 6)) { @unlink($png); throw new RuntimeException('Could not prepare the PNG.'); }
            $px = null;
            $tmp = $png;
        }
        [$w, $h] = getimagesize($tmp) ?: [0, 0];
        $argFile = self::jobFile($id, $kind, 'args.txt');
        // As Enhance does: everything from the original, minus its (blurry) thumbnail and preview
        // and the HDR/motion-photo descriptions whose extra data the new file does not have.
        // Cloud results come back upright (cloudInput turned the photo), so they are marked so.
        $args = ['-n', '-TagsFromFile', pf_norm_path($path), '-all:all', '-unsafe', '-ICC_Profile', '-IPTC:CodedCharacterSet',
                 '--XMP-hdrgm:all', '--XMP-GContainer:all', '--XMP-GCamera:all', '--ThumbnailImage', '--PreviewImage',
                 '-ExifIFD:ExifImageWidth=' . $w, '-ExifIFD:ExifImageHeight=' . $h];
        // So are batch versions made from a cloud result (job 'upright': "All fixes" after cloud AI,
        // the quick way), whatever their kind.
        if (in_array($kind, self::CLOUD_KINDS, true) || !empty($job['upright'])) $args[] = '-IFD0:Orientation=1';
        array_push($args, '-m', '-overwrite_original', pf_norm_path($tmp));
        file_put_contents($argFile, implode("\n", $args) . "\n");
        [$exit, $stdout, $stderr] = pf_run_cmd([$tool, '-charset', 'filename=UTF8', '-@', $argFile]);
        @unlink($argFile);
        if (!preg_match('/\b1 image files? (updated|unchanged)/i', (string)$stdout)) {
            @unlink($tmp);
            throw new RuntimeException('Could not copy the photo\'s metadata: ' . trim((string)($stderr ?: $stdout)));
        }
        $kept = null;
        if ($mode === 'replace') {
            // The original is kept in the photo's Originals folder under its own name (Clean up's
            // "Versions & originals" deletes them in bulk when the user chooses); this version
            // takes its name, description and place.
            $keptPath = pf_kept_original_path($path);
            if (!@rename($path, $keptPath)) {
                @unlink($tmp);
                throw new RuntimeException('Could not rename the original to keep it (is it open in another program?). Nothing was changed.');
            }
            if (!@rename($tmp, $path) && !(@copy($tmp, $path) && @unlink($tmp))) {
                @rename($keptPath, $path);
                throw new RuntimeException('Could not put the new version in the original\'s place. Nothing was changed.');
            }
            $keptId = Enhance::indexCopy($row, $keptPath);   // its description, people, date and size, before the row changes
            Db::setGalleryHidden($keptId);                    // not a second copy of the photo in the gallery
            Thumb::ensureThumb($keptId, $keptPath);
            $kept = Enhance::rowForPage($keptId);
            $newId = (string)$row['id'];
            $dest = $path;
            clearstatcache(true, $path);
            Db::upsertPending($newId, $path, (int)filesize($path), (int)filemtime($path));
            Db::touchUpdated($newId);
            Db::rescanFaces($newId);
            Db::setReplacedWith($newId, isset($job['suffix']) ? (string)$job['suffix'] : self::SUFFIX[$kind]);
            @unlink(PF_THUMBS . '/' . $newId . '.jpg');
        } else {
            $dest = self::copyPath($path, $kind, isset($job['suffix']) ? (string)$job['suffix'] : null);
            if (!@rename($tmp, $dest)) {
                if (!@copy($tmp, $dest)) { @unlink($tmp); throw new RuntimeException('Could not write ' . $dest); }
                @unlink($tmp);
            }
            $newId = Enhance::indexCopy($row, $dest);   // copies the original's row, size included
            Db::setGalleryHidden($newId);               // a version: Compare and Clean up show it, not the gallery
        }
        // New pixels: the photo's own size (a cloud result is 2K, an enlargement larger), and for
        // a replaced photo Clean up's measurements, change.
        [$sw, $sh] = pf_image_size($dest) ?? [$w, $h];
        Db::get()->prepare('UPDATE images SET width = :w, height = :h' . ($mode === 'replace' ? ', analyzed_at = NULL' : '') . ' WHERE id = :id')
            ->execute([':w' => $sw, ':h' => $sh, ':id' => $newId]);
        // What made these pixels: the photo's (or the copy's) record of its fixes.
        Fixes::add($newId, Fixes::forKind($kind, $job, $fromSize, [$sw, $sh], $how));
        Thumb::ensureThumb($newId, $dest);
        $removed = '';
        if ($mode === 'replace') {
            // This version now IS the photo: its saved copy would only be a duplicate (to the
            // Recycle Bin, like the old original). The other versions' copies stay.
            $sp = (string)($job['saved_path'] ?? '');
            if ($sp !== '' && pf_norm_path($sp) !== pf_norm_path($path) && is_file($sp)) {
                $rec = pf_recycle_files([$sp])[$sp] ?? ['ok' => false];
                if ($rec['ok']) {
                    $removed = (string)($job['saved_id'] ?? pf_path_id($sp));
                    Db::deleteImage($removed);
                    @unlink(PF_THUMBS . '/' . $removed . '.jpg');
                }
            }
            // Every result was made from the old original: clear them all.
            self::discard($id);
        } else {
            // Keep the result on view (to compare with the others), marked saved.
            $j = self::jobStatus($id, $kind);
            $j['saved'] = basename($dest);
            $j['saved_path'] = $dest;
            $j['saved_id'] = $newId;
            unset($j['save_error']);
            self::writeJson(self::jobFile($id, $kind, 'json'), $j);
        }
        $r = Db::getById($newId) ?? [];
        $r['sort_date'] = ($r['taken_at'] ?? '') !== '' ? $r['taken_at'] : (($r['folder_year'] ?? '') !== '' ? $r['folder_year'] : null);
        $r['v'] = (int)($r['mtime'] ?? time());
        return ['ok' => true, 'mode' => $mode, 'name' => basename($dest), 'image' => $r, 'removed_copy' => $removed,
                'kept' => $kept, 'stats' => Db::stats()];
    }

    // ---- Batch: the same fixes for many photos, one after another, on this PC ----
    //
    // Clean up starts it for the photos selected there (batchStart). deblur-batch.php works
    // through them one at a time at idle priority (runBatch): for each photo the chosen steps run
    // each on the original on its own and, when more than one applies, all in turn (remove blur,
    // correct colour, enlarge a small photo); every version is saved as a copy next to the
    // original and kept as the photo's version of its kind (batchOne), so the Compare window and
    // the review page (batchReview, batchReplace) show them all beside the original. State goes
    // to data/deblur/batch.json; a Stop request is the file batch.cancel.

    public const BATCH_STEPS = ['deblur', 'color', 'enlarge'];
    private static function batchFile(): string { return self::dir() . '/batch.json'; }
    private static function batchCancelFile(): string { return self::dir() . '/batch.cancel'; }
    private static function batchWorkDir(): string { return self::dir() . '/batch-work'; }

    /** Earlier batches (1.0.39): when a new batch starts, the last one goes to batches/<id>.json and
     *  its review decisions to batches/<id>.replaced.json, so Queue lists it and it can still be
     *  reviewed. The newest BATCH_HISTORY are kept. queue-cleared.json: what was cleared from Queue's
     *  lists (the photos and their versions are not touched). */
    private const BATCH_HISTORY = 20;
    private static function batchesDir(): string { return self::dir() . '/batches'; }
    private static function clearedFile(): string { return self::dir() . '/queue-cleared.json'; }
    private static function validBatchId(string $id): bool { return (bool)preg_match('/^[a-f0-9]{8}$/', $id); }

    /** The current batch, or ($id) an earlier one; null when there is none. */
    public static function batchStatus(?string $id = null): ?array {
        $cur = json_decode((string)@file_get_contents(self::batchFile()), true);
        if ($id !== null && $id !== '' && (!is_array($cur) || ($cur['id'] ?? '') !== $id)) {
            if (!self::validBatchId($id)) return null;
            $old = json_decode((string)@file_get_contents(self::batchesDir() . "/$id.json"), true);
            return is_array($old) ? $old + ['cancelling' => false] : null;
        }
        $b = $cur;
        if (!is_array($b)) return null;
        // The runner writes at least every few seconds while it works (a step on this PC reports
        // every tile); one that has been silent for five minutes is gone.
        if (($b['state'] ?? '') === 'running' && ($b['updated'] ?? 0) < time() - 300) {
            $b['state'] = 'stopped';
            $b['note'] = 'The batch stopped unexpectedly (the PC restarted, or it was ended).';
        }
        $b['cancelling'] = ($b['state'] ?? '') === 'running' && is_file(self::batchCancelFile());
        return $b;
    }

    /** Queue $ids for the $steps (BATCH_STEPS) and start the runner. Photos outside the photo
     *  folders are left out; so are photos already fixed by an earlier batch with the same steps. */
    public static function batchStart(array $ids, array $steps, bool $ai = false, string $engine = 'local', bool $auto = false, array $fal = []): array {
        $steps = array_values(array_intersect(self::BATCH_STEPS, $steps));
        // fal.ai services (Quick only, with blur removal): only those asked for, and only with a fal.ai key.
        require_once __DIR__ . '/Fal.php';
        $fal = $engine === 'quick' && in_array('deblur', $steps, true)
            ? array_values(array_intersect(array_keys(self::FAL_SERVICES), array_map('strval', $fal))) : [];
        if ($fal && !Fal::configured()) throw new RuntimeException('SeedVR2 and Topaz Recover use your fal.ai API key: enter it in Settings > Fix blur, or untick them.');
        if (!$steps) throw new RuntimeException('Choose at least one fix.');
        if (!in_array($engine, self::BATCH_ENGINES, true)) throw new InvalidArgumentException('Unknown way to run the batch.');
        $b = self::batchStatus();
        if ($b && ($b['state'] ?? '') === 'running') throw new RuntimeException('A batch is already running. Wait for it to finish, or stop it in Queue.');
        $local = $engine !== 'cloud' && $engine !== 'quick';   // blur removed on this PC
        if ($local && in_array('deblur', $steps, true) && !self::isReady()) {
            throw new RuntimeException('Removing blur on this PC is not set up yet: open "Fix blur" on any one photo first (a one-time download).');
        }
        if ($engine !== 'cloud' && in_array('enlarge', $steps, true) && !self::isUpscaleReady()) {
            throw new RuntimeException('Enlarging on this PC is not set up yet: open "Enlarge" on any one small photo first (a one-time download).');
        }
        if ($engine !== 'local' && array_intersect($engine === 'quick' ? ['deblur'] : ['deblur', 'enlarge'], $steps) && !self::hasCloudKey()) {
            throw new RuntimeException('Cloud AI uses your Google Gemini API key: enter it in Settings, or run the batch on this PC.');
        }
        if ($ai && !self::aiAvailable()) {
            throw new RuntimeException('The AI pick uses Claude, the AI that describes your photos: choose Claude and enter its API key in Settings, or untick the AI pick.');
        }
        $roots = pf_load_settings()['photo_dirs'] ?? [];
        $items = [];
        $already = 0;
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            $id = (string)preg_replace('/[^a-f0-9]/', '', $id);
            $row = $id !== '' ? Db::getById($id) : null;
            if (!$row || !pf_path_inside_roots((string)$row['path'], $roots)) continue;
            if (self::batchAlreadyDone($id, $steps, $engine, $fal)) { $already++; continue; }
            $items[] = ['id' => $id, 'name' => basename((string)$row['path']), 'path' => (string)$row['path'], 'state' => 'queued'];
        }
        if (!$items) {
            throw new RuntimeException($already ? 'Every selected photo was already fixed this way by an earlier batch.' : 'None of the selected photos can be fixed.');
        }
        @unlink(self::batchCancelFile());
        self::batchArchive();   // the last batch stays in Queue's "Earlier batches", reviewable
        $b = ['id' => bin2hex(random_bytes(4)), 'steps' => $steps, 'engine' => $engine, 'fal' => $fal, 'ai' => $ai, 'auto' => $ai && $auto, 'state' => 'running', 'items' => $items, 'already' => $already,
              'current' => -1, 'started' => time(), 'updated' => time()];
        self::writeJson(self::batchFile(), $b);
        try {
            self::launch(self::phpExe(), [self::win(PF_ROOT . '/deblur-batch.php'), self::win(PF_DATA)]);
        } catch (Throwable $e) {
            $b['state'] = 'stopped';
            $b['note'] = 'The batch could not start: ' . $e->getMessage();
            self::writeJson(self::batchFile(), $b);
            throw $e;
        }
        return self::batchStatus() ?? $b;
    }

    /** For the batch window: whether cloud AI can be used (a Gemini key) and what each call costs. */
    public static function batchOptions(): array {
        return ['cloud' => self::hasCloudKey(), 'local_ready' => self::isReady(), 'up_ready' => self::isUpscaleReady(),
                'cloud_price' => (float)(self::GEMINI_MODELS[self::cloudModel()]['price'] ?? 0.05),
                'up_cloud_price' => (float)(self::GEMINI_MODELS[self::upCloudModel()]['price'] ?? 0.05),
                'cloud_side' => self::CLOUD_ENLARGE_SIDE, 'cloud_2k_pixels' => self::CLOUD_2K_PIXELS,
                'fal' => (require_once __DIR__ . '/Fal.php') && Fal::configured(), 'seedvr_max_pixels' => self::SEEDVR_MAX_PIXELS,
                'seedvr_side' => self::SEEDVR_LONG_SIDE, 'seedvr_price_mp' => self::FAL_SERVICES['seedvr']['price_mp'],
                'topaz_price_4mp' => self::FAL_SERVICES['topaz']['price_4mp']];
    }

    /** Ask the runner to stop: the step in progress is ended, the rest is not started. */
    public static function batchCancel(): void {
        $b = self::batchStatus();
        if ($b && ($b['state'] ?? '') === 'running') touch(self::batchCancelFile());
    }

    /** Runs in deblur-batch.php. */
    public static function runBatch(): void {
        $b = json_decode((string)@file_get_contents(self::batchFile()), true);
        if (!is_array($b) || ($b['state'] ?? '') !== 'running') return;
        $work = self::batchWorkDir();
        if (!is_dir($work)) @mkdir($work, 0777, true);
        $last = 0;
        $save = function (bool $now = true) use (&$b, &$last): void {
            if (!$now && time() === $last) return;
            $last = time();
            $b['updated'] = time();
            self::writeJson(self::batchFile(), $b);
        };
        $cancelled = false;
        $n = count($b['items']);
        for ($i = 0; $i < $n; $i++) {
            if (($b['items'][$i]['state'] ?? '') !== 'queued') continue;
            if (is_file(self::batchCancelFile())) { $cancelled = true; break; }
            $b['current'] = $i;
            $b['items'][$i] = array_merge($b['items'][$i], ['state' => 'running', 'step' => '', 'done' => 0, 'total' => 0, 'started' => time()]);
            $save();
            $tick = function (string $step, int $done = 0, int $total = 0, int $eta = 0) use (&$b, $i, $save): bool {
                $b['items'][$i] = array_merge($b['items'][$i], ['step' => $step, 'done' => $done, 'total' => $total, 'eta' => $eta]);
                $save(false);
                return !is_file(self::batchCancelFile());
            };
            try {
                $b['items'][$i] = array_merge($b['items'][$i], self::batchOne((string)$b['items'][$i]['id'], $b['steps'], (string)$b['id'], !empty($b['ai']), $tick, (string)($b['engine'] ?? 'local'), (array)($b['fal'] ?? [])));
                if (!empty($b['auto'])) $b['items'][$i] = self::batchAutoApply((string)$b['id'], $b['items'][$i]);
            } catch (DeblurCancelled $e) {
                $b['items'][$i]['state'] = 'cancelled';
                $cancelled = true;
            } catch (Throwable $e) {
                $b['items'][$i]['state'] = 'error';
                $b['items'][$i]['error'] = $e->getMessage();
            }
            $b['items'][$i]['seconds'] = time() - (int)$b['items'][$i]['started'];
            foreach (glob($work . '/' . $b['items'][$i]['id'] . '-*') ?: [] as $f) @unlink($f);
            $save();
            if ($cancelled) break;
        }
        if ($cancelled) {
            foreach ($b['items'] as &$it) if (($it['state'] ?? '') === 'queued') $it['state'] = 'cancelled';
            unset($it);
        }
        $b['state'] = $cancelled ? 'stopped' : 'done';
        $b['current'] = -1;
        $b['finished'] = time();
        $save();
        @unlink(self::batchCancelFile());
    }

    /** One photo through the batch. Each chosen fix is applied to the original on its own and
     *  kept as that photo's version of the matching kind ('local' blur removed, 'color' colour
     *  corrected, 'up_local' enlarged); when more than one applies, they are also applied in
     *  turn (blur, then colour, then enlarge) as its 'fixed' version. Every version is saved as a
     *  copy next to the photo, so they can all be compared side by side and one put in place. */
    private static function batchOne(string $id, array $steps, string $batchId, bool $ai, callable $tick, string $engine = 'local', array $fal = []): array {
        $row = Db::getById($id);
        if (!$row || !is_file((string)$row['path'])) throw new RuntimeException('The photo is no longer on disk.');
        $work = self::batchWorkDir();
        $prog = "$work/$id-progress.json";
        $orig = (string)$row['path'];
        $t0 = time();
        $out = [];     // kind => [file, label, colour settings, upright (made from a cloud AI result)]
        $notes = [];
        $deblur = fn(string $in, string $to, string $step) => self::runPython(
            [self::python(), '-I', PF_ROOT . '/deblur.py', self::model(), $in, $to, $prog], $prog, $step, $tick);
        $enlarge = fn(string $in, string $to, int $scale, string $step) => self::runPython(
            [self::python(), '-I', PF_ROOT . '/enlarge.py', self::upscaleModel(), $in, $to, $prog, (string)$scale], $prog, $step, $tick);
        // Rotation: files made on this PC keep the original's stored pixel orientation and carry
        // no EXIF, so a cloud step on one is told the original's Orientation ($rot) and gets the
        // photo upright; on a cloud result (already upright), 1. Everything made from a cloud
        // result is upright and saved so ($out[kind][3], job 'upright'). (1.0.34 and earlier
        // sent such files sideways, and saved "All fixes" after cloud AI turned a quarter turn.)
        $rot = self::orientation($orig);
        $cloud = function (string $in, string $kind, string $to, string $step, ?int $o = null) use ($tick): void {
            if (!$tick($step)) throw new DeblurCancelled();
            file_put_contents($to, self::cloudImage($in, $kind, false, $o)[0]);
        };
        // A photo over 2K would come back smaller from cloud AI: the user decides on those one by one
        // (Compare, at 4K), so a batch leaves them out of cloud AI.
        $big = $engine !== 'local' && self::overTwoK($row);
        if ($big) {
            [$bw, $bh] = pf_image_size($orig) ?? [(int)$row['width'], (int)$row['height']];
            $notes[] = "over 2K ({$bw}×{$bh}), so not sent to cloud AI: choose it in Compare if it is worth it";
        }

        if ($engine === 'quick') {
            // Quick (1.0.35): colour on this PC (seconds), then cloud AI removes the blur from that
            // (one request; it draws at about 2,500 px, so a small photo comes back larger too). The
            // slow blur removal on this PC never runs. 1.0.36: the AI's result is not enlarged again
            // on this PC. In a comparison on 12 family photos (people, blurry and small) that step
            // never gave the best version and made faces waxy in 3 of 5; colour, then cloud AI, as
            // it came back, was the best in 4 of 7 with no faces distorted.
            $cur = $orig; $parts = []; $fixSet = null; $up = false;
            if (in_array('color', $steps, true)) {
                if (!$tick('correcting colour')) throw new DeblurCancelled();
                $cp = self::autoColour($orig, "$work/$id-c.jpg");
                if ($cp) { $out['color'] = ["$work/$id-c.jpg", 'colour corrected', $cp]; $cur = "$work/$id-c.jpg"; $parts[] = 'colour corrected'; $fixSet = $cp; }
                else $notes[] = 'colour already fine';
            }
            $src = $cur;   // what the cloud services get: the colour-corrected photo, or the original
            if (in_array('deblur', $steps, true) && !$big) {
                $cloud($cur, 'cloud', "$work/$id-dc.jpg", $cur === $orig ? 'cloud AI removing blur' : 'cloud AI removing blur from the colour-corrected photo', $rot);
                $out['cloud'] = ["$work/$id-dc.jpg", $cur === $orig ? 'blur removed by cloud AI' : 'colour corrected, then blur removed by cloud AI'];
                $cur = "$work/$id-dc.jpg"; $up = true;
                $parts[] = 'blur removed by cloud AI';
            }
            // fal.ai (1.0.37), from the same photo as Gemini, each a version of its own for the AI pick:
            // SeedVR2 on small and medium photos, Topaz Recover on large ones (which Gemini would
            // return smaller). Chosen from a comparison on 12 family photos: SeedVR2 kept faces true up
            // to about 3 MP and distorted them above; Topaz never distorted a face and keeps the size.
            if (in_array('deblur', $steps, true)) {
                [$fw, $fh] = pf_image_size($orig) ?? [(int)$row['width'], (int)$row['height']];
                $svc = $big ? 'topaz' : ($fw * $fh <= self::SEEDVR_MAX_PIXELS ? 'seedvr' : '');
                if ($svc !== '' && in_array($svc, $fal, true)) {
                    $name = self::FAL_SERVICES[$svc]['label'];
                    $step = $name . ' removing blur' . ($src === $orig ? '' : ' from the colour-corrected photo');
                    if (!$tick($step)) throw new DeblurCancelled();
                    try {
                        file_put_contents("$work/$id-$svc.jpg", self::falImage($src, $svc, $rot, fn() => $tick($step)));
                        $out[$svc] = ["$work/$id-$svc.jpg", ($src === $orig ? '' : 'colour corrected, then ') . 'blur removed by ' . $name, null, true];
                        if ($big) $notes = array_values(array_filter($notes, fn($n) => !str_starts_with($n, 'over 2K')));
                    } catch (DeblurCancelled $e) {
                        throw $e;
                    } catch (Throwable $e) {
                        $notes[] = $name . ' failed: ' . rtrim($e->getMessage(), '.');   // the other versions are still kept
                    }
                }
            }
            if (in_array('enlarge', $steps, true)) {
                $e = self::enlargeInfo(['path' => $orig]);
                if ($e['ok']) {
                    $enlarge($orig, "$work/$id-e.jpg", $e['scale'], 'enlarging');
                    $out['up_local'] = ["$work/$id-e.jpg", 'enlarged ' . $e['scale'] . '×'];
                } else $notes[] = 'already large, not enlarged';
                $e2 = $cur !== $orig && !$up ? self::enlargeInfo(['path' => $cur]) : ['ok' => false];   // colour only: enlarged
                if ($e2['ok']) {
                    $enlarge($cur, "$work/$id-f.jpg", $e2['scale'], 'all fixes: enlarging the result');
                    $cur = "$work/$id-f.jpg";
                    $parts[] = 'enlarged ' . $e2['scale'] . '×';
                }
            }
            if (!$out) return ['state' => 'skipped', 'note' => ucfirst(implode('; ', $notes) ?: 'nothing to change') . '.'];
            // (Colour, then cloud AI, is the "cloud" version already: no copy of it as All fixes.)
            if (count($parts) > 1 && !in_array($cur, array_column($out, 0), true)) $out['fixed'] = [$cur, implode(', ', $parts), $fixSet, $up];
        } else {
        // Each fix on its own (on this PC, then cloud AI on that result, or cloud AI only).
        if (in_array('deblur', $steps, true)) {
            if ($engine !== 'cloud') {
                $deblur($orig, "$work/$id-d.jpg", 'removing blur');
                $out['local'] = ["$work/$id-d.jpg", 'blur removed'];
            }
            if ($big) {
                // over 2K: no cloud AI (see above)
            } elseif ($engine === 'chain') {
                $cloud("$work/$id-d.jpg", 'chain', "$work/$id-dx.jpg", 'cloud AI on the result from this PC', $rot);
                $out['chain'] = ["$work/$id-dx.jpg", 'blur removed, then redrawn by cloud AI'];
            } elseif ($engine === 'cloud') {
                $cloud($orig, 'cloud', "$work/$id-dc.jpg", 'cloud AI removing blur');
                $out['cloud'] = ["$work/$id-dc.jpg", 'blur removed by cloud AI'];
            }
        }
        if (in_array('color', $steps, true)) {
            if (!$tick('correcting colour')) throw new DeblurCancelled();
            $cp = self::autoColour($orig, "$work/$id-c.jpg");
            if ($cp) $out['color'] = ["$work/$id-c.jpg", 'colour corrected', $cp];
            else $notes[] = 'colour already fine';
        }
        if (in_array('enlarge', $steps, true)) {
            $e = self::enlargeInfo(['path' => $orig]);
            if ($engine !== 'cloud' && $e['ok']) {
                $enlarge($orig, "$work/$id-e.jpg", $e['scale'], 'enlarging');
                $out['up_local'] = ["$work/$id-e.jpg", 'enlarged ' . $e['scale'] . '×'];
            }
            if ($engine !== 'local' && $e['cloud_ok']) {
                $cloud($orig, 'up_cloud', "$work/$id-ec.jpg", 'cloud AI enlarging');
                $out['up_cloud'] = ["$work/$id-ec.jpg", 'enlarged by cloud AI'];
            }
            if (!isset($out['up_local']) && !isset($out['up_cloud'])) $notes[] = 'already large, not enlarged';
        }
        if (!$out) return ['state' => 'skipped', 'note' => ucfirst(implode('; ', $notes) ?: 'nothing to change') . '.'];

        // All of them in turn, when more than one applies.
        if (count($out) > 1) {
            $blur = $big ? 'local' : ($engine === 'cloud' ? 'cloud' : ($engine === 'chain' ? 'chain' : 'local'));   // the blur fix the chosen way gave
            $cur = $out[$blur][0] ?? '';
            $parts = $cur !== '' ? [$out[$blur][1]] : [];
            $up = $cur !== '' && $blur !== 'local';   // a cloud AI result is upright; files made on this PC are not
            $fixSet = null;   // the all-fixes version's colour settings
            if (isset($out['color'])) {
                if ($cur === '') {
                    $cur = $out['color'][0];
                    $parts[] = 'colour corrected';
                    $fixSet = $out['color'][2];
                } else {
                    // (Its own file: "-dc" is the cloud AI's blur removal, a version of its own.)
                    if (!$tick('all fixes: correcting colour')) throw new DeblurCancelled();
                    $cp = self::autoColour($cur, "$work/$id-fc.jpg");
                    if ($cp) { $cur = "$work/$id-fc.jpg"; $parts[] = 'colour corrected'; $fixSet = $cp; }
                }
            }
            if ($engine === 'cloud' && isset($out['up_cloud']) && $cur !== '') {
                $cloud($cur, 'up_cloud', "$work/$id-f.jpg", 'all fixes: cloud AI enlarging', $up ? 1 : $rot);
                $cur = "$work/$id-f.jpg"; $up = true;
                $parts[] = $out['up_cloud'][1];
            } elseif (isset($out['up_local']) && $cur !== '' && self::enlargeInfo(['path' => $cur])['ok']) {
                $enlarge($cur, "$work/$id-f.jpg", self::enlargeInfo(['path' => $cur])['scale'], 'all fixes: enlarging');
                $cur = "$work/$id-f.jpg";
                $parts[] = $out['up_local'][1];
            }
            if (count($parts) > 1) $out['fixed'] = [$cur, implode(', ', $parts), $fixSet, $up];
        }
        }   // (the quick way above, or the others)

        // Best size: a 4x enlargement also gets its 2x size (made from the 4x), to choose between.
        if (str_ends_with($out['up_local'][1] ?? '', '4×')) {
            foreach (['up_local' => 'up_local_2x', 'fixed' => 'fixed_2x'] as $k4 => $k2) {
                if (!isset($out[$k4]) || !str_ends_with($out[$k4][1], '4×')) continue;
                self::halfSize($out[$k4][0], "$work/$id-$k2.jpg");
                $out[$k2] = ["$work/$id-$k2.jpg", substr($out[$k4][1], 0, -strlen('4×')) . '2×', $out[$k4][2] ?? null, $out[$k4][3] ?? false];
            }
        }
        $out = array_filter(array_merge(array_fill_keys(self::BATCH_KINDS, null), $out));

        // Save every version as a copy, and keep it as the photo's version of its kind.
        if (!$tick('saving')) throw new DeblurCancelled();
        if (!is_dir(self::jobsDir())) @mkdir(self::jobsDir(), 0777, true);
        $versions = [];
        foreach ($out as $kind => $o) {
            [$file, $label] = $o;
            $jpg = self::jobFile($id, $kind, 'jpg');
            if (!copy($file, $jpg)) throw new RuntimeException('Could not keep the result.');
            [$w, $h] = getimagesize($jpg) ?: [0, 0];
            @unlink(self::jobFile($id, $kind, 'auto'));
            $title = str_starts_with($kind, 'fixed') ? 'All fixes: ' . $label : ucfirst($label);
            self::writeJson(self::jobFile($id, $kind, 'json'), [
                'state' => 'done', 'started' => $t0, 'seconds' => time() - $t0, 'width' => (int)$w, 'height' => (int)$h, 'updated' => time(),
                'batch' => $batchId, 'batch_steps' => $steps, 'batch_engine' => $engine, 'batch_fal' => $fal, 'label' => 'Batch: ' . $title,
            ] + (!empty($o[2]) ? ['settings' => $o[2]] : []) + (!empty($o[3]) ? ['upright' => true] : []));
            try {
                $res = self::save($row, $kind, 'copy');
            } finally {
                @unlink($jpg);   // the saved copy stands for the version from here on (resultFile)
            }
            $versions[] = ['kind' => $kind, 'label' => $title, 'name' => $res['name'], 'saved_id' => (string)($res['image']['id'] ?? ''),
                           'width' => (int)$w, 'height' => (int)$h];
        }
        $n = count($versions);
        $res = ['state' => 'done', 'versions' => $versions, 'saved' => $versions[$n - 1]['name'],
                'note' => ($n > 1 ? "$n versions saved: " : 'Saved: ') . implode('; ', array_column($versions, 'label'))
                    . ($notes ? ' (' . implode('; ', $notes) . ')' : '') . '.'];
        // The AI's pick, for the review page and the Compare window (a failed pick is only a note).
        if ($ai) {
            if (!$tick('AI comparing the versions')) throw new DeblurCancelled();
            try {
                $res['ai'] = self::aiPick($row, $versions) + ['batch' => $batchId];
                self::writeJson(self::jobFile($id, 'ai', 'json'), $res['ai']);
            } catch (DeblurCancelled $e) {
                throw $e;
            } catch (Throwable $e) {
                $res['ai'] = ['error' => $e->getMessage()];
            }
        }
        return $res;
    }

    /** The 2x size of a 4x enlargement: halved with GD's area-averaging resampler. */
    private static function halfSize(string $in, string $to): void {
        $src = @imagecreatefromjpeg($in);
        if (!$src) throw new RuntimeException('Could not read the enlargement.');
        $w = intdiv(imagesx($src), 2);
        $h = intdiv(imagesy($src), 2);
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        if (!imagejpeg($dst, $to, 95)) throw new RuntimeException('Could not write the 2× version.');
    }

    /** Whether photo $id already has a version from a batch with these $steps. */
    private static function batchAlreadyDone(string $id, array $steps, string $engine = 'local', array $fal = []): bool {
        foreach (self::BATCH_KINDS as $k) {
            $j = self::jobStatus($id, $k);
            if (($j['state'] ?? '') === 'done' && !empty($j['saved']) && ($j['batch_steps'] ?? null) === $steps
                && ($j['batch_engine'] ?? 'local') === $engine && (array)($j['batch_fal'] ?? []) === $fal) return true;
        }
        return false;
    }

    // ---- AI pick (batch): which version to keep, judged by Claude with the describing key ----

    private const JUDGE_SYSTEM = 'You compare versions of one family photo made by automatic repair steps (blur removal, '
        . 'colour correction, AI enlargement) and choose the one the owner should keep in place of the original. '
        . 'Judge in this order. 1. Faces: every face must still look natural and like the same person. Reject any '
        . 'version where a face is distorted, smeared, waxy or plastic-looking, or has changed eyes, teeth, mouth, '
        . 'skin or expression. Also reject a version that redrew someone: sharp and natural-looking, but no longer '
        . 'quite the same person (a different face shape, hairline, hair colour or curl, eyebrows, nose or age). '
        . 'Compare each face with the original\'s, not only with the other versions. 2. No new artifacts: halos, ringing, painted or oil-paint texture, blotches, '
        . 'over-sharpening, colour casts. 3. Then prefer more real detail and better, natural colour. Bigger is '
        . 'not better by itself: choose an enlarged version only if its close-ups look natural, and between the '
        . '2x and 4x sizes of the same version choose 4x only if it looks as natural as 2x. Choose the original '
        . 'when no version is clearly better.';

    private static function judge(): ?Claude {
        $s = pf_load_settings();
        if (Describer::backendOf($s) !== 'anthropic' || trim((string)($s['api_key'] ?? '')) === '') return null;
        return new Claude(trim((string)$s['api_key']), (string)($s['model'] ?? Claude::DEFAULT_MODEL));
    }

    /** Whether a batch can have the AI pick (Claude is the describing AI and has its key). */
    public static function aiAvailable(): bool {
        require_once __DIR__ . '/Describer.php';
        require_once __DIR__ . '/Claude.php';
        return self::judge() !== null;
    }

    private static function imageBlock(string $jpeg): array {
        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($jpeg)]];
    }

    /** Close-ups of $boxes (fractions of the upright picture), each 40% larger than the box, at the
     *  picture's own resolution (at most $max px), so faces and enlargement show as they really are. */
    private static function closeUps(string $path, array $boxes, int $max = 512): array {
        [$im, $o] = Enhance::load($path);
        $im = Enhance::orient($im, $o);
        $W = imagesx($im);
        $H = imagesy($im);
        $out = [];
        foreach ($boxes as $b) {
            $bw = (float)$b['w'] * 1.4;
            $bh = (float)$b['h'] * 1.4;
            $x0 = (int)max(0, ((float)$b['x'] + (float)$b['w'] / 2 - $bw / 2) * $W);
            $y0 = (int)max(0, ((float)$b['y'] + (float)$b['h'] / 2 - $bh / 2) * $H);
            $cw = (int)max(8, min($W - $x0, $bw * $W));
            $ch = (int)max(8, min($H - $y0, $bh * $H));
            $crop = imagecrop($im, ['x' => $x0, 'y' => $y0, 'width' => $cw, 'height' => $ch]);
            if (!$crop) continue;
            if (max($cw, $ch) > $max) $crop = Enhance::fit($crop, $max);
            ob_start();
            imagejpeg($crop, null, 90);
            $out[] = (string)ob_get_clean();
        }
        return $out;
    }

    /** Ask Claude which of the photo's $versions to keep. It sees each one whole and in close-ups
     *  of the faces (or of the centre) at its own resolution. Returns [kind ('original' or a
     *  version's kind), reason, distorted kinds, faces seen]. */
    private static function aiPick(array $row, array $versions): array {
        require_once __DIR__ . '/Describer.php';
        require_once __DIR__ . '/Claude.php';
        $c = self::judge();
        if (!$c) throw new RuntimeException('it needs Claude as the describing AI, with its API key');
        $orig = (string)$row['path'];
        $view = fn(string $p) => self::imageBlock(Thumb::prepareForApi($p, 1024)['bytes']);
        $box = ['type' => 'object', 'additionalProperties' => false, 'required' => ['x', 'y', 'w', 'h'],
                'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number'], 'w' => ['type' => 'number'], 'h' => ['type' => 'number']]];
        $f = $c->structured('You locate human faces in photos.', [$view($orig), ['type' => 'text', 'text' =>
            'List up to 3 of the largest human faces in this photo, each as a box with x, y, w and h given as fractions (0 to 1) of the '
            . "picture's width and height, measured from its top-left corner. Return an empty list if there are no faces."]],
            ['type' => 'object', 'additionalProperties' => false, 'required' => ['faces'], 'properties' => ['faces' => ['type' => 'array', 'items' => $box]]], 'low', 2000);
        $boxes = [];
        foreach ((array)($f['faces'] ?? []) as $b) {
            if (!is_array($b)) continue;
            $x = max(0.0, min(1.0, (float)($b['x'] ?? 0))); $y = max(0.0, min(1.0, (float)($b['y'] ?? 0)));
            $w = min(1.0 - $x, (float)($b['w'] ?? 0)); $h = min(1.0 - $y, (float)($b['h'] ?? 0));
            if ($w > 0.005 && $h > 0.005) $boxes[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        }
        $boxes = array_slice($boxes, 0, 3);
        $faces = (bool)$boxes;
        if (!$faces) $boxes = [['x' => 0.3, 'y' => 0.3, 'w' => 0.4, 'h' => 0.4]];
        $cands = [['id' => 'O', 'kind' => 'original', 'label' => 'Original', 'path' => $orig]];
        foreach ($versions as $i => $v) {
            $vr = ($v['saved_id'] ?? '') !== '' ? Db::getById((string)$v['saved_id']) : null;
            if ($vr && is_file((string)$vr['path'])) $cands[] = ['id' => 'V' . ($i + 1), 'kind' => $v['kind'], 'label' => $v['label'], 'path' => (string)$vr['path']];
        }
        if (count($cands) < 2) throw new RuntimeException('there are no versions to compare');
        $content = [['type' => 'text', 'text' => 'Candidates for one photo follow: the original (O) and ' . (count($cands) - 1)
            . ' repaired versions. For each: the whole picture, then ' . ($faces ? 'close-ups of the faces' : 'a close-up of the centre')
            . " at that version's own resolution (an enlarged version's close-ups are larger and show its real detail)."]];
        foreach ($cands as $cd) {
            [$w, $h] = pf_image_size($cd['path']) ?? [0, 0];
            $content[] = ['type' => 'text', 'text' => "Candidate {$cd['id']}: {$cd['label']}, {$w}×{$h} px. Whole picture:"];
            $content[] = $view($cd['path']);
            $content[] = ['type' => 'text', 'text' => "Candidate {$cd['id']} close-ups:"];
            foreach (self::closeUps($cd['path'], $boxes) as $jpg) $content[] = self::imageBlock($jpg);
        }
        $content[] = ['type' => 'text', 'text' => 'Which candidate should be kept? Answer with its letter-number (O, V1, V2...), '
            . 'the candidates whose faces look distorted (empty list if none), and one short plain-English sentence saying why.'];
        $ids = array_column($cands, 'id');
        $r = $c->structured(self::JUDGE_SYSTEM, $content, ['type' => 'object', 'additionalProperties' => false, 'required' => ['best', 'distorted', 'reason'],
            'properties' => ['best' => ['type' => 'string', 'enum' => $ids], 'distorted' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $ids]],
                             'reason' => ['type' => 'string']]], 'medium', 8000);
        $byId = array_column($cands, 'kind', 'id');
        $best = $byId[(string)($r['best'] ?? '')] ?? 'original';
        $distorted = array_values(array_filter(array_map(fn($x) => $byId[(string)$x] ?? null, (array)($r['distorted'] ?? []))));
        if (in_array($best, $distorted, true)) $best = 'original';   // never keep a version it says distorts a face
        return ['kind' => $best, 'reason' => trim((string)($r['reason'] ?? '')), 'distorted' => $distorted, 'faces' => $faces];
    }

    // ---- Reviewing a batch: every photo with its versions, and replacing the chosen originals ----

    private static function batchReplacedFile(): string { return self::dir() . '/batch-replaced.json'; }

    /** Where batch $batchId's review decisions are: batch-replaced.json for the current batch,
     *  batches/<id>.replaced.json for an earlier one. */
    private static function replacedFileFor(string $batchId): string {
        $cur = json_decode((string)@file_get_contents(self::batchFile()), true);
        return is_array($cur) && ($cur['id'] ?? '') === $batchId ? self::batchReplacedFile() : self::batchesDir() . "/$batchId.replaced.json";
    }

    /** The current batch and its decisions into batches/, before a new batch replaces them. */
    private static function batchArchive(): void {
        $b = self::batchStatus();
        if (!$b || !self::validBatchId((string)($b['id'] ?? ''))) return;
        $dir = self::batchesDir();
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        unset($b['cancelling']);
        self::writeJson("$dir/{$b['id']}.json", $b);
        $r = json_decode((string)@file_get_contents(self::batchReplacedFile()), true);
        if (is_array($r) && ($r['batch'] ?? '') === $b['id']) self::writeJson("$dir/{$b['id']}.replaced.json", $r);
        $files = array_filter(glob("$dir/*.json") ?: [], fn($p) => preg_match('/^[a-f0-9]{8}\.json$/', basename($p)));
        usort($files, fn($x, $y) => filemtime($y) <=> filemtime($x));
        foreach (array_slice($files, self::BATCH_HISTORY) as $old) {
            @unlink($old);
            @unlink(substr($old, 0, -5) . '.replaced.json');
        }
    }

    /** Photos of batch $batchId already replaced from the review page: id => [kind, name, at]. */
    private static function batchReplaced(string $batchId): array {
        $r = json_decode((string)@file_get_contents(self::replacedFileFor($batchId)), true);
        return is_array($r) && ($r['batch'] ?? '') === $batchId && is_array($r['items'] ?? null) ? $r['items'] : [];
    }

    /** "Use the AI's pick automatically": the version the AI picked replaces the photo's original
     *  (kept beside it as "(original)", so Restore the original can put it back), as the review's
     *  Replace would; when the AI picks the original, the photo is marked kept. Returns the item. */
    private static function batchAutoApply(string $batchId, array $it): array {
        $ai = $it['ai'] ?? null;
        if (($it['state'] ?? '') !== 'done' || !is_array($ai) || !empty($ai['error']) || empty($ai['kind'])) return $it;
        $id = (string)$it['id'];
        $rec = json_decode((string)@file_get_contents(self::batchReplacedFile()), true);
        if (!is_array($rec) || ($rec['batch'] ?? '') !== $batchId) $rec = ['batch' => $batchId, 'items' => [], 'kept' => []];
        if ($ai['kind'] === 'original') {
            $rec['kept'][$id] = time();
            $it['note'] = rtrim((string)($it['note'] ?? ''), '.') . '. AI pick: the original, kept as it was.';
        } else {
            try {
                $row = Db::getById($id);
                if (!$row) throw new RuntimeException('The photo is no longer in the index.');
                // Never a smaller picture by itself: that one waits in the review for the user.
                $ver = null;
                foreach ($it['versions'] ?? [] as $v) if ($v['kind'] === $ai['kind']) $ver = $v;
                [$ow, $oh] = pf_image_size((string)$row['path']) ?? [(int)$row['width'], (int)$row['height']];
                if ($ver && (int)$ver['width'] * (int)$ver['height'] < $ow * $oh) {
                    $it['note'] = rtrim((string)($it['note'] ?? ''), '.') . ". The AI's pick is smaller than the original ({$ver['width']}×{$ver['height']}, the original {$ow}×{$oh}), so it was not used: it waits in the review for you.";
                    return $it;
                }
                $res = self::save($row, (string)$ai['kind'], 'replace', ['pick' => 'auto']);
                $rec['items'][$id] = ['kind' => (string)$ai['kind'], 'name' => $res['name'], 'at' => time(), 'auto' => true];
                $label = '';
                foreach ($it['versions'] ?? [] as $v) if ($v['kind'] === $ai['kind']) $label = lcfirst((string)$v['label']);   // "SeedVR2", "cloud AI" keep their capitals
                $it['note'] = rtrim((string)($it['note'] ?? ''), '.') . '. AI pick used: replaced with the ' . ($label ?: 'chosen') . ' version (original kept).';
            } catch (Throwable $e) {
                $it['note'] = rtrim((string)($it['note'] ?? ''), '.') . '. The AI pick could not be used: ' . $e->getMessage();
                return $it;
            }
        }
        self::writeJson(self::batchReplacedFile(), $rec);
        return $it;
    }

    /** Photos of batch $batchId the user decided to keep as they were: id => time. */
    private static function batchKept(string $batchId): array {
        $r = json_decode((string)@file_get_contents(self::replacedFileFor($batchId)), true);
        if (!is_array($r) || ($r['batch'] ?? '') !== $batchId || !is_array($r['kept'] ?? null)) return [];
        // Never both: a photo replaced after it was kept counts as replaced (records before 1.0.41).
        return array_diff_key($r['kept'], is_array($r['items'] ?? null) ? $r['items'] : []);
    }

    /** Photos $ids of the current batch keep their originals: off the review list. */
    public static function batchKeep(array $ids, ?string $batchId = null): array {
        $b = self::batchStatus($batchId);
        if (!$b) throw new RuntimeException('There is no batch to review.');
        $kept = self::batchKept((string)$b['id']);
        $replaced = self::batchReplaced((string)$b['id']);
        $inBatch = array_flip(array_map(static fn($i) => (string)$i['id'], $b['items'] ?? []));
        $n = 0;
        foreach ($ids as $raw) {
            $id = (string)preg_replace('/[^a-f0-9]/', '', (string)$raw);
            if ($id === '' || !isset($inBatch[$id]) || isset($replaced[$id]) || isset($kept[$id])) continue;
            $kept[$id] = time();
            $n++;
        }
        self::writeJson(self::replacedFileFor((string)$b['id']), ['batch' => $b['id'], 'items' => $replaced, 'kept' => $kept]);
        return ['kept' => $n];
    }

    /** The finished photos of the current batch, $per at a time, each with its versions: the ones
     *  still waiting for a decision, or ($all) every one. With the AI's pick for every waiting photo
     *  (all pages), so they can all be chosen at once. */
    public static function batchReview(int $page, int $per = 40, bool $all = false, ?string $batchId = null): array {
        $b = self::batchStatus($batchId);
        if (!$b) return ['items' => [], 'total' => 0, 'page' => 0, 'per' => $per, 'pending' => 0, 'resolved' => 0, 'ai_picks' => [], 'pending_ids' => []];
        $replaced = self::batchReplaced((string)$b['id']);
        $kept = self::batchKept((string)$b['id']);
        $finished = array_values(array_filter($b['items'] ?? [], fn($i) => ($i['state'] ?? '') === 'done' && !empty($i['versions'])));
        $pending = array_values(array_filter($finished, fn($i) => !isset($replaced[(string)$i['id']]) && !isset($kept[(string)$i['id']])));
        // A version with fewer pixels than its photo is "smaller": the user decides on those one by
        // one, so "Use every AI pick" leaves them out.
        $px = function (string $id): int {
            $r = Db::getById($id);
            [$w, $h] = $r ? (pf_image_size((string)$r['path']) ?? [(int)$r['width'], (int)$r['height']]) : [0, 0];
            return $w * $h;
        };
        $picks = [];
        foreach ($pending as $it) {
            $k = (string)($it['ai']['kind'] ?? '');
            if ($k === '' || $k === 'original' || !empty($it['ai']['error'])) continue;
            foreach ($it['versions'] as $v) {
                if ($v['kind'] !== $k || (int)$v['width'] * (int)$v['height'] < $px((string)$it['id'])) continue;
                $vr = $v['saved_id'] !== '' ? Db::getById($v['saved_id']) : null;
                if ($vr && is_file((string)$vr['path'])) $picks[] = ['id' => (string)$it['id'], 'kind' => $k];
            }
        }
        // Every photo, the ones waiting for a choice first (or, $all false, only those).
        $done = $all ? array_merge($pending, array_values(array_filter($finished, fn($i) => isset($replaced[(string)$i['id']]) || isset($kept[(string)$i['id']])))) : $pending;
        $page = max(0, min($page, intdiv(max(0, count($done) - 1), $per)));
        $items = [];
        foreach (array_slice($done, $page * $per, $per) as $it) {
            $row = Db::getById((string)$it['id']);
            $opx = $row && !isset($replaced[(string)$it['id']]) ? $px((string)$it['id']) : 0;
            $vs = [];
            foreach ($it['versions'] as $v) {
                $vr = $v['saved_id'] !== '' ? Db::getById($v['saved_id']) : null;
                $v['exists'] = $vr && is_file((string)$vr['path']);
                $v['v'] = $vr ? (int)$vr['mtime'] : 0;
                $v['smaller'] = $opx > 0 && (int)$v['width'] * (int)$v['height'] < $opx;
                $vs[] = $v;
            }
            // A replaced photo's original, kept in its folder's Originals folder (Restore), so the page
            // can show it beside the version now in use (1.0.40).
            $orig = null;
            if ($row && isset($replaced[(string)$it['id']])) {
                require_once __DIR__ . '/Restore.php';
                $kp = Restore::keptOriginal((string)$row['path']);
                $kr = $kp !== null ? Db::getById(pf_path_id($kp)) : null;
                if ($kr) $orig = ['id' => (string)$kr['id'], 'v' => (int)$kr['mtime'], 'width' => (int)$kr['width'], 'height' => (int)$kr['height']];
            }
            $items[] = ['id' => (string)$it['id'], 'name' => (string)$it['name'], 'path' => (string)$it['path'],
                        'exists' => $row && is_file((string)$row['path']), 'v' => $row ? (int)$row['mtime'] : 0,
                        'width' => $row ? (int)$row['width'] : 0, 'height' => $row ? (int)$row['height'] : 0,
                        'versions' => $vs, 'ai' => $it['ai'] ?? null, 'replaced' => $replaced[(string)$it['id']] ?? null,
                        'kept' => isset($kept[(string)$it['id']]), 'original' => $orig];
        }
        return ['batch' => ['id' => $b['id'], 'steps' => $b['steps'], 'state' => $b['state'], 'started' => (int)($b['started'] ?? 0)], 'items' => $items,
                'total' => count($done), 'page' => $page, 'per' => $per, 'replaced' => count($replaced), 'kept' => count($kept),
                'pending' => count($pending), 'resolved' => count($finished) - count($pending),
                'ai_picks' => $picks, 'pending_ids' => array_map(static fn($i) => (string)$i['id'], $pending)];
    }

    /** Replace each chosen original ([['id' => .., 'kind' => ..], ...]) with that version, as
     *  "Replace the original" does for one photo. Returns one result per choice. */
    public static function batchReplace(array $choices, ?string $batchId = null): array {
        $b = self::batchStatus($batchId);
        if (!$b) throw new RuntimeException('There is no batch to review.');
        $roots = pf_load_settings()['photo_dirs'] ?? [];
        $rep = self::batchReplaced((string)$b['id']);
        $aiKind = [];
        foreach ($b['items'] ?? [] as $it) $aiKind[(string)$it['id']] = (string)($it['ai']['kind'] ?? '');
        $results = [];
        foreach (array_slice($choices, 0, 50) as $c) {
            $id = (string)preg_replace('/[^a-f0-9]/', '', (string)($c['id'] ?? ''));
            $kind = (string)($c['kind'] ?? '');
            try {
                if (!in_array($kind, self::BATCH_KINDS, true)) throw new RuntimeException('Unknown version.');
                $row = $id !== '' ? Db::getById($id) : null;
                if (!$row) throw new RuntimeException('The photo is no longer in the index.');
                if (!pf_path_inside_roots((string)$row['path'], $roots)) throw new RuntimeException('The photo is outside the photo folders.');
                $res = self::save($row, $kind, 'replace', ($aiKind[$id] ?? '') === $kind ? ['pick' => 'ai'] : []);
                $rep[$id] = ['kind' => $kind, 'name' => $res['name'], 'at' => time()];
                $results[] = ['id' => $id, 'ok' => true, 'image' => $res['image'], 'removed_copy' => $res['removed_copy'], 'kept' => $res['kept']];
            } catch (Throwable $e) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        // A photo replaced now is no longer "kept as it was" (it may have been, by the AI pick).
        self::writeJson(self::replacedFileFor((string)$b['id']), ['batch' => $b['id'], 'items' => $rep, 'kept' => array_diff_key(self::batchKept((string)$b['id']), $rep)]);
        return ['results' => $results, 'stats' => Db::stats()];
    }

    /** deblur.py / enlarge.py for a batch: waits, passing its progress to $tick, and ends it
     *  when $tick says the batch was stopped. */
    private static function runPython(array $cmd, string $progress, string $step, callable $tick): void {
        @unlink($progress);
        $err = self::batchWorkDir() . '/python-stderr.txt';
        $proc = proc_open(array_map([self::class, 'win'], $cmd), [0 => ['pipe', 'r'], 1 => ['file', $err . '.out', 'w'], 2 => ['file', $err, 'w']],
            $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) throw new RuntimeException('Could not start the on-PC AI.');
        fclose($pipes[0]);
        while (true) {
            $running = proc_get_status($proc)['running'];
            $p = json_decode((string)@file_get_contents($progress), true) ?: [];
            if (!$tick($step, (int)($p['done'] ?? 0), (int)($p['total'] ?? 0), (int)($p['eta'] ?? 0))) {
                proc_terminate($proc);
                proc_close($proc);
                throw new DeblurCancelled();
            }
            if (!$running) break;
            usleep(500000);
        }
        proc_close($proc);
        $p = json_decode((string)@file_get_contents($progress), true) ?: [];
        if (($p['state'] ?? '') !== 'done') {
            $last = trim((string)strrchr("\n" . trim((string)@file_get_contents($err)), "\n"));
            throw new RuntimeException(ucfirst($step) . ' failed: ' . ((string)($p['error'] ?? '') ?: ($last !== '' ? mb_substr($last, 0, 200) : 'it stopped without finishing.')));
        }
    }

    /** Enhance's Auto settings (colour, brightness, contrast, gentle sharpening), as its Auto
     *  button gives them, applied to $in; false when Auto finds nothing to change. Pixels stay in
     *  the stored orientation (the final copy takes the original's metadata and Orientation). */
    private static function autoColour(string $in, string $out): ?array {
        [$im] = Enhance::load($in);
        $sample = Enhance::fit(Enhance::fit($im, Enhance::PREVIEW_MAX), 400);
        $p = Enhance::sanitize(Enhance::auto($sample));
        $sample = null;
        if (Enhance::isNeutral($p)) return null;
        [$blur, $bx, $by] = $p['sharpen'] > 0 ? Enhance::blurFor($im) : [null, 0, 0];
        Enhance::apply($im, $p, $blur, $bx, $by);
        $blur = null;
        if (!imagejpeg($im, $out, 95)) throw new RuntimeException('Could not write the colour-corrected picture.');
        return $p;
    }

    // ---- Queue: everything Fix blur / Enlarge is doing, for the Queue page ----

    /** Single-photo jobs that are running, saving, or finished in the last day; and the batch. */
    public static function queue(): array {
        $jobs = [];
        foreach (glob(self::jobsDir() . '/*.json') ?: [] as $f) {
            if (!preg_match('/^([a-f0-9]{40})-(local|cloud|chain|up_local|up_cloud)\.json$/', basename($f), $m)) continue;   // a batch's results are listed with the batch
            [, $id, $kind] = $m;
            $j = self::jobStatus($id, $kind);
            if (($j['state'] ?? 'none') === 'none' || !empty($j['batch'])) continue;   // a batch's versions are listed with the batch
            $active = ($j['state'] ?? '') === 'running' || !empty($j['autosave']);
            $updated = (int)($j['updated'] ?? @filemtime($f));
            if (!$active && $updated < time() - 86400) continue;
            $row = Db::getById($id);
            $jobs[] = [
                'id' => $id, 'kind' => $kind, 'active' => $active, 'updated' => $updated,
                'name' => $row ? basename((string)$row['path']) : '(no longer in the index)', 'path' => $row ? (string)$row['path'] : '',
                'state' => (string)($j['state'] ?? ''), 'done' => (int)($j['done'] ?? 0), 'total' => (int)($j['total'] ?? 0), 'eta' => (int)($j['eta'] ?? 0),
                'saved' => (string)($j['saved'] ?? ''), 'error' => (string)($j['error'] ?? ($j['save_error'] ?? '')),
            ];
        }
        usort($jobs, fn($a, $b) => [$b['active'], $b['updated']] <=> [$a['active'], $a['updated']]);
        $batch = self::batchStatus();
        $active = count(array_filter($jobs, fn($j) => $j['active'])) + ($batch && ($batch['state'] ?? '') === 'running' ? 1 : 0);
        // Cleared from the lists (queueClear): a job until it changes again; a finished batch for good.
        $cl = self::cleared();
        $jobs = array_values(array_filter($jobs, fn($j) => $j['active'] || ($cl['jobs'][$j['id'] . '-' . $j['kind']] ?? 0) < $j['updated']));
        if ($batch && ($batch['state'] ?? '') !== 'running' && in_array((string)$batch['id'], $cl['batches'], true)) $batch = null;
        // Earlier batches, newest first: a summary each (Review opens one with batch_review&batch=<id>).
        $history = [];
        foreach (glob(self::batchesDir() . '/*.json') ?: [] as $f) {
            if (!preg_match('/^([a-f0-9]{8})\.json$/', basename($f), $m) || in_array($m[1], $cl['batches'], true)) continue;
            $b = json_decode((string)@file_get_contents($f), true);
            if (!is_array($b) || ($batch && ($batch['id'] ?? '') === $m[1])) continue;
            $history[] = self::batchSummary($b);
        }
        // The current batch, finished, is listed like the earlier ones (Queue's one Batches list, 1.0.41).
        if ($batch && ($batch['state'] ?? '') !== 'running') $history[] = self::batchSummary($batch);
        usort($history, fn($a, $b) => $b['started'] <=> $a['started']);
        return ['jobs' => array_slice($jobs, 0, 100), 'batch' => $batch, 'history' => $history, 'active' => $active];
    }

    /** One batch in a line, for Queue: what it did, how many were fixed, replaced, kept, and how
     *  many still wait for the user's choice. */
    private static function batchSummary(array $b): array {
        $id = (string)($b['id'] ?? '');
        $count = array_count_values(array_map(fn($i) => (string)($i['state'] ?? ''), $b['items'] ?? []));
        $replaced = self::batchReplaced($id);
        $kept = self::batchKept($id);
        $waiting = 0;
        foreach ($b['items'] ?? [] as $i) {
            $iid = (string)($i['id'] ?? '');
            if (($i['state'] ?? '') === 'done' && !empty($i['versions']) && !isset($replaced[$iid]) && !isset($kept[$iid])) $waiting++;
        }
        return ['id' => $id, 'steps' => $b['steps'] ?? [], 'engine' => $b['engine'] ?? 'local', 'fal' => $b['fal'] ?? [],
                'state' => $b['state'] ?? '', 'started' => (int)($b['started'] ?? 0), 'finished' => (int)($b['finished'] ?? $b['updated'] ?? 0),
                'done' => (int)($count['done'] ?? 0), 'skipped' => (int)($count['skipped'] ?? 0), 'error' => (int)($count['error'] ?? 0),
                'not_done' => (int)($count['cancelled'] ?? 0) + (int)($count['queued'] ?? 0),
                'replaced' => count($replaced), 'kept' => count($kept), 'waiting' => $waiting, 'note' => (string)($b['note'] ?? '')];
    }

    /** What Queue's lists leave out: ['jobs' => ["<id>-<kind>" => when cleared], 'batches' => [ids]]. */
    private static function cleared(): array {
        $c = json_decode((string)@file_get_contents(self::clearedFile()), true);
        return ['jobs' => is_array($c['jobs'] ?? null) ? $c['jobs'] : [], 'batches' => array_values(array_map('strval', (array)($c['batches'] ?? [])))];
    }

    /** Clear from Queue's lists (the photos and their versions are not touched): ['batch' => id] a
     *  finished batch (current or earlier); ['job' => ['id', 'kind']] one finished photo job;
     *  ['jobs' => 'finished'] every finished photo job. Returns queue(). */
    public static function queueClear(array $in): array {
        $c = self::cleared();
        $now = time();
        if (isset($in['batch'])) {
            $id = (string)$in['batch'];
            if (!self::validBatchId($id)) throw new InvalidArgumentException('Unknown batch.');
            $b = self::batchStatus($id);
            if ($b && ($b['state'] ?? '') === 'running') throw new RuntimeException('That batch is still running: stop it first.');
            if (!in_array($id, $c['batches'], true)) $c['batches'][] = $id;
        } elseif (isset($in['job']) && is_array($in['job'])) {
            $id = (string)preg_replace('/[^a-f0-9]/', '', (string)($in['job']['id'] ?? ''));
            $kind = (string)($in['job']['kind'] ?? '');
            if ($id === '' || !in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('Unknown job.');
            $c['jobs']["$id-$kind"] = $now;
        } elseif (($in['jobs'] ?? '') === 'finished') {
            foreach (self::queue()['jobs'] as $j) if (!$j['active']) $c['jobs'][$j['id'] . '-' . $j['kind']] = $now;
        } else {
            throw new InvalidArgumentException('Nothing to clear.');
        }
        // Entries for jobs older than a day no longer matter (queue() lists a day back).
        $c['jobs'] = array_filter($c['jobs'], fn($t) => $t > $now - 3 * 86400);
        self::writeJson(self::clearedFile(), $c);
        return self::queue();
    }

    // ---- Helpers ----

    public static function writeJson(string $file, array $data): void {
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $tmp = $file . '.' . getmypid() . '.tmp';   // its own name: two writers never share one
        if (@file_put_contents($tmp, json_encode($data)) === false) return;
        // Windows refuses to replace a file another process is reading at that instant (the page
        // and Queue poll often): try again for up to 2 seconds rather than lose the write.
        for ($i = 0; $i < 100; $i++) {
            if (@rename($tmp, $file)) return;
            usleep(20000);
        }
        @unlink($tmp);
    }

    public static function win(string $p): string { return str_replace('/', '\\', $p); }

    /** The installed copy's own php.exe; else (a source checkout) the PHP running this code. */
    public static function phpExe(): string {
        foreach ([PF_ROOT . '/php/php.exe',
                  strtolower(basename(PHP_BINARY)) === 'php.exe' ? PHP_BINARY : '',
                  php_ini_loaded_file() ? dirname(php_ini_loaded_file()) . '/php.exe' : ''] as $c) {
            if ($c !== '' && is_file($c)) return self::win($c);
        }
        throw new RuntimeException('php.exe not found.');
    }

    /** Started through ShellExecute (pf-helper.ps1 "launch"), hidden, inheriting nothing. */
    public static function launch(string $file, array $args): void {
        [$exit, , $err] = pf_helper('launch', json_encode(['file' => $file, 'args' => $args, 'hidden' => true]));
        if ($exit !== 0) throw new RuntimeException('Could not start: ' . trim((string)$err));
    }
}

/** A batch was stopped (Deblur::runBatch). */
final class DeblurCancelled extends RuntimeException {}
