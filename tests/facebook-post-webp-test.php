<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/facebook-post-image.php';

$caps = mediaUploadCapabilities();
if (!$caps['gd_webp'] && !$caps['imagick_webp']) {
    fwrite(STDERR, "WebP test requires PHP GD (with WebP) or Imagick (with WEBP).\n");
    exit(1);
}

$checks = 0;
function fbWebpCheck(bool $condition, string $message): void {
    global $checks;
    if (!$condition) {
        throw new RuntimeException("FAIL: $message");
    }
    $checks++;
}

function makeFixtureBytes(string $format, bool $alpha = false): string {
    $img = imagecreatetruecolor(64, 48);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    $bg = $alpha ? imagecolorallocatealpha($img, 23, 107, 66, 64) : imagecolorallocate($img, 23, 107, 66);
    imagefilledrectangle($img, 0, 0, 63, 47, $bg);
    $accent = imagecolorallocate($img, 240, 200, 60);
    imagefilledrectangle($img, 10, 10, 53, 37, $accent);
    ob_start();
    if ($format === 'jpg') imagejpeg($img, null, 90);
    elseif ($format === 'png') imagepng($img, null, 6);
    elseif ($format === 'webp') imagewebp($img, null, 80);
    $bytes = (string)ob_get_clean();
    unset($img);
    return $bytes;
}

$workDir = sys_get_temp_dir() . '/gnci-fb-webp-test-' . bin2hex(random_bytes(6));
$fbDir = $workDir . '/facebook';
$backupDir = $workDir . '/originals';
mkdir($fbDir, 0755, true);
mkdir($backupDir, 0700, true);

// Use an in-memory SQLite PDO when available, or temporary MySQL table via getDB().
// Prefer MySQL temporary table so SQL matches production MySQL syntax exactly.
$db = getDB();
$db->exec("
    CREATE TEMPORARY TABLE media_library (
        media_id INT AUTO_INCREMENT PRIMARY KEY,
        file_name VARCHAR(255) NOT NULL,
        file_type VARCHAR(100) NOT NULL,
        file_size INT NOT NULL,
        file_path VARCHAR(500) NOT NULL,
        created_by INT DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    )
");

try {
    // 1. Future fetched JPEG post -> stored as WebP
    $jpgBytes = makeFixtureBytes('jpg');
    $jpgId = facebookPostStoreImageBytes($db, '403969556396264_900001', $jpgBytes, $fbDir);
    fbWebpCheck($jpgId !== null && $jpgId > 0, 'JPEG download stores media_library row');
    $row = $db->query("SELECT * FROM media_library WHERE media_id = $jpgId")->fetch(PDO::FETCH_ASSOC);
    fbWebpCheck($row['file_name'] === 'fb_403969556396264_900001.webp', 'JPEG stored with .webp filename');
    fbWebpCheck($row['file_type'] === 'webp', 'JPEG stored with file_type=webp');
    fbWebpCheck($row['file_path'] === '/uploads/facebook/fb_403969556396264_900001.webp', 'JPEG stored with .webp file_path');
    $savedFile = $fbDir . '/fb_403969556396264_900001.webp';
    fbWebpCheck(is_file($savedFile) && filesize($savedFile) === (int)$row['file_size'], 'WebP file exists and size matches DB');
    fbWebpCheck((@getimagesize($savedFile)[2] ?? 0) === IMAGETYPE_WEBP, 'Stored file is genuine WebP');

    // 2. Future fetched transparent PNG post -> stored as WebP preserving alpha
    $pngBytes = makeFixtureBytes('png', true);
    $pngId = facebookPostStoreImageBytes($db, '403969556396264_900002', $pngBytes, $fbDir);
    fbWebpCheck($pngId !== null && $pngId > 0, 'Transparent PNG stores media_library row');
    $pngRow = $db->query("SELECT * FROM media_library WHERE media_id = $pngId")->fetch(PDO::FETCH_ASSOC);
    fbWebpCheck($pngRow['file_type'] === 'webp', 'PNG stored as webp');
    $pngSaved = $fbDir . '/fb_403969556396264_900002.webp';
    $decoded = imagecreatefromwebp($pngSaved);
    $alphaVal = (imagecolorat($decoded, 0, 0) >> 24) & 0x7F;
    unset($decoded);
    fbWebpCheck($alphaVal > 0, 'PNG alpha transparency preserved in WebP');

    // 3. Future fetched already-WebP post -> stored cleanly as WebP
    $webpBytes = makeFixtureBytes('webp');
    $webpId = facebookPostStoreImageBytes($db, '403969556396264_900003', $webpBytes, $fbDir);
    fbWebpCheck($webpId !== null && $webpId > 0, 'Existing WebP bytes stored');
    $webpRow = $db->query("SELECT * FROM media_library WHERE media_id = $webpId")->fetch(PDO::FETCH_ASSOC);
    fbWebpCheck($webpRow['file_type'] === 'webp' && str_ends_with($webpRow['file_path'], '.webp'), 'WebP remains WebP');

    // 4. Negative inputs: HTML error page, truncated JPEG, empty, oversized, traversal post ID
    $beforeCount = (int)$db->query('SELECT COUNT(*) FROM media_library')->fetchColumn();
    fbWebpCheck(facebookPostStoreImageBytes($db, 'bad_html', '<html><body>403 Forbidden</body></html>', $fbDir) === null, 'HTML error page rejected');
    fbWebpCheck(facebookPostStoreImageBytes($db, 'bad_trunc', substr($jpgBytes, 0, 40), $fbDir) === null, 'Truncated JPEG rejected');
    fbWebpCheck(facebookPostStoreImageBytes($db, 'bad_empty', '', $fbDir) === null, 'Empty bytes rejected');
    fbWebpCheck(facebookPostStoreImageBytes($db, 'bad_huge', str_repeat('A', IMAGE_UPLOAD_MAX_BYTES + 1), $fbDir) === null, 'Oversized payload rejected');
    fbWebpCheck((int)$db->query('SELECT COUNT(*) FROM media_library')->fetchColumn() === $beforeCount, 'Rejected payloads insert no DB rows');

    $travId = facebookPostStoreImageBytes($db, '../escape/post', $jpgBytes, $fbDir);
    fbWebpCheck($travId !== null, 'Post ID with path characters sanitized');
    $travRow = $db->query("SELECT file_path FROM media_library WHERE media_id = $travId")->fetchColumn();
    fbWebpCheck($travRow === '/uploads/facebook/fb____escape_post.webp' && is_file($fbDir . '/fb____escape_post.webp'), 'Sanitized post ID stays inside uploads/facebook');

    // 5. Existing cached JPEG conversion: preview, apply, idempotency, rollback
    $legacyName = 'fb_403969556396264_800001.jpg';
    $legacyFile = $fbDir . '/' . $legacyName;
    file_put_contents($legacyFile, $jpgBytes);
    $origHash = hash_file('sha256', $legacyFile);
    $db->prepare("INSERT INTO media_library (file_name, file_type, file_size, file_path) VALUES (?, 'jpg', ?, ?)")
        ->execute([$legacyName, strlen($jpgBytes), '/uploads/facebook/' . $legacyName]);
    $legacyId = (int)$db->lastInsertId();

    $preview = facebookPostConvertExistingImage($db, $legacyId, '/uploads/facebook/' . $legacyName, $fbDir, $backupDir, 80, false);
    fbWebpCheck($preview['status'] === 'candidate' && is_file($legacyFile) && !is_file($fbDir . '/fb_403969556396264_800001.webp'), 'Preview makes no file changes');

    $applied = facebookPostConvertExistingImage($db, $legacyId, '/uploads/facebook/' . $legacyName, $fbDir, $backupDir, 80, true);
    fbWebpCheck($applied['status'] === 'converted', 'Existing JPEG converted to WebP');
    fbWebpCheck(!is_file($legacyFile), 'Superseded JPEG removed after DB commit');
    $newWebpFile = $fbDir . '/fb_403969556396264_800001.webp';
    fbWebpCheck(is_file($newWebpFile) && (@getimagesize($newWebpFile)[2] ?? 0) === IMAGETYPE_WEBP, 'Converted WebP file is valid');
    $updatedRow = $db->query("SELECT * FROM media_library WHERE media_id = $legacyId")->fetch(PDO::FETCH_ASSOC);
    fbWebpCheck($updatedRow['file_type'] === 'webp' && $updatedRow['file_name'] === 'fb_403969556396264_800001.webp' && $updatedRow['file_path'] === '/uploads/facebook/fb_403969556396264_800001.webp', 'media_library row updated in place');
    fbWebpCheck(is_file($backupDir . '/' . $origHash . '.jpg') && is_file($backupDir . '/manifest.jsonl'), 'Original backup and manifest created');

    // Idempotency
    $again = facebookPostConvertExistingImage($db, $legacyId, $updatedRow['file_path'], $fbDir, $backupDir, 80, true);
    fbWebpCheck($again['status'] === 'already_webp', 'Re-running on already-WebP row is idempotent');

    // Unsafe path rejection
    $refused = false;
    try {
        facebookPostConvertExistingImage($db, $legacyId, '/uploads/news/other.jpg', $fbDir, $backupDir, 80, true);
    } catch (InvalidArgumentException $e) {
        $refused = true;
    }
    fbWebpCheck($refused, 'Non-facebook path refused');

    $refusedTrav = false;
    try {
        facebookPostConvertExistingImage($db, $legacyId, '/uploads/facebook/../secrets.php', $fbDir, $backupDir, 80, true);
    } catch (InvalidArgumentException $e) {
        $refusedTrav = true;
    }
    fbWebpCheck($refusedTrav, 'Traversal path refused');

    // Shared reference protection: two rows pointing to same legacy file
    $sharedName = 'fb_shared_01.jpg';
    $sharedFile = $fbDir . '/' . $sharedName;
    file_put_contents($sharedFile, $jpgBytes);
    $db->prepare("INSERT INTO media_library (file_name, file_type, file_size, file_path) VALUES (?, 'jpg', ?, ?)")
        ->execute([$sharedName, strlen($jpgBytes), '/uploads/facebook/' . $sharedName]);
    $sharedId1 = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO media_library (file_name, file_type, file_size, file_path) VALUES (?, 'jpg', ?, ?)")
        ->execute([$sharedName, strlen($jpgBytes), '/uploads/facebook/' . $sharedName]);
    $sharedId2 = (int)$db->lastInsertId();
    facebookPostConvertExistingImage($db, $sharedId1, '/uploads/facebook/' . $sharedName, $fbDir, $backupDir, 80, true);
    fbWebpCheck(is_file($sharedFile), 'Shared source kept while another media_library row references it');
    facebookPostConvertExistingImage($db, $sharedId2, '/uploads/facebook/' . $sharedName, $fbDir, $backupDir, 80, true);
    fbWebpCheck(!is_file($sharedFile), 'Shared source removed once all referencing rows are converted');

    // Rollback restores original JPEG and DB row
    $rb = facebookPostRollbackManifest($db, $fbDir, $backupDir);
    fbWebpCheck($rb['failed'] === 0 && $rb['restored'] === 3, 'Rollback restored all 3 converted rows');
    fbWebpCheck(is_file($legacyFile) && hash_equals($origHash, (string)hash_file('sha256', $legacyFile)), 'Rolled-back JPEG matches original SHA-256');
    fbWebpCheck(!is_file($newWebpFile), 'Generated WebP removed on rollback');
    $restoredRow = $db->query("SELECT * FROM media_library WHERE media_id = $legacyId")->fetch(PDO::FETCH_ASSOC);
    fbWebpCheck($restoredRow['file_type'] === 'jpg' && $restoredRow['file_path'] === '/uploads/facebook/' . $legacyName, 'DB row restored on rollback');

    echo "$checks Facebook post WebP checks passed. No persistent data changed.\n";
} finally {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($workDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($workDir);
}
