<?php
// Run as the web PHP account, e.g. docker compose exec -T --user www-data web php tests/media-archive-permissions-test.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/image-upload.php';
$path = tempnam(sys_get_temp_dir(), 'gnci-archive-probe-'); $archive = null; $created = false;
try {
    $image = imagecreatetruecolor(4, 4);
    imagefill($image, 0, 0, imagecolorallocate($image, random_int(0,255), random_int(0,255), random_int(0,255)));
    imagepng($image, $path); unset($image);
    $expected = mediaImageArchiveDirectory() . '/' . hash_file('sha256', $path) . '.png';
    $created = !file_exists($expected);
    $archive = mediaImageArchive($path, 'png');
    if (!mediaImageArchiveWritable() || hash_file('sha256', $archive) !== hash_file('sha256', $path)) throw new RuntimeException('Original archive verification failed.');
    // Opening in append mode proves the website account can append without altering existing entries.
    $manifest = fopen(mediaImageArchiveDirectory() . '/manifest.jsonl', 'ab');
    if (!$manifest) throw new RuntimeException('Original manifest is not writable.');
    fclose($manifest);
    echo "PASS: private original backup and manifest are writable by this PHP user; backup hash verified.\n";
} finally {
    if ($created && $archive && is_file($archive)) unlink($archive);
    if (is_file($path)) unlink($path);
}
