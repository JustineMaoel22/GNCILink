<?php
require_once __DIR__ . '/image-upload.php';

const FACEBOOK_POST_WEBP_QUALITY = 80;

function facebookPostSafeId(string $postId): string {
    return (string)preg_replace('/[^a-zA-Z0-9_\-]/', '_', $postId);
}

/**
 * Validate, optimize if needed, convert static JPG/PNG to WebP, save atomically
 * under uploads/facebook/, and insert a media_library row.
 * Returns the new media_id, or null on invalid image / storage error.
 */
function facebookPostStoreImageBytes(
    PDO $db,
    string $postId,
    string $imageData,
    ?string $destDir = null,
    int $quality = FACEBOOK_POST_WEBP_QUALITY
): ?int {
    if ($imageData === '' || strlen($imageData) > IMAGE_UPLOAD_MAX_BYTES) {
        error_log("FB image for post $postId is empty or exceeds the 5 MB limit");
        return null;
    }

    $destDir = $destDir !== null ? rtrim($destDir, '/\\') . '/' : (rtrim(UPLOAD_PATH, '/\\') . '/facebook/');
    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
        error_log("Failed to create FB upload directory for post $postId");
        return null;
    }

    $tmpSource = tempnam(sys_get_temp_dir(), 'gnci-fb-src-');
    if ($tmpSource === false) {
        error_log("Failed to create temporary file for FB post $postId");
        return null;
    }

    $tmpTarget = null;
    $finalPath = null;
    $existedBefore = false;

    try {
        if (file_put_contents($tmpSource, $imageData, LOCK_EX) !== strlen($imageData)) {
            error_log("Failed to buffer FB image for post $postId");
            return null;
        }

        try {
            $info = mediaImageValidate($tmpSource);
        } catch (Throwable $e) {
            error_log("FB image for post $postId failed validation: " . $e->getMessage());
            return null;
        }

        $typeToExt = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_GIF  => 'gif',
            IMAGETYPE_WEBP => 'webp',
        ];
        $ext = $typeToExt[$info[2]] ?? null;
        if ($ext === null) {
            error_log("FB image for post $postId has unsupported image type");
            return null;
        }

        // Fit oversized static images before encoding, matching shared upload limits.
        if (filesize($tmpSource) > IMAGE_UPLOAD_MAX_BYTES || ($info[0] * $info[1] > 8000000 && $info[2] !== IMAGETYPE_WEBP)) {
            try {
                imageUploadOptimizePath($tmpSource);
            } catch (Throwable $e) {
                error_log("FB image optimization skipped for post $postId: " . $e->getMessage());
            }
        }

        $tmpTarget = tempnam($destDir, 'fb-img-');
        if ($tmpTarget === false) {
            error_log("Failed to allocate target file for FB post $postId");
            return null;
        }

        $finalExt = $ext;
        if (in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && mediaImageWebp($tmpSource, $tmpTarget, $quality)) {
            $finalExt = 'webp';
        } elseif (!copy($tmpSource, $tmpTarget)) {
            error_log("Failed to copy validated FB image for post $postId");
            return null;
        }

        clearstatcache(true, $tmpTarget);
        $savedBytes = filesize($tmpTarget);
        if (!$savedBytes) {
            error_log("Saved FB image for post $postId is empty");
            return null;
        }

        @chmod($tmpTarget, 0644);
        $safeId = facebookPostSafeId($postId);
        $filename = 'fb_' . $safeId . '.' . $finalExt;
        $finalPath = $destDir . $filename;
        $existedBefore = is_file($finalPath);

        if (!@rename($tmpTarget, $finalPath)) {
            error_log("Failed to move FB image for post $postId into place");
            return null;
        }
        $tmpTarget = null;

        $publicPath = '/uploads/facebook/' . $filename;
        $stmt = $db->prepare("
            INSERT INTO media_library (file_name, file_type, file_size, file_path, created_by, created_at)
            VALUES (?, ?, ?, ?, NULL, NOW())
        ");
        $stmt->execute([$filename, $finalExt, (int)$savedBytes, $publicPath]);
        return (int)$db->lastInsertId();
    } catch (Throwable $e) {
        if ($finalPath !== null && !$existedBefore && is_file($finalPath)) {
            @unlink($finalPath);
        }
        error_log("Failed to store FB image for post $postId: " . $e->getMessage());
        return null;
    } finally {
        if (is_file($tmpSource)) @unlink($tmpSource);
        if (is_string($tmpTarget) && is_file($tmpTarget)) @unlink($tmpTarget);
    }
}

/**
 * Normalize a facebook upload public path to its safe basename inside uploads/facebook/.
 */
function facebookPostUploadBasename(string $publicPath): ?string {
    $trimmed = ltrim(str_replace('\\', '/', trim($publicPath)), '/');
    if (!preg_match('#^uploads/facebook/([^/]+)$#', $trimmed, $m)) {
        return null;
    }
    $base = $m[1];
    if ($base === '.' || $base === '..' || str_contains($base, '..')) {
        return null;
    }
    return $base;
}

/**
 * Convert an existing cached Facebook post image (media_library row + file under uploads/facebook/)
 * to WebP with SHA-256 original backup and transactional DB update.
 */
function facebookPostConvertExistingImage(
    PDO $db,
    int $mediaId,
    string $publicPath,
    ?string $fbDir = null,
    ?string $backupDir = null,
    int $quality = FACEBOOK_POST_WEBP_QUALITY,
    bool $apply = true
): array {
    $fbDir = $fbDir !== null ? rtrim($fbDir, '/\\') : (rtrim(UPLOAD_PATH, '/\\') . '/facebook');
    $backupDir = $backupDir !== null ? rtrim($backupDir, '/\\') : (dirname(__DIR__) . '/config/image-originals/facebook');

    $basename = facebookPostUploadBasename($publicPath);
    if ($basename === null) {
        throw new InvalidArgumentException("Refused non-facebook upload path: $publicPath");
    }

    $sourcePath = $fbDir . '/' . $basename;
    if (!is_file($sourcePath) || is_link($sourcePath)) {
        return ['status' => 'missing', 'media_id' => $mediaId, 'old_path' => $publicPath];
    }

    $info = mediaImageValidate($sourcePath);
    $oldSize = (int)filesize($sourcePath);
    $origExt = strtolower((string)pathinfo($basename, PATHINFO_EXTENSION));

    if ($info[2] === IMAGETYPE_WEBP && $origExt === 'webp') {
        return [
            'status' => 'already_webp',
            'media_id' => $mediaId,
            'old_path' => $publicPath,
            'new_path' => '/uploads/facebook/' . $basename,
            'before_bytes' => $oldSize,
            'after_bytes' => $oldSize,
        ];
    }

    if (!in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
        return [
            'status' => 'skipped',
            'reason' => 'unsupported_for_webp',
            'media_id' => $mediaId,
            'old_path' => $publicPath,
            'before_bytes' => $oldSize,
            'after_bytes' => $oldSize,
        ];
    }

    [, $animated] = imageUploadGdMetadata($sourcePath, $info[2]);
    if ($animated) {
        return [
            'status' => 'skipped',
            'reason' => 'animated',
            'media_id' => $mediaId,
            'old_path' => $publicPath,
            'before_bytes' => $oldSize,
            'after_bytes' => $oldSize,
        ];
    }

    $stem = (string)preg_replace('/\.[^.]+$/', '', $basename);
    $targetFilename = $stem . '.webp';
    $targetPath = $fbDir . '/' . $targetFilename;
    $targetPublicPath = '/uploads/facebook/' . $targetFilename;

    if (!$apply) {
        return [
            'status' => 'candidate',
            'media_id' => $mediaId,
            'old_path' => $publicPath,
            'new_path' => $targetPublicPath,
            'before_bytes' => $oldSize,
        ];
    }

    $caps = mediaUploadCapabilities();
    if (!$caps['gd_webp'] && !$caps['imagick_webp']) {
        throw new RuntimeException('WebP encoding requires PHP GD (with WebP support) or Imagick (with WEBP format).');
    }

    if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
        throw new RuntimeException("Cannot create backup directory: $backupDir");
    }

    $originalHash = hash_file('sha256', $sourcePath);
    $backupExt = in_array($origExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
        ? $origExt
        : ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
    $backupPath = $backupDir . '/' . $originalHash . '.' . $backupExt;

    if (!is_file($backupPath) && !copy($sourcePath, $backupPath)) {
        throw new RuntimeException("Cannot back up original image: $basename");
    }
    if (!hash_equals($originalHash, (string)hash_file('sha256', $backupPath))) {
        throw new RuntimeException("Backup hash verification failed for: $basename");
    }

    $tmpWebp = tempnam($fbDir, 'fbwebp-');
    if ($tmpWebp === false) {
        throw new RuntimeException("Cannot create temporary WebP file in $fbDir");
    }

    $targetExistedBefore = is_file($targetPath);
    $movedTarget = false;

    try {
        if (!mediaImageWebp($sourcePath, $tmpWebp, $quality)) {
            throw new RuntimeException("WebP conversion failed for: $basename");
        }
        clearstatcache(true, $tmpWebp);
        $newSize = (int)filesize($tmpWebp);
        $storedHash = (string)hash_file('sha256', $tmpWebp);
        @chmod($tmpWebp, 0644);

        $record = [
            'media_id' => $mediaId,
            'old_path' => $publicPath,
            'new_path' => $targetPublicPath,
            'old_file_name' => $basename,
            'new_file_name' => $targetFilename,
            'old_file_type' => $origExt ?: $backupExt,
            'backup' => basename($backupPath),
            'original_sha256' => $originalHash,
            'stored_sha256' => $storedHash,
            'original_bytes' => $oldSize,
            'stored_bytes' => $newSize,
            'converted_at' => date('c'),
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($backupDir . '/manifest.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException("Cannot write backup manifest for: $basename");
        }

        if (!rename($tmpWebp, $targetPath)) {
            throw new RuntimeException("Cannot place WebP file: $targetFilename");
        }
        $tmpWebp = null;
        $movedTarget = true;

        $startedTx = !$db->inTransaction();
        if ($startedTx) $db->beginTransaction();
        try {
            $stmt = $db->prepare("
                UPDATE media_library
                SET file_name = ?, file_type = 'webp', file_size = ?, file_path = ?
                WHERE media_id = ?
            ");
            $stmt->execute([$targetFilename, $newSize, $targetPublicPath, $mediaId]);
            if ($startedTx) $db->commit();
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }

        // Only remove the old non-WebP file if no media_library row still points at it.
        if ($targetPath !== $sourcePath && is_file($targetPath)) {
            $relOld = ltrim($publicPath, '/');
            $absOld = '/' . $relOld;
            $check = $db->prepare('SELECT COUNT(*) FROM media_library WHERE file_path IN (?, ?)');
            $check->execute([$absOld, $relOld]);
            if ((int)$check->fetchColumn() === 0 && is_file($sourcePath)) {
                @unlink($sourcePath);
            }
        }

        return [
            'status' => 'converted',
            'media_id' => $mediaId,
            'old_path' => $publicPath,
            'new_path' => $targetPublicPath,
            'before_bytes' => $oldSize,
            'after_bytes' => $newSize,
        ];
    } catch (Throwable $e) {
        if ($movedTarget && !$targetExistedBefore && is_file($targetPath)) {
            @unlink($targetPath);
        }
        throw $e;
    } finally {
        if (is_string($tmpWebp) && is_file($tmpWebp)) {
            @unlink($tmpWebp);
        }
    }
}

/**
 * Roll back previously converted Facebook images recorded in manifest.jsonl.
 */
function facebookPostRollbackManifest(
    PDO $db,
    ?string $fbDir = null,
    ?string $backupDir = null
): array {
    $fbDir = $fbDir !== null ? rtrim($fbDir, '/\\') : (rtrim(UPLOAD_PATH, '/\\') . '/facebook');
    $backupDir = $backupDir !== null ? rtrim($backupDir, '/\\') : (dirname(__DIR__) . '/config/image-originals/facebook');
    $manifestPath = $backupDir . '/manifest.jsonl';
    if (!is_file($manifestPath)) {
        throw new RuntimeException("Manifest file not found: $manifestPath");
    }

    $lines = file($manifestPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException("Could not read manifest: $manifestPath");
    }

    $restored = 0;
    $skipped = 0;
    $failed = 0;
    $seen = [];

    // Apply in reverse order so the most recent conversion record for each media_id wins.
    foreach (array_reverse($lines) as $line) {
        $entry = json_decode($line, true);
        if (!is_array($entry) || empty($entry['media_id']) || empty($entry['old_path']) || empty($entry['backup'])) {
            $skipped++;
            continue;
        }
        $mediaId = (int)$entry['media_id'];
        if (isset($seen[$mediaId])) continue;
        $seen[$mediaId] = true;

        try {
            $oldBase = facebookPostUploadBasename((string)$entry['old_path']);
            $newBase = isset($entry['new_path']) ? facebookPostUploadBasename((string)$entry['new_path']) : null;
            $backupName = basename((string)$entry['backup']);
            if ($oldBase === null || $backupName !== (string)$entry['backup']) {
                throw new InvalidArgumentException('Invalid manifest path entry.');
            }
            $backupPath = $backupDir . '/' . $backupName;
            if (!is_file($backupPath)) {
                throw new RuntimeException("Missing backup file: $backupName");
            }
            if (!empty($entry['original_sha256']) && !hash_equals((string)$entry['original_sha256'], (string)hash_file('sha256', $backupPath))) {
                throw new RuntimeException("Backup checksum mismatch for media_id $mediaId");
            }

            $oldTarget = $fbDir . '/' . $oldBase;
            $tmpRestore = tempnam($fbDir, 'fbrestore-');
            if ($tmpRestore === false || !copy($backupPath, $tmpRestore)) {
                if (is_string($tmpRestore) && is_file($tmpRestore)) @unlink($tmpRestore);
                throw new RuntimeException("Cannot restore backup for media_id $mediaId");
            }
            @chmod($tmpRestore, 0644);
            if (!rename($tmpRestore, $oldTarget)) {
                @unlink($tmpRestore);
                throw new RuntimeException("Cannot move restored image into place for media_id $mediaId");
            }

            $oldSize = (int)filesize($oldTarget);
            $oldType = (string)($entry['old_file_type'] ?? pathinfo($oldBase, PATHINFO_EXTENSION));
            $oldName = (string)($entry['old_file_name'] ?? $oldBase);
            $oldPublic = (string)$entry['old_path'];

            $startedTx = !$db->inTransaction();
            if ($startedTx) $db->beginTransaction();
            try {
                $stmt = $db->prepare("
                    UPDATE media_library
                    SET file_name = ?, file_type = ?, file_size = ?, file_path = ?
                    WHERE media_id = ?
                ");
                $stmt->execute([$oldName, $oldType, $oldSize, $oldPublic, $mediaId]);
                if ($startedTx) $db->commit();
            } catch (Throwable $e) {
                if ($startedTx && $db->inTransaction()) $db->rollBack();
                throw $e;
            }

            if ($newBase !== null && $newBase !== $oldBase) {
                $newFile = $fbDir . '/' . $newBase;
                $relNew = 'uploads/facebook/' . $newBase;
                $check = $db->prepare('SELECT COUNT(*) FROM media_library WHERE file_path IN (?, ?)');
                $check->execute(['/' . $relNew, $relNew]);
                if ((int)$check->fetchColumn() === 0 && is_file($newFile)) {
                    @unlink($newFile);
                }
            }

            $restored++;
        } catch (Throwable $e) {
            $failed++;
            error_log('Facebook image rollback error: ' . $e->getMessage());
        }
    }

    return ['restored' => $restored, 'skipped' => $skipped, 'failed' => $failed];
}
