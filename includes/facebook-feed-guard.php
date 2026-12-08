<?php
/**
 * Freshness, credential, feature-flag, and error/rate-limit backoff guards
 * for the homepage Facebook Page feed fetch (index.php). No secrets logged.
 */

function gncFbFeedEnv(string $key, string $default = '', ?array $env = null): string {
    if ($env !== null) {
        return trim((string)($env[$key] ?? $default));
    }
    if (function_exists('env')) {
        return trim((string)env($key, $default));
    }
    $val = $_ENV[$key] ?? getenv($key);
    return trim((string)(($val === false || $val === null || $val === '') ? $default : $val));
}

/**
 * Set FB_FEED_ENABLED=false in .env (e.g. on localhost) to serve cached
 * database posts only without calling Graph API.
 */
function gncFbFeedEnabled(?array $env = null): bool {
    $raw = strtolower(gncFbFeedEnv('FB_FEED_ENABLED', 'true', $env));
    return !in_array($raw, ['0', 'false', 'off', 'no'], true);
}

/**
 * Cache TTL in seconds (default 1800 = 30 minutes), clamped to [300, 86400].
 */
function gncFbFeedCacheTtl(?array $env = null): int {
    $raw = gncFbFeedEnv('FB_FEED_CACHE_TTL', '1800', $env);
    $seconds = preg_match('/^\d+$/D', $raw) ? (int)$raw : 1800;
    return max(300, min(86400, $seconds));
}

/**
 * Skip live Graph API calls during Content Editor previews, homepage calendar
 * AJAX requests, or when FB_FEED_ENABLED=false.
 */
function gncFbFeedShouldSkipLiveRefresh(bool $isPreview, array $query, ?array $env = null): bool {
    if (!gncFbFeedEnabled($env) || $isPreview) {
        return true;
    }
    foreach (['evt_month', 'evt_year', 'ajax', 'partial'] as $key) {
        if (isset($query[$key])) {
            return true;
        }
    }
    return false;
}

function gncFbFeedCacheIsFresh(?int $ageSeconds, int $ttl): bool {
    return $ageSeconds !== null && $ageSeconds >= 0 && $ageSeconds < $ttl;
}

/**
 * Validate FB_PAGE_ID and FB_ACCESS_TOKEN before spending rate-limit quota
 * or calling Graph API. Returns null when missing or malformed.
 *
 * @return array{page_id:string,access_token:string}|null
 */
function gncFbFeedCredentials(?array $env = null): ?array {
    $pageId = gncFbFeedEnv('FB_PAGE_ID', '', $env);
    $accessToken = gncFbFeedEnv('FB_ACCESS_TOKEN', '', $env);

    if (!preg_match('/^\d+$/D', $pageId) || $accessToken === '') {
        return null;
    }

    return ['page_id' => $pageId, 'access_token' => $accessToken];
}

function gncFbFeedIsRateLimited(int $httpCode, ?array $response): bool {
    if ($httpCode === 429) {
        return true;
    }
    $code = isset($response['error']['code']) ? (int)$response['error']['code'] : 0;
    return in_array($code, [4, 17, 32, 613], true);
}

function gncFbFeedIsAuthError(int $httpCode, ?array $response): bool {
    if ($httpCode === 401 || $httpCode === 403) {
        return true;
    }
    $code = isset($response['error']['code']) ? (int)$response['error']['code'] : 0;
    return in_array($code, [10, 190, 200], true);
}

/**
 * Return backoff duration in seconds when Graph API returns an error or fails:
 *   - Auth/permission errors (401/403 or Meta 10/190/200): 3600s (1 hour)
 *   - Rate-limit errors (429 or Meta 4/17/32/613): Retry-After clamped to [300, 3600], default 1800s (30 min)
 *   - Other provider/HTTP/network errors: 900s (15 minutes)
 *   - Valid 2xx response without error: 0
 */
function gncFbFeedBackoffSeconds(
    int $httpCode,
    ?array $response,
    ?string $retryAfterHeader = null,
    ?int $now = null,
    bool $transportFailed = false
): int {
    if (gncFbFeedIsAuthError($httpCode, $response)) {
        return 3600;
    }
    if (gncFbFeedIsRateLimited($httpCode, $response)) {
        $now = $now ?? time();
        $default = 1800; // 30 minutes
        $raw = trim((string)($retryAfterHeader ?? ''));
        if ($raw !== '') {
            if (preg_match('/^\d+$/D', $raw)) {
                $parsed = (int)$raw;
                if ($parsed > 0) {
                    return max(300, min(3600, $parsed));
                }
            } else {
                $ts = strtotime($raw);
                if ($ts !== false) {
                    $delta = $ts - $now;
                    if ($delta > 0) {
                        return max(300, min(3600, $delta));
                    }
                }
            }
        }
        return $default;
    }
    if ($transportFailed || $httpCode < 200 || $httpCode >= 300 || !is_array($response) || isset($response['error'])) {
        return 900; // 15 minutes
    }
    return 0;
}

function gncFbFeedBackoffFile(?string $directory = null): string {
    $dir = $directory ?? (getenv('REQUEST_LIMIT_DIR') ?: sys_get_temp_dir() . '/gnci-requests-' . substr(hash('sha256', __DIR__), 0, 16));
    return rtrim($dir, '/\\') . '/fb-feed-backoff.json';
}

function gncFbFeedBackoffActive(?int $now = null, ?string $directory = null): bool {
    $now = $now ?? time();
    $path = gncFbFeedBackoffFile($directory);
    if (!is_file($path)) {
        return false;
    }
    $fh = @fopen($path, 'r');
    if (!$fh) {
        return false;
    }
    $locked = false;
    try {
        $locked = flock($fh, LOCK_SH | LOCK_NB);
        if (!$locked) {
            return false;
        }
        $raw = stream_get_contents($fh, 1024);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return false;
        }
        $until = isset($data['until']) ? (int)$data['until'] : 0;
        $ttl = isset($data['ttl']) ? (int)$data['ttl'] : 0;
        if ($ttl < 1 || $ttl > 86400) {
            return false;
        }
        // Reject expired entries and future-skewed entries after a backward clock jump.
        return $until > $now && $until <= $now + $ttl;
    } finally {
        if ($locked) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }
}

function gncFbFeedBackoffSet(int $seconds, ?int $now = null, ?string $directory = null): bool {
    $now = $now ?? time();
    $ttl = max(300, min(86400, $seconds));
    $path = gncFbFeedBackoffFile($directory);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    $fh = @fopen($path, 'c+');
    if (!$fh) {
        return false;
    }
    $locked = false;
    try {
        $deadline = microtime(true) + 0.1;
        do {
            $locked = flock($fh, LOCK_EX | LOCK_NB);
            if ($locked) {
                break;
            }
            usleep(2000);
        } while (microtime(true) < $deadline);
        if (!$locked) {
            return false;
        }
        $json = json_encode(['until' => $now + $ttl, 'ttl' => $ttl], JSON_THROW_ON_ERROR);
        rewind($fh);
        return ftruncate($fh, 0) && fwrite($fh, $json) === strlen($json) && fflush($fh);
    } catch (Throwable $e) {
        return false;
    } finally {
        if ($locked) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }
}
