<?php
/**
 * File-based FAQ response cache for Cian Chatbot (no DB table required).
 *
 * - Caches ONLY standalone (first-turn, no conversation history) responses so
 *   concurrent visitors never share private conversation histories.
 * - The cache key hashes the normalized question, page scope, Groq model,
 *   system prompt, and the retrieved GNCI knowledge-base context (normalized
 *   to the current date). Whenever any GNCI database record or published PDF
 *   changes, the retrieved context changes and the cache automatically misses.
 */
declare(strict_types=1);

function gncbot_cache_dir(): string
{
    return rtrim(sys_get_temp_dir(), '/\\') . '/gncbot_cache_' . substr(hash('sha256', __DIR__), 0, 12);
}

/**
 * Build a deterministic cache key incorporating the live retrieved GNCI content.
 */
function gncbot_cache_key(
    string $message,
    array $pageCtx,
    string $context,
    string $model,
    string $systemInstruction,
    string $extraFingerprint = ''
): string {
    $collapsed = trim(preg_replace('/\s+/u', ' ', $message) ?? $message);
    $collapsed = trim(preg_replace('/[?!.,]+(?=\s|$)/u', '', $collapsed) ?? $collapsed);
    $normMsg = function_exists('mb_strtolower') ? mb_strtolower($collapsed, 'UTF-8') : strtolower($collapsed);
    // Replace the per-minute timestamp line with a daily date marker and ignore the
    // visitor's current page URL/title line (program/dept scope is hashed separately below),
    // so identical FAQs asked from different pages hit the same cache entry.
    $stableCtx = preg_replace('/^TODAY:.*$/m', 'TODAY_DATE: ' . date('Y-m-d'), $context, 1) ?? $context;
    $stableCtx = preg_replace('/^VISITOR IS CURRENTLY VIEWING:.*\R?/m', '', $stableCtx, 1) ?? $stableCtx;
    $scope = [
        'program' => (string)($pageCtx['program'] ?? ''),
        'dept'    => (string)($pageCtx['dept'] ?? ''),
    ];
    return hash('sha256', json_encode([
        'v'      => 2,
        'q'      => $normMsg,
        'scope'  => $scope,
        'model'  => $model,
        'sys'    => hash('sha256', $systemInstruction),
        'ctx'    => hash('sha256', $stableCtx),
        'extra'  => $extraFingerprint,
    ], JSON_UNESCAPED_UNICODE));
}

/**
 * Determine whether a question is self-contained enough to safely use the shared FAQ cache,
 * even if the visitor has earlier turns in the same chat tab.
 */
function gncbot_cache_is_standalone(string $message, array $history, string $context): bool
{
    if (!$history) {
        return true;
    }
    if (str_contains($context, 'inferred from earlier in this conversation')) {
        return false;
    }
    $norm = trim(preg_replace('/\s+/u', ' ', $message) ?? $message);
    $low = function_exists('mb_strtolower') ? mb_strtolower($norm, 'UTF-8') : strtolower($norm);
    // Short replies or messages with follow-up pronouns depend on earlier turns.
    if (str_word_count($low) < 4) {
        return false;
    }
    if (preg_match('/\b(it|its|that|this|those|them|there|more|also|again|same|what about|how about|and the|ito|nito|niyan|iyon|iyan|above|previous|earlier)\b/u', $low)) {
        return false;
    }
    return true;
}

/**
 * @return array{reply:string,links:array}|null
 */
function gncbot_cache_get(string $key, ?string $dir = null): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $key)) {
        return null;
    }
    $path = ($dir ?? gncbot_cache_dir()) . '/' . $key . '.json';
    if (!is_file($path)) {
        return null;
    }
    $fh = @fopen($path, 'r');
    if (!$fh) {
        return null;
    }
    if (!flock($fh, LOCK_SH | LOCK_NB)) {
        fclose($fh);
        return null;
    }
    $raw = stream_get_contents($fh, 65536);
    flock($fh, LOCK_UN);
    fclose($fh);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['expires'], $data['reply']) || !is_string($data['reply'])) {
        return null;
    }
    if ((int)$data['expires'] <= time()) {
        @unlink($path);
        return null;
    }
    return [
        'reply' => $data['reply'],
        'links' => is_array($data['links'] ?? null) ? $data['links'] : [],
    ];
}

function gncbot_cache_set(string $key, string $reply, array $links, ?int $ttl = null, ?string $dir = null): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/', $key) || trim($reply) === '') {
        return false;
    }
    $ttl = $ttl ?? (int)(function_exists('env') ? env('GNCBOT_CACHE_TTL', defined('GNCBOT_CACHE_TTL') ? GNCBOT_CACHE_TTL : 21600) : 21600);
    if ($ttl <= 0) {
        return false;
    }
    $baseDir = $dir ?? gncbot_cache_dir();
    if (!is_dir($baseDir) && !@mkdir($baseDir, 0700, true) && !is_dir($baseDir)) {
        return false;
    }

    // Occasional lightweight pruning so cache files stay bounded on shared hosting.
    if (mt_rand(1, 40) === 1) {
        gncbot_cache_prune($baseDir, 400);
    }

    $payload = json_encode([
        'expires' => time() + $ttl,
        'reply'   => $reply,
        'links'   => array_values($links),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return false;
    }

    $path = $baseDir . '/' . $key . '.json';
    $fh   = @fopen($path, 'c+');
    if (!$fh) {
        return false;
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return false;
    }
    $ok = ftruncate($fh, 0) && rewind($fh) && fwrite($fh, $payload) === strlen($payload) && fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $ok;
}

function gncbot_cache_prune(string $dir, int $maxFiles = 400): void
{
    $files = glob($dir . '/*.json');
    if (!$files) {
        return;
    }
    $now = time();
    $kept = [];
    foreach ($files as $file) {
        $mtime = @filemtime($file);
        if ($mtime !== false && $mtime < $now - 86400) {
            @unlink($file);
            continue;
        }
        $kept[$file] = $mtime ?: 0;
    }
    if (count($kept) > $maxFiles) {
        asort($kept);
        foreach (array_slice(array_keys($kept), 0, count($kept) - $maxFiles) as $oldest) {
            @unlink($oldest);
        }
    }
}
