<?php
/**
 * CLI maintenance only: convert existing fetched Facebook post images under
 * uploads/facebook/ to WebP and update media_library atomically.
 *
 * Usage:
 *   php scripts/convert-facebook-posts-webp.php            # preview (dry-run)
 *   php scripts/convert-facebook-posts-webp.php --apply    # back up originals & convert
 *   php scripts/convert-facebook-posts-webp.php --rollback # restore from manifest.jsonl
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/facebook-post-image.php';

$apply = in_array('--apply', $argv, true);
$rollback = in_array('--rollback', $argv, true);

if ($apply && $rollback) {
    fwrite(STDERR, "Pass either --apply or --rollback, not both.\n");
    exit(1);
}

$db = getDB();

if ($rollback) {
    try {
        $result = facebookPostRollbackManifest($db);
        echo json_encode(['mode' => 'rollback'] + $result, JSON_UNESCAPED_SLASHES) . "\n";
        exit($result['failed'] > 0 ? 1 : 0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Rollback failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

$caps = mediaUploadCapabilities();
if ($apply && !$caps['gd_webp'] && !$caps['imagick_webp']) {
    fwrite(STDERR, "Enable PHP GD (with WebP support) or Imagick (with WEBP) before running --apply.\n");
    exit(1);
}
if (!$caps['gd'] && !$caps['imagick']) {
    fwrite(STDERR, "Enable PHP GD or Imagick to validate images.\n");
    exit(1);
}

$rows = $db->query("
    SELECT DISTINCT m.media_id, m.file_name, m.file_type, m.file_size, m.file_path
    FROM media_library m
    WHERE m.file_path LIKE '/uploads/facebook/%'
       OR m.file_path LIKE 'uploads/facebook/%'
    ORDER BY m.media_id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$summary = [
    'mode' => $apply ? 'apply' : 'preview',
    'total_rows' => count($rows),
    'candidates' => 0,
    'converted' => 0,
    'already_webp' => 0,
    'missing' => 0,
    'skipped' => 0,
    'failed' => 0,
    'before_bytes' => 0,
    'after_bytes' => 0,
];

foreach ($rows as $row) {
    $mediaId = (int)$row['media_id'];
    $path = (string)$row['file_path'];
    try {
        $res = facebookPostConvertExistingImage(
            $db,
            $mediaId,
            $path,
            null,
            null,
            FACEBOOK_POST_WEBP_QUALITY,
            $apply
        );
        switch ($res['status']) {
            case 'candidate':
                $summary['candidates']++;
                $summary['before_bytes'] += (int)$res['before_bytes'];
                echo sprintf(
                    "[preview] media_id=%d %s -> %s (%d KB)\n",
                    $mediaId,
                    $res['old_path'],
                    $res['new_path'],
                    (int)round($res['before_bytes'] / 1024)
                );
                break;
            case 'converted':
                $summary['candidates']++;
                $summary['converted']++;
                $summary['before_bytes'] += (int)$res['before_bytes'];
                $summary['after_bytes'] += (int)$res['after_bytes'];
                echo sprintf(
                    "[converted] media_id=%d %s -> %s (%d KB -> %d KB)\n",
                    $mediaId,
                    $res['old_path'],
                    $res['new_path'],
                    (int)round($res['before_bytes'] / 1024),
                    (int)round($res['after_bytes'] / 1024)
                );
                break;
            case 'already_webp':
                $summary['already_webp']++;
                break;
            case 'missing':
                $summary['missing']++;
                fwrite(STDERR, "[missing] media_id=$mediaId $path\n");
                break;
            default:
                $summary['skipped']++;
                echo "[skipped] media_id=$mediaId $path (" . ($res['reason'] ?? 'unknown') . ")\n";
                break;
        }
    } catch (Throwable $e) {
        $summary['failed']++;
        fwrite(STDERR, "[failed] media_id=$mediaId $path: " . $e->getMessage() . "\n");
    }
}

if ($apply && $summary['before_bytes'] > 0) {
    $summary['saved_bytes'] = $summary['before_bytes'] - $summary['after_bytes'];
    $summary['saved_percent'] = round(($summary['saved_bytes'] / $summary['before_bytes']) * 100, 1);
}

echo json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";
exit($summary['failed'] > 0 ? 1 : 0);
