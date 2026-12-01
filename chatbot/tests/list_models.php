<?php
/**
 * Lists the GroqCloud models your GROQ_API_KEY can use for chat completions.
 *   php chatbot/tests/list_models.php
 * Put one of the printed names in .env or config/secrets.php as GROQ_MODEL=...
 * The API key is never printed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../inc/groq.php';

$key = gncbot_groq_api_key();
if ($key === '') {
    fwrite(STDERR, "GROQ_API_KEY is not configured.\n");
    exit(1);
}

$modelsUrl = 'https://api.groq.com/openai/v1/models';
$ch = curl_init($modelsUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key],
]);
$raw  = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
$ch   = null;

if ($raw === false) {
    fwrite(STDERR, "Network error: $err\n(The server may be blocked from reaching api.groq.com)\n");
    exit(1);
}
$d = json_decode($raw, true);
if ($code !== 200 || !is_array($d)) {
    fwrite(STDERR, "HTTP $code: " . ($d['error']['type'] ?? 'error') . ' - ' . ($d['error']['message'] ?? '') . "\n");
    exit(1);
}

$chat = [];
foreach ($d['data'] ?? [] as $m) {
    $id = (string)($m['id'] ?? '');
    if ($id === '' || preg_match('/whisper|tts|playai|guard|orpheus/i', $id)) { continue; }
    $chat[] = $id;
}
sort($chat);
echo "GroqCloud chat models available to your key:\n";
foreach ($chat as $n) { echo "  $n\n"; }
$preferred = in_array('openai/gpt-oss-120b', $chat, true) ? 'openai/gpt-oss-120b' : ($chat[0] ?? '(none found)');
echo "\nSuggested: GROQ_MODEL=$preferred\n";
