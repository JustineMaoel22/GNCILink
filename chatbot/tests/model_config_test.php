<?php
/** Isolated GroqCloud model and URL configuration checks; no credentials, database or provider calls. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$settings = [];
function env(string $key, mixed $default = null): mixed {
    global $settings;
    return isset($settings[$key]) && $settings[$key] !== '' ? $settings[$key] : $default;
}
require_once __DIR__ . '/../inc/groq.php';

$modelCases = [
    [[], 'openai/gpt-oss-120b'],
    [['GROQ_MODEL' => 'llama-3.3-70b-versatile'], 'llama-3.3-70b-versatile'],
    [['GROQ_MODEL' => 'openai/gpt-oss-120b'], 'openai/gpt-oss-120b'],
    [['GROQ_MODEL' => ''], 'openai/gpt-oss-120b'],
    [['GROQ_MODEL' => '../../invalid?key=value'], 'openai/gpt-oss-120b'],
    [['GROQ_MODEL' => 'bad model with spaces'], 'openai/gpt-oss-120b'],
];
foreach ($modelCases as [$settings, $expected]) {
    if (gncbot_groq_model() !== $expected) {
        throw new RuntimeException('Incorrect Groq model selection: got ' . gncbot_groq_model() . ', expected ' . $expected);
    }
}

$urlCases = [
    [[], 'https://api.groq.com/openai/v1/chat/completions'],
    [['GROQ_API_URL' => 'https://api.groq.com/openai/v1/chat/completions'], 'https://api.groq.com/openai/v1/chat/completions'],
    [['GROQ_API_URL' => 'http://insecure.example/v1/chat/completions'], 'https://api.groq.com/openai/v1/chat/completions'],
    [['GROQ_API_URL' => 'not-a-url'], 'https://api.groq.com/openai/v1/chat/completions'],
];
foreach ($urlCases as [$settings, $expected]) {
    if (gncbot_groq_api_url() !== $expected) {
        throw new RuntimeException('Incorrect Groq API URL selection: got ' . gncbot_groq_api_url());
    }
}

$fallbackCases = [
    [[], 'openai/gpt-oss-120b', 'llama-3.3-70b-versatile'],
    [['GROQ_FALLBACK_MODEL' => 'llama-3.1-8b-instant'], 'openai/gpt-oss-120b', 'llama-3.1-8b-instant'],
    [['GROQ_FALLBACK_MODEL' => 'off'], 'openai/gpt-oss-120b', ''],
    [['GROQ_FALLBACK_MODEL' => 'none'], 'openai/gpt-oss-120b', ''],
    [['GROQ_FALLBACK_MODEL' => 'openai/gpt-oss-120b'], 'openai/gpt-oss-120b', ''],
    [['GROQ_FALLBACK_MODEL' => '../../bad'], 'openai/gpt-oss-120b', ''],
];
foreach ($fallbackCases as [$settings, $primary, $expected]) {
    if (gncbot_groq_fallback_model($primary) !== $expected) {
        throw new RuntimeException('Incorrect Groq fallback model selection: got ' . gncbot_groq_fallback_model($primary));
    }
}

$fallbackListCases = [
    [[], 'openai/gpt-oss-120b', ['llama-3.3-70b-versatile', 'openai/gpt-oss-20b', 'llama-3.1-8b-instant']],
    [['GROQ_FALLBACK_MODELS' => 'llama-3.3-70b-versatile, llama-3.1-8b-instant'], 'openai/gpt-oss-120b', ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant']],
    [['GROQ_FALLBACK_MODELS' => 'openai/gpt-oss-120b,../../bad,llama-3.1-8b-instant'], 'openai/gpt-oss-120b', ['llama-3.1-8b-instant']],
    [['GROQ_FALLBACK_MODELS' => 'off'], 'openai/gpt-oss-120b', []],
];
foreach ($fallbackListCases as [$settings, $primary, $expected]) {
    if (gncbot_groq_fallback_models($primary) !== $expected) {
        throw new RuntimeException('Incorrect Groq fallback list selection.');
    }
}

echo "PASS: GroqCloud model selection, multi-model fallback chain validation, invalid model rejection, and HTTPS endpoint validation.\n";
