<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/facebook-feed-guard.php';

$dir = sys_get_temp_dir() . '/gnci-fb-guard-test-' . bin2hex(random_bytes(8));
$checks = 0;
function fbGuardCheck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks++;
}

try {
    // 1. Feature flag, TTL clamping, and skip rules
    fbGuardCheck(gncFbFeedEnabled([]) === true, 'enabled by default');
    fbGuardCheck(gncFbFeedEnabled(['FB_FEED_ENABLED' => 'false']) === false, 'false disables live fetch');
    fbGuardCheck(gncFbFeedEnabled(['FB_FEED_ENABLED' => '0']) === false, '0 disables live fetch');
    fbGuardCheck(gncFbFeedEnabled(['FB_FEED_ENABLED' => 'off']) === false, 'off disables live fetch');
    fbGuardCheck(gncFbFeedCacheTtl([]) === 1800, 'default TTL is 30 minutes');
    fbGuardCheck(gncFbFeedCacheTtl(['FB_FEED_CACHE_TTL' => '60']) === 300, 'short TTL clamped to 5 minutes');
    fbGuardCheck(gncFbFeedCacheTtl(['FB_FEED_CACHE_TTL' => '3600']) === 3600, 'valid TTL honored');
    fbGuardCheck(gncFbFeedCacheTtl(['FB_FEED_CACHE_TTL' => '999999']) === 86400, 'long TTL clamped to 24 hours');
    fbGuardCheck(gncFbFeedCacheTtl(['FB_FEED_CACHE_TTL' => 'bad']) === 1800, 'invalid TTL falls back to default');
    fbGuardCheck(gncFbFeedShouldSkipLiveRefresh(true, [], []) === true, 'preview skips live refresh');
    fbGuardCheck(gncFbFeedShouldSkipLiveRefresh(false, ['evt_month' => '12'], []) === true, 'calendar query skips live refresh');
    fbGuardCheck(gncFbFeedShouldSkipLiveRefresh(false, ['ajax' => '1'], []) === true, 'ajax query skips live refresh');
    fbGuardCheck(gncFbFeedShouldSkipLiveRefresh(false, [], ['FB_FEED_ENABLED' => 'false']) === true, 'disabled flag skips live refresh');
    fbGuardCheck(gncFbFeedShouldSkipLiveRefresh(false, [], []) === false, 'normal homepage visit allows refresh');

    // 2. Cache freshness (MySQL age_seconds)
    fbGuardCheck(!gncFbFeedCacheIsFresh(null, 1800), 'null age is stale');
    fbGuardCheck(!gncFbFeedCacheIsFresh(-10, 1800), 'negative age (clock rollback) is stale');
    fbGuardCheck(gncFbFeedCacheIsFresh(0, 1800), '0s age is fresh');
    fbGuardCheck(gncFbFeedCacheIsFresh(1799, 1800), 'age below TTL is fresh');
    fbGuardCheck(!gncFbFeedCacheIsFresh(1800, 1800), 'age equal to TTL is stale');
    fbGuardCheck(!gncFbFeedCacheIsFresh(2400, 1800), 'age above TTL is stale');

    // 3. Credential guard
    fbGuardCheck(gncFbFeedCredentials([]) === null, 'missing credentials rejected');
    fbGuardCheck(gncFbFeedCredentials(['FB_PAGE_ID' => '', 'FB_ACCESS_TOKEN' => 'tok']) === null, 'empty page ID rejected');
    fbGuardCheck(gncFbFeedCredentials(['FB_PAGE_ID' => '12345', 'FB_ACCESS_TOKEN' => '   ']) === null, 'blank token rejected');
    fbGuardCheck(gncFbFeedCredentials(['FB_PAGE_ID' => '123/me', 'FB_ACCESS_TOKEN' => 'tok']) === null, 'non-numeric page ID rejected');
    $creds = gncFbFeedCredentials(['FB_PAGE_ID' => ' 403969556396264 ', 'FB_ACCESS_TOKEN' => ' sample_token ']);
    fbGuardCheck($creds === ['page_id' => '403969556396264', 'access_token' => 'sample_token'], 'valid credentials trimmed and accepted');

    // 4. Error-aware backoff & Retry-After clamping
    fbGuardCheck(gncFbFeedBackoffSeconds(200, ['data' => []]) === 0, '200 OK has no backoff');
    fbGuardCheck(gncFbFeedBackoffSeconds(401, null) === 3600, 'HTTP 401 backs off 1 hour');
    fbGuardCheck(gncFbFeedBackoffSeconds(403, null) === 3600, 'HTTP 403 backs off 1 hour');
    foreach ([10, 190, 200] as $code) {
        fbGuardCheck(gncFbFeedBackoffSeconds(400, ['error' => ['code' => $code]]) === 3600, 'Meta auth/permission code ' . $code . ' backs off 1 hour');
    }
    fbGuardCheck(gncFbFeedBackoffSeconds(429, null) === 1800, 'HTTP 429 defaults to 1800s backoff');
    foreach ([4, 17, 32, 613] as $code) {
        fbGuardCheck(gncFbFeedBackoffSeconds(400, ['error' => ['code' => $code]]) === 1800, 'Meta rate-limit code ' . $code . ' backs off 30 minutes');
    }
    fbGuardCheck(gncFbFeedBackoffSeconds(429, null, '30') === 300, 'short Retry-After clamped to 300s');
    fbGuardCheck(gncFbFeedBackoffSeconds(429, null, '2400') === 2400, 'numeric Retry-After honored');
    fbGuardCheck(gncFbFeedBackoffSeconds(429, null, '99999') === 3600, 'large Retry-After clamped to 3600s');
    $baseNow = 1700000000;
    fbGuardCheck(gncFbFeedBackoffSeconds(429, null, gmdate('D, d M Y H:i:s', $baseNow + 1200) . ' GMT', $baseNow) === 1200, 'HTTP-date Retry-After honored');
    fbGuardCheck(gncFbFeedBackoffSeconds(429, null, 'not-a-date', $baseNow) === 1800, 'malformed Retry-After falls back to default');
    fbGuardCheck(gncFbFeedBackoffSeconds(503, null) === 900, 'HTTP 503 backs off 15 minutes');
    fbGuardCheck(gncFbFeedBackoffSeconds(0, null, null, $baseNow, true) === 900, 'transport failure backs off 15 minutes');
    fbGuardCheck(gncFbFeedBackoffSeconds(200, ['error' => ['code' => 100]]) === 900, 'generic provider error backs off 15 minutes');

    // 5. File-backed backoff state, expiry, and backward clock-jump recovery
    fbGuardCheck(!gncFbFeedBackoffActive($baseNow, $dir), 'no backoff initially');
    fbGuardCheck(gncFbFeedBackoffSet(1800, $baseNow, $dir), 'backoff stored');
    fbGuardCheck(gncFbFeedBackoffActive($baseNow + 1, $dir), 'backoff active inside window');
    fbGuardCheck(gncFbFeedBackoffActive($baseNow + 1799, $dir), 'backoff active before expiry');
    fbGuardCheck(!gncFbFeedBackoffActive($baseNow + 1800, $dir), 'backoff expires at boundary');
    fbGuardCheck(!gncFbFeedBackoffActive($baseNow - 5000, $dir), 'backward clock jump ignores future backoff');

    echo "PASS: $checks Facebook feed guard checks.\n";
} finally {
    $file = gncFbFeedBackoffFile($dir);
    if (is_file($file)) {
        unlink($file);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}
