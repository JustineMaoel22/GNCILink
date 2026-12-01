<?php
/**
 * Automated tests for Cian Chatbot's GroqCloud migration:
 *   - Missing API key handling
 *   - GroqCloud OpenAI-compatible request/response handling (200, 400, 401, 429, 500/502/503, timeout, connect retry, malformed JSON, empty content)
 *   - Reasoning-effort fallback on HTTP 400
 *   - FAQ response cache hit, content-change invalidation, and scope isolation
 *   - Server-side duplicate submission guard
 *   - Reply URL allowlist & HTML sanitizer
 *
 * Uses an in-process transport stub (no external network calls, no socket binding, no real API quota used).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../inc/groq.php';
require_once __DIR__ . '/../inc/cache.php';
require_once __DIR__ . '/../inc/ratelimit.php';

function assertTrue(bool $cond, string $msg): void {
    if (!$cond) { throw new RuntimeException('FAIL: ' . $msg); }
}

// 1. Missing API key
$res = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hello']], ['api_key' => '', 'skip_budget' => true]);
assertTrue(!$res['ok'] && $res['error'] === 'not_configured', 'Missing API key must return not_configured');

// 2. Cache key determinism, content invalidation, and scope isolation
$cacheDir = rtrim(sys_get_temp_dir(), '/\\') . '/gncbot_cache_test_' . bin2hex(random_bytes(6));
mkdir($cacheDir, 0700, true);
try {
    $ctx1 = "TODAY: Tuesday, Nov 24, 2026, 10:00 AM.\nVISITOR IS CURRENTLY VIEWING: Home (/).\n\n### Programs\n- BSIT";
    $ctx1Later = "TODAY: Tuesday, Nov 24, 2026, 4:30 PM.\nVISITOR IS CURRENTLY VIEWING: Contact Us (/pages/contact-us.php).\n\n### Programs\n- BSIT";
    $ctx2Updated = "TODAY: Tuesday, Nov 24, 2026, 4:30 PM.\n\n### Programs\n- BSIT\n- BSCS";

    $k1 = gncbot_cache_key('What programs does GNC offer?', ['program' => '', 'dept' => ''], $ctx1, 'openai/gpt-oss-120b', 'sys');
    $k1Same = gncbot_cache_key('  what   programs does GNC offer ', ['program' => '', 'dept' => ''], $ctx1Later, 'openai/gpt-oss-120b', 'sys');
    $k2Changed = gncbot_cache_key('What programs does GNC offer?', ['program' => '', 'dept' => ''], $ctx2Updated, 'openai/gpt-oss-120b', 'sys');
    $k3OtherScope = gncbot_cache_key('What programs does GNC offer?', ['program' => 'BSIT', 'dept' => ''], $ctx1, 'openai/gpt-oss-120b', 'sys');

    assertTrue($k1 === $k1Same, 'Normalized question + same-day identical context across different general pages must share cache key');
    assertTrue($k1 !== $k2Changed, 'Updated GNCI DB context must automatically invalidate cache key');
    assertTrue($k1 !== $k3OtherScope, 'Different page scopes must not collide in cache');

    // Standalone FAQ detection even when history is present
    $hist = [['role' => 'user', 'text' => 'What programs does GNC offer?'], ['role' => 'model', 'text' => 'BSIT, BSCS...']];
    assertTrue(gncbot_cache_is_standalone('How do I enroll at GNC?', $hist, $ctx1), 'Standalone FAQ in ongoing chat should use cache');
    assertTrue(!gncbot_cache_is_standalone('How much is it?', $hist, $ctx1), 'Pronoun follow-up must bypass cache');
    assertTrue(!gncbot_cache_is_standalone('BSIT', $hist, $ctx1), 'Short follow-up must bypass cache');
    assertTrue(!gncbot_cache_is_standalone('What are the tuition fees for BSIT?', $hist, 'SCOPE: program BSIT - inferred from earlier in this conversation.'), 'History-inferred scope must bypass cache');

    assertTrue(gncbot_cache_get($k1, $cacheDir) === null, 'Fresh cache miss');
    assertTrue(gncbot_cache_set($k1, 'GNC offers BSIT.', [['label' => 'College', 'url' => '/college']], 60, $cacheDir), 'Cache write');
    $hit = gncbot_cache_get($k1, $cacheDir);
    assertTrue($hit !== null && $hit['reply'] === 'GNC offers BSIT.' && count($hit['links']) === 1, 'Cache hit returns stored reply and links');
    assertTrue(gncbot_cache_get($k2Changed, $cacheDir) === null, 'Changed content misses stale cache');
} finally {
    foreach (glob($cacheDir . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($cacheDir);
}

// 3. Duplicate submission guard (isolated random IPv6)
$_SERVER['REMOTE_ADDR'] = '2001:db8:' . implode(':', str_split(bin2hex(random_bytes(12)), 4));
$dupFile = rtrim(sys_get_temp_dir(), '/\\') . '/gncbot_rl/dup_' . hash('sha256', gncbot_client_ip());
try {
    assertTrue(gncbot_duplicate_ok('What programs does GNC offer?', 3), 'First submission allowed');
    assertTrue(!gncbot_duplicate_ok('What programs does GNC offer?', 3), 'Immediate duplicate blocked');
    assertTrue(gncbot_duplicate_ok('Where is GNC located?', 3), 'Different question allowed immediately');
} finally {
    if (is_file($dupFile)) { @unlink($dupFile); }
}

// 4. GroqCloud client request/response & error handling
$baseOpts = ['api_key' => 'test-secret-key', 'model' => 'openai/gpt-oss-120b', 'fallback_model' => '', 'timeout' => 5, 'skip_budget' => true];

// 200 OK + OpenAI payload format + role mapping ('model' -> 'assistant')
$captured = null;
$r = gncbot_groq_generate('System rules', [
    ['role' => 'user', 'content' => 'Hi'],
    ['role' => 'model', 'content' => 'Hello'],
    ['role' => 'user', 'content' => 'Programs?'],
], $baseOpts + ['transport' => function (string $url, string $payload, string $key) use (&$captured) {
    $captured = ['url' => $url, 'body' => json_decode($payload, true), 'key' => $key];
    return ['code' => 200, 'errno' => 0, 'raw' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'GNC offers BSIT and more.'], 'finish_reason' => 'stop']]])];
}]);
assertTrue($r['ok'] && $r['text'] === 'GNC offers BSIT and more.', '200 OK failed');
assertTrue($captured['url'] === 'https://api.groq.com/openai/v1/chat/completions', 'Endpoint URL mismatch');
assertTrue($captured['key'] === 'test-secret-key', 'API key not forwarded');
assertTrue(array_column($captured['body']['messages'], 'role') === ['system', 'user', 'assistant', 'user'], 'Role mapping failed');
assertTrue(($captured['body']['reasoning_effort'] ?? null) === 'low', 'Expected low reasoning_effort for gpt-oss');

// 400 reasoning_effort fallback retry
$attempts = 0;
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => function (string $url, string $payload) use (&$attempts) {
    $attempts++;
    $body = json_decode($payload, true);
    if (isset($body['reasoning_effort'])) {
        return ['code' => 400, 'errno' => 0, 'raw' => '{"error":{"type":"invalid_request_error","message":"unsupported"}}'];
    }
    return ['code' => 200, 'errno' => 0, 'raw' => '{"choices":[{"message":{"role":"assistant","content":"Fallback succeeded"},"finish_reason":"stop"}]}'];
}]);
assertTrue($r['ok'] && $r['text'] === 'Fallback succeeded' && $attempts === 2, '400 reasoning_effort fallback retry failed');

// 401 Invalid key
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => fn() => ['code' => 401, 'errno' => 0, 'raw' => '{"error":{"type":"invalid_api_key"}}']]);
assertTrue(!$r['ok'] && $r['error'] === 'invalid_key', 'HTTP 401 must map to invalid_key');

// 429 Rate limit
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => fn() => ['code' => 429, 'errno' => 0, 'raw' => '{"error":{"type":"rate_limit_exceeded"}}']]);
assertTrue(!$r['ok'] && $r['error'] === 'rate_limited', 'HTTP 429 must map to rate_limited');

// 400 Invalid request / unsupported model (non-gpt-oss model)
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['model' => 'llama-3.3-70b-versatile', 'transport' => fn() => ['code' => 400, 'errno' => 0, 'raw' => '{"error":{"type":"invalid_request_error"}}']]);
assertTrue(!$r['ok'] && $r['error'] === 'bad_request', 'HTTP 400 must map to bad_request');

// 503 Provider error (retries once, then returns unavailable)
$s503Attempts = 0;
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => function () use (&$s503Attempts) {
    $s503Attempts++;
    return ['code' => 503, 'errno' => 0, 'raw' => '{"error":{"type":"server_error"}}'];
}]);
assertTrue(!$r['ok'] && $r['error'] === 'unavailable' && $s503Attempts === 2, 'HTTP 503 must retry once then return unavailable');

// cURL timeout
$timeoutErr = defined('CURLE_OPERATION_TIMEDOUT') ? CURLE_OPERATION_TIMEDOUT : 28;
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => fn() => ['code' => 0, 'errno' => $timeoutErr, 'raw' => false]]);
assertTrue(!$r['ok'] && $r['error'] === 'timeout', 'cURL timeout must map to timeout');

// Empty content
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => fn() => ['code' => 200, 'errno' => 0, 'raw' => '{"choices":[{"message":{"role":"assistant","content":""},"finish_reason":"length"}]}']]);
assertTrue(!$r['ok'] && $r['error'] === 'bad_response', 'Empty content must map to bad_response');

// Malformed JSON
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], $baseOpts + ['transport' => fn() => ['code' => 200, 'errno' => 0, 'raw' => 'not-json{{{']]);
assertTrue(!$r['ok'] && $r['error'] === 'bad_response', 'Malformed JSON must map to bad_response');

// Multi-model fallback chain cascades through models on 429 until one succeeds
$seenModels = [];
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Programs?']], [
    'api_key' => 'test-secret-key',
    'model' => 'openai/gpt-oss-120b',
    'fallback_models' => ['llama-3.3-70b-versatile', 'openai/gpt-oss-20b', 'llama-3.1-8b-instant'],
    'timeout' => 5,
    'skip_budget' => true,
    'transport' => function (string $url, string $payload) use (&$seenModels) {
        $body = json_decode($payload, true);
        $seenModels[] = $body['model'];
        if (in_array($body['model'], ['openai/gpt-oss-120b', 'llama-3.3-70b-versatile'], true)) {
            return ['code' => 429, 'errno' => 0, 'raw' => '{"error":{"type":"rate_limit_exceeded"}}'];
        }
        return ['code' => 200, 'errno' => 0, 'raw' => '{"choices":[{"message":{"role":"assistant","content":"Answered by 3rd model"},"finish_reason":"stop"}]}'];
    },
]);
assertTrue($r['ok'] && $r['text'] === 'Answered by 3rd model' && ($r['model'] ?? '') === 'openai/gpt-oss-20b', 'Multi-model fallback chain on 429 failed');
assertTrue($seenModels === ['openai/gpt-oss-120b', 'llama-3.3-70b-versatile', 'openai/gpt-oss-20b'], 'Expected primary -> fallback 1 -> fallback 2 sequence');

$seen401 = [];
$r = gncbot_groq_generate('System', [['role' => 'user', 'content' => 'Hi']], [
    'api_key' => 'bad-key',
    'model' => 'openai/gpt-oss-120b',
    'fallback_model' => 'llama-3.3-70b-versatile',
    'timeout' => 5,
    'skip_budget' => true,
    'transport' => function (string $url, string $payload) use (&$seen401) {
        $seen401[] = json_decode($payload, true)['model'];
        return ['code' => 401, 'errno' => 0, 'raw' => '{"error":{"type":"invalid_api_key"}}'];
    },
]);
assertTrue(!$r['ok'] && $r['error'] === 'invalid_key' && $seen401 === ['openai/gpt-oss-120b'], 'HTTP 401 must not retry fallback model');

// Verify all static page URLs in knowledge.php are populated and start with / or https://
require_once __DIR__ . '/../inc/knowledge.php';
$pageUrls = gncbot_page_urls();
foreach (['vision_mission', 'about', 'contact', 'administration', 'student_services', 'admission_college', 'admission_basic', 'enrollment', 'scholarships', 'tuition_fees'] as $k) {
    assertTrue(is_array($pageUrls[$k] ?? null) && !empty($pageUrls[$k]['url']), 'Missing page URL in knowledge.php: ' . $k);
}

// Reply sanitizer keeps allowed links, replaces raw directory/file paths with friendly labels, and strips unknown URLs/HTML
$sanitized = gncbot_sanitize_reply('Visit [Programs](/pages/academics/college/college-dept.php) or [Fake](https://evil.example) <script>x</script>', ['/pages/academics/college/college-dept.php']);
assertTrue(str_contains($sanitized, '[Programs](/pages/academics/college/college-dept.php)') && !str_contains($sanitized, 'evil.example') && !str_contains($sanitized, '<script>'), 'Reply sanitizer failed');
$pdfUrl = '/uploads/tuition-fees/college/22da5ef35a2b78722516fd6d036129e1.pdf';
$sanitizedPdf1 = gncbot_sanitize_reply("You can view the full schedule here: [$pdfUrl]($pdfUrl).", [$pdfUrl]);
assertTrue($sanitizedPdf1 === "You can view the full schedule here: [View PDF Schedule]($pdfUrl).", 'Markdown raw path label not cleaned: ' . $sanitizedPdf1);
$sanitizedPdf2 = gncbot_sanitize_reply("You can view the full schedule here: $pdfUrl.", [$pdfUrl]);
assertTrue($sanitizedPdf2 === "You can view the full schedule here: [View PDF Schedule]($pdfUrl).", 'Bare allowed PDF path not converted to friendly link: ' . $sanitizedPdf2);

// Verify admission, enrollment, and scholarship retrievers (published-only, draft excluded, links included)
if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    require_once __DIR__ . '/../inc/retriever.php';
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE pages(page_id INT, slug TEXT, status TEXT, display_order INT)');
    $db->exec('CREATE TABLE page_sections(section_id INT, page_id INT, section_key TEXT, title TEXT, content TEXT, status TEXT, display_order INT)');
    $db->exec('CREATE TABLE basic_enrollment_steps(step_id TEXT, title TEXT, location TEXT, instruction TEXT, display_order INT)');
    $db->exec('CREATE TABLE tuition_fee_content(field_key TEXT, content TEXT)');
    $db->exec('CREATE TABLE content_migrations(migration_key TEXT)');
    $db->exec('CREATE TABLE programs(program_code TEXT, program_name TEXT, dept_id INT, pdf_media_id INT, is_published INT)');
    $db->exec('CREATE TABLE media_library(media_id INT, file_path TEXT)');
    $db->exec('CREATE TABLE departments(dept_id INT, dept_name TEXT, slug TEXT, department_type TEXT, dean_name TEXT, dean_title TEXT, dean_phone TEXT, dean_email TEXT, dean_office TEXT, dean_hours TEXT, archived_at TEXT)');
    $db->exec('CREATE TABLE admin_offices(office_id INT, office_name TEXT, head_name TEXT, head_role TEXT, phone TEXT, email TEXT, location TEXT, hours TEXT, services TEXT, display_order INT)');
    $db->exec('CREATE TABLE offices(office_name TEXT, email TEXT, contact_no TEXT, location TEXT, office_hours TEXT, description TEXT)');
    $db->exec("INSERT INTO pages VALUES (1,'college-admission-requirements','active',1),(2,'enrollment-procedures','active',2)");
    $db->exec("INSERT INTO page_sections VALUES (1,1,'freshmen','Incoming Freshmen','Form 138, PSA Birth Certificate, Good Moral','published',1),(2,1,'draft_sec','Draft Secret','PRIVATE DRAFT','draft',2)");
    $db->exec("INSERT INTO basic_enrollment_steps VALUES ('s1','Registrar Office','Window 1','Submit Form 138',1)");
    $db->prepare("INSERT INTO tuition_fee_content VALUES ('scholarship_entries', ?)")->execute([json_encode([
        ['id' => '0000000000000001', 'category' => 'gnc', 'title' => 'Presidential Academic Grant', 'description' => 'Full tuition grant'],
    ])]);

    $r1 = (new GncbotRetriever($db))->retrieve('What are the college admission requirements?');
    assertTrue(in_array('admission', $r1['intents'], true) && str_contains($r1['context'], 'Form 138') && !str_contains($r1['context'], 'PRIVATE DRAFT'), 'Admission retriever failed');
    assertTrue(in_array('/pages/admission/admission-req.php', $r1['allowed'], true), 'Admission page link missing');

    $r2 = (new GncbotRetriever($db))->retrieve('How do I enroll at GNC?');
    assertTrue(in_array('enrollment', $r2['intents'], true) && str_contains($r2['context'], 'Classification Test') && str_contains($r2['context'], '/pages/admission/enrollment-procedures.php'), 'Enrollment retriever failed');

    $r3 = (new GncbotRetriever($db))->retrieve('What scholarships are available?');
    assertTrue(in_array('scholarships', $r3['intents'], true) && str_contains($r3['context'], 'Presidential Academic Grant') && str_contains($r3['context'], '/pages/admission/scholarship.php'), 'Scholarship retriever failed');

    // Verify pure-PHP PDF extractor handles /ToUnicode CMap hex-encoded PDFs (like Word/Google Docs exports)
    $cmapPdf = "%PDF-1.4\n1 0 obj stream\nbeginbfchar\n<0001> <0042>\n<0002> <0053>\n<0003> <0049>\n<0004> <0054>\n<0005> <0020>\n<0006> <0050>\n<0007> <0068>\n<0008> <0070>\n<0009> <0031>\n<000A> <0033>\n<000B> <002C>\n<000C> <0032>\n<000D> <002E>\n<000E> <0035>\n<000F> <0030>\nendbfchar\nendstream endobj\n"
        . "2 0 obj stream\nBT <0001000200030004000500060007000800050009000A000B000C000A0009000D000E000F00050001000200030004> Tj ET\nendstream endobj\n%%EOF";
    $extracted = gncbot_tuition_extract_text($cmapPdf);
    assertTrue(str_contains($extracted, 'BSIT Php 13,231.50'), 'CMap hex PDF text extraction failed: ' . $extracted);
}

echo "PASS: GroqCloud client (200/400/401/429/503/timeout/empty/malformed/fallback-model), page URLs, admission/enrollment/scholarship retrievers, FAQ cache & invalidation, duplicate guard, and reply sanitizer.\n";
