<?php
/** Shared storage/encoding policy. No shell commands or production services required. */
function mediaUploadCapabilities(): array {
    $gd = function_exists('gd_info') ? gd_info() : [];
    try { $imagick = class_exists('Imagick') && (bool)Imagick::queryFormats('WEBP'); }
    catch (Throwable $e) { $imagick = false; }
    return ['gd' => function_exists('imagecreatetruecolor'), 'imagewebp' => function_exists('imagewebp'),
        'gd_webp' => !empty($gd['WebP Support']) && function_exists('imagewebp'),
        'imagick' => class_exists('Imagick'), 'imagick_webp' => $imagick];
}

function mediaUploadLimit(string $key, int $default): int {
    $value = function_exists('env') ? env($key, $default) : getenv($key);
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: $default;
}

/** Bound decoding before allocating pixels, including files smaller than the byte cap. */
function mediaImageValidate(string $path): array {
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
        throw new InvalidArgumentException('Choose a valid JPG, PNG, WebP or GIF image.');
    }
    $size = filesize($path); $stream = fopen($path, 'rb');
    try {
        $head = fread($stream, 12); fseek($stream, max(0, $size - 12)); $tail = stream_get_contents($stream);
    } finally { fclose($stream); }
    if (($info[2] === IMAGETYPE_JPEG && substr($tail, -2) !== "\xff\xd9")
        || ($info[2] === IMAGETYPE_PNG && substr($tail, -12) !== "\0\0\0\0IEND\xae\x42\x60\x82")
        || ($info[2] === IMAGETYPE_WEBP && (strlen($head) !== 12 || unpack('V', substr($head, 4, 4))[1] + 8 !== $size))
        || ($info[2] === IMAGETYPE_GIF && substr($tail, -1) !== ';')) {
        throw new InvalidArgumentException('This image is damaged or incomplete. Please export it again.');
    }
    $limitText = trim(ini_get('memory_limit'));
    $limit = (float)$limitText * match (strtolower(substr($limitText, -1))) { 'g'=>1073741824, 'm'=>1048576, 'k'=>1024, default=>1 };
    $estimate = $info[0] * $info[1] * 5 + 16 * 1024 * 1024;
    if (max($info[0], $info[1]) > 20000 || $info[0] * $info[1] > mediaUploadLimit('MEDIA_IMAGE_MAX_PIXELS', 40000000)
        || ($limit > 0 && memory_get_usage() + $estimate > $limit)) {
        throw new InvalidArgumentException('This image needs too much memory. Please upload a smaller image.');
    }
    $decoder = [IMAGETYPE_JPEG=>'imagecreatefromjpeg', IMAGETYPE_PNG=>'imagecreatefrompng', IMAGETYPE_WEBP=>'imagecreatefromwebp', IMAGETYPE_GIF=>'imagecreatefromgif'][$info[2]];
    [, $animated] = imageUploadGdMetadata($path, $info[2]);
    $warning = false;
    set_error_handler(static function () use (&$warning) { $warning = true; return true; });
    try {
        if (function_exists($decoder) && !($animated && class_exists('Imagick'))) {
            $image = $decoder($path);
            if (!$image || $warning) throw new InvalidArgumentException('This image is damaged or incomplete. Please export it again.');
            unset($image);
        } elseif (class_exists('Imagick')) {
            $image = new Imagick();
            try {
                $image->pingImage($path); $frames=$image->getNumberImages(); $image->clear();
                if($frames>100 || $info[0]*$info[1]*$frames>80000000) throw new InvalidArgumentException('This animation is too large to validate.');
                $image->readImage($path); foreach($image as $frame) $frame->getImageSignature();
            }
            finally { $image->clear(); }
        } else {
            // Headers cannot establish that compressed pixels are valid. Fail closed.
            throw new InvalidArgumentException('Image validation requires PHP GD or Imagick. Ask the host to enable an image decoder.');
        }
    } catch (InvalidArgumentException $e) { throw $e; }
    catch (Throwable $e) { throw new InvalidArgumentException('This image could not be decoded. Please export it again.'); }
    finally { restore_error_handler(); }
    return $info;
}

/** Preserve the bytes PHP received, before any in-place size optimization. */
function mediaImageRememberOriginal(string $path): void {
    if (isset($GLOBALS['mediaUploadOriginals'][$path])) return;
    $copy = tempnam(sys_get_temp_dir(), 'gnci-original-');
    if (!$copy || !copy($path, $copy)) throw new RuntimeException('Could not preserve the original image. Please try again.');
    $GLOBALS['mediaUploadOriginals'][$path] = $copy;
    register_shutdown_function(static function () use ($copy) { if (is_file($copy)) @unlink($copy); });
}

/** Read EXIF orientation (1-8) from JPEG bytes even when PHP's exif extension is unavailable. */
function mediaImageJpegOrientation(string $path): int {
    if (function_exists('exif_read_data')) {
        $orientation = (int)(@exif_read_data($path)['Orientation'] ?? 1);
        return ($orientation >= 1 && $orientation <= 8) ? $orientation : 1;
    }
    $stream = @fopen($path, 'rb');
    if (!$stream) return 1;
    try {
        if (fread($stream, 2) !== "\xff\xd8") return 1;
        while (!feof($stream)) {
            $byte = fread($stream, 1);
            if ($byte === '' || $byte === false) break;
            if ($byte !== "\xff") continue;
            do { $marker = fread($stream, 1); } while ($marker === "\xff");
            if ($marker === '' || $marker === false) break;
            $code = ord($marker);
            if ($code === 0xda || $code === 0xd9) break;
            if ($code === 0x01 || ($code >= 0xd0 && $code <= 0xd8)) continue;
            $lenBytes = fread($stream, 2);
            if (strlen($lenBytes) !== 2) break;
            $length = unpack('n', $lenBytes)[1] - 2;
            if ($length < 0) break;
            if ($code !== 0xe1 || $length > 131072) {
                if (fseek($stream, $length, SEEK_CUR) !== 0) break;
                continue;
            }
            $payload = $length > 0 ? fread($stream, $length) : '';
            if (strlen($payload) !== $length || !str_starts_with($payload, "Exif\0\0")) continue;
            $tiff = substr($payload, 6);
            $tiffLen = strlen($tiff);
            if ($tiffLen < 8) continue;
            $order = substr($tiff, 0, 2);
            if ($order !== 'II' && $order !== 'MM') continue;
            $u16 = $order === 'II' ? 'v' : 'n';
            $u32 = $order === 'II' ? 'V' : 'N';
            if (unpack($u16, substr($tiff, 2, 2))[1] !== 42) continue;
            $ifd = unpack($u32, substr($tiff, 4, 4))[1];
            if ($ifd + 2 > $tiffLen) continue;
            $count = min(128, unpack($u16, substr($tiff, $ifd, 2))[1]);
            for ($i = 0; $i < $count; $i++) {
                $entry = $ifd + 2 + $i * 12;
                if ($entry + 12 > $tiffLen) break;
                if (unpack($u16, substr($tiff, $entry, 2))[1] === 0x0112) {
                    $value = unpack($u16, substr($tiff, $entry + 8, 2))[1];
                    return ($value >= 1 && $value <= 8) ? $value : 1;
                }
            }
        }
    } finally { fclose($stream); }
    return 1;
}

/** Write a separate derivative; preserve dimensions, alpha, orientation and the source. */
function mediaImageWebp(string $source, string $target, int $quality = 80): bool {
    $info = mediaImageValidate($source);
    if (!in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) return false;
    [, $animated] = imageUploadGdMetadata($source, $info[2]);
    if ($animated) return false; // Do not flatten APNG; legacy animation remains supported.
    $capabilities = mediaUploadCapabilities();
    if (!$capabilities['gd_webp'] && !$capabilities['imagick_webp']) return false;
    $quality = max(75, min(85, $quality));
    $orientation = $info[2] === IMAGETYPE_JPEG ? mediaImageJpegOrientation($source) : 1;
    try {
        if ($capabilities['gd_webp']) {
            $decoder = $info[2] === IMAGETYPE_JPEG ? 'imagecreatefromjpeg' : 'imagecreatefrompng';
            $image = @$decoder($source);
            if (!$image) throw new RuntimeException('Decode failed');
            try {
                if (!imageistruecolor($image)) imagepalettetotruecolor($image);
                imagealphablending($image, false); imagesavealpha($image, true);
                if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
                if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
                $angle = [3=>180, 5=>90, 6=>-90, 7=>-90, 8=>90][$orientation] ?? 0;
                if ($angle) { $rotated = imagerotate($image, $angle, 0); unset($image); $image = $rotated; }
                if (!@imagewebp($image, $target, $quality)) throw new RuntimeException('Encoding failed');
                clearstatcache(true, $target);
                if (is_file($target) && filesize($target) > IMAGE_UPLOAD_MAX_BYTES && $quality > 75) {
                    @imagewebp($image, $target, 75);
                }
            } finally { unset($image); }
        } else {
            $image = new Imagick($source);
            try { $image->autoOrient(); $image->stripImage(); $image->setImageFormat('webp'); $image->setImageCompressionQuality($quality); $image->writeImage($target); }
            finally { $image->clear(); }
        }
        clearstatcache(true, $target);
        if (!is_file($target) || !filesize($target) || filesize($target) > IMAGE_UPLOAD_MAX_BYTES || (@getimagesize($target)[2] ?? 0) !== IMAGETYPE_WEBP) throw new RuntimeException('Invalid derivative');
        $hash = hash_file('sha256', $source);
        $GLOBALS['imageUploadOriginalHashes'][hash_file('sha256', $target)] = $GLOBALS['imageUploadOriginalHashes'][$hash] ?? $hash;
        return true;
    } catch (Throwable $e) {
        if (is_file($target)) @unlink($target);
        error_log('Media WebP conversion unavailable; retained validated original format.');
        return false;
    }
}

function mediaImageArchiveDirectory(): string {
    return defined('MEDIA_ORIGINALS_DIRECTORY') ? MEDIA_ORIGINALS_DIRECTORY : dirname(__DIR__) . '/config/image-originals/uploads';
}

/** Inspect the nearest existing parent as well as an already-created manifest. */
function mediaImageArchiveWritable(): bool {
    $directory = mediaImageArchiveDirectory(); $parent = $directory;
    while (!is_dir($parent) && dirname($parent) !== $parent) $parent = dirname($parent);
    return is_writable($parent) && (!is_file($directory . '/manifest.jsonl') || is_writable($directory . '/manifest.jsonl'));
}

/** Originals stay private; the web PHP user must own or be allowed to write this directory. */
function mediaImageArchive(string $original, string $extension): string {
    if (!in_array($extension, ['jpg','jpeg','png','gif','webp'], true)) throw new InvalidArgumentException('Invalid original image format.');
    $archiveDir = mediaImageArchiveDirectory();
    if ((!is_dir($archiveDir) && !@mkdir($archiveDir, 0700, true) && !is_dir($archiveDir)) || !mediaImageArchiveWritable()) {
        throw new RuntimeException('The server cannot write the private original-image backup folder. Ask your administrator to check its ownership and permissions, then retry.');
    }
    $archive = $archiveDir . '/' . hash_file('sha256', $original) . '.' . $extension;
    if (!is_file($archive)) {
        $handle = @fopen($archive, 'x+b');
        if (!$handle) throw new RuntimeException('Could not preserve the original image.');
        $input = fopen($original, 'rb');
        try { $copied = stream_copy_to_stream($input, $handle); }
        finally { fclose($input); fclose($handle); }
        if ($copied !== filesize($original)) { @unlink($archive); throw new RuntimeException('Could not preserve the complete original image.'); }
    }
    if (!hash_equals(hash_file('sha256', $original), hash_file('sha256', $archive))) throw new RuntimeException('Original image backup verification failed.');
    return $archive;
}

function mediaUploadStore(array &$file, string &$destination, int $quality = 80): bool {
    $source = $file['tmp_name'] ?? '';
    if (!is_string($source) || !is_uploaded_file($source)) return false;
    $root = realpath(dirname(__DIR__) . '/uploads'); $parent = realpath(dirname($destination));
    if (!$root || !$parent || !str_starts_with(str_replace('\\','/',$parent).'/',str_replace('\\','/',$root).'/') || !preg_match('/^[a-f0-9]{32}\.[a-z0-9]+$/D',basename($destination))) throw new RuntimeException('Invalid media storage destination.');
    if (file_exists($destination)) throw new RuntimeException('The upload filename is already in use. Please retry.');
    $extension = strtolower(pathinfo($destination, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) return move_uploaded_file($source, $destination);
    mediaImageValidate($source);
    $archive = mediaImageArchive($GLOBALS['mediaUploadOriginals'][$source] ?? $source, $extension);
    // The uploaded source remains archived even if publication or its DB transaction fails.
    $webp = preg_replace('/\.[^.]+$/', '.webp', $destination);
    if (in_array($extension, ['jpg', 'jpeg', 'png'], true) && !file_exists($webp) && mediaImageWebp($source, $webp, $quality)) {
        $destination = $webp;
    } elseif (!move_uploaded_file($source, $destination)) return false;
    clearstatcache(true, $destination);
    $file['size'] = filesize($destination);
    $file['type'] = imageUploadMime($destination);
    $record = ['path'=>'/uploads/'.substr(str_replace('\\','/',realpath($destination)),strlen(str_replace('\\','/',$root))+1),
        'original'=>basename($archive),'stored_sha256'=>hash_file('sha256',$destination),'original_bytes'=>filesize($archive),'stored_bytes'=>$file['size']];
    $line = json_encode($record, JSON_UNESCAPED_SLASHES) . "\n";
    if (@file_put_contents(dirname($archive).'/manifest.jsonl',$line,FILE_APPEND|LOCK_EX)!==strlen($line)) {
        @unlink($destination); // Only the derivative just created; archived original remains intact.
        throw new RuntimeException('Could not record the original image backup. Please retry.');
    }
    return true;
}
