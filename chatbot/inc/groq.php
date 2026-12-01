<?php
/**
 * Minimal GroqCloud OpenAI-compatible Chat Completions REST client.
 * - The API key is read server-side and sent in an Authorization Bearer header
 *   (never in the URL, logs, cURL error strings, or browser responses).
 * - Returns only coarse error codes; raw API errors are logged without secrets.
 */
declare(strict_types=1);

/** Return the configured GroqCloud model after strict validation. */
function gncbot_groq_model(): string
{
    $default = 'openai/gpt-oss-120b';
    $model = function_exists('env')
        ? (string)env('GROQ_MODEL', defined('GROQ_MODEL') ? GROQ_MODEL : $default)
        : (string)(getenv('GROQ_MODEL') ?: (defined('GROQ_MODEL') ? GROQ_MODEL : $default));
    $model = trim($model);
    if ($model === '' || str_contains($model, '..')) {
        return $default;
    }
    return preg_match('/^[a-z0-9][a-z0-9._\/\-]{1,100}$/i', $model) ? $model : $default;
}

/** Return ordered list of optional GroqCloud fallback models (empty array if disabled). */
function gncbot_groq_fallback_models(?string $primaryModel = null): array
{
    $default = 'llama-3.3-70b-versatile,openai/gpt-oss-20b,llama-3.1-8b-instant';
    $raw = function_exists('env')
        ? (string)env('GROQ_FALLBACK_MODELS', env('GROQ_FALLBACK_MODEL', defined('GROQ_FALLBACK_MODELS') ? GROQ_FALLBACK_MODELS : (defined('GROQ_FALLBACK_MODEL') ? GROQ_FALLBACK_MODEL : $default)))
        : (string)(getenv('GROQ_FALLBACK_MODELS') ?: getenv('GROQ_FALLBACK_MODEL') ?: (defined('GROQ_FALLBACK_MODELS') ? GROQ_FALLBACK_MODELS : (defined('GROQ_FALLBACK_MODEL') ? GROQ_FALLBACK_MODEL : $default)));
    $raw = trim($raw);
    if ($raw === '' || strcasecmp($raw, 'off') === 0 || strcasecmp($raw, 'none') === 0) {
        return [];
    }
    $primary = $primaryModel ?? gncbot_groq_model();
    $out = [];
    $seen = [strtolower($primary) => true];
    foreach (explode(',', $raw) as $item) {
        $m = trim($item);
        if ($m === '' || str_contains($m, '..') || !preg_match('/^[a-z0-9][a-z0-9._\/\-]{1,100}$/i', $m)) {
            continue;
        }
        $key = strtolower($m);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $m;
        if (count($out) >= 5) {
            break;
        }
    }
    return $out;
}

/** Compatibility helper returning the first configured fallback model (or empty string). */
function gncbot_groq_fallback_model(?string $primaryModel = null): string
{
    return gncbot_groq_fallback_models($primaryModel)[0] ?? '';
}

/** Return the configured GroqCloud API endpoint URL after strict validation. */
function gncbot_groq_api_url(): string
{
    $default = 'https://api.groq.com/openai/v1/chat/completions';
    $url = function_exists('env')
        ? (string)env('GROQ_API_URL', defined('GROQ_API_URL') ? GROQ_API_URL : $default)
        : (string)(getenv('GROQ_API_URL') ?: (defined('GROQ_API_URL') ? GROQ_API_URL : $default));
    $url = trim($url);
    if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host   = (string)parse_url($url, PHP_URL_HOST);
        if ($scheme === 'https' && $host !== '') {
            return $url;
        }
    }
    return $default;
}

/** Return the server-side GroqCloud API key (never falls back to Gemini keys). */
function gncbot_groq_api_key(): string
{
    $key = function_exists('env')
        ? (string)env('GROQ_API_KEY', defined('GROQ_API_KEY') ? GROQ_API_KEY : '')
        : (string)(getenv('GROQ_API_KEY') ?: ($_ENV['GROQ_API_KEY'] ?? (defined('GROQ_API_KEY') ? GROQ_API_KEY : '')));
    return trim($key);
}

/**
 * Call GroqCloud OpenAI-compatible Chat Completions API via PHP cURL.
 *
 * @param string $systemInstruction System prompt sent once in the system message
 * @param array  $messages          Conversation turns: [['role'=>'user'|'assistant'|'model','content'|'text'=>'...'], ...]
 * @param array  $options           Optional overrides for testing: api_key, model, url, timeout, max_tokens, skip_budget
 * @return array{ok:bool,text?:string,error?:string,http_code?:int}
 *   error: not_configured | rate_limited | invalid_key | bad_request | timeout | unavailable | bad_response
 */
function gncbot_groq_generate(string $systemInstruction, array $messages, array $options = []): array
{
    $key = isset($options['api_key']) ? trim((string)$options['api_key']) : gncbot_groq_api_key();
    if ($key === '') {
        error_log('[gncbot] Groq API key is not configured');
        return ['ok' => false, 'error' => 'not_configured'];
    }

    $primaryModel = isset($options['model']) && is_string($options['model']) && trim($options['model']) !== ''
        ? trim($options['model'])
        : gncbot_groq_model();
    if (array_key_exists('fallback_models', $options)) {
        $fallbacks = is_array($options['fallback_models']) ? $options['fallback_models'] : [];
    } elseif (array_key_exists('fallback_model', $options)) {
        $fb = is_string($options['fallback_model']) ? trim($options['fallback_model']) : '';
        $fallbacks = $fb !== '' ? [$fb] : [];
    } else {
        $fallbacks = gncbot_groq_fallback_models($primaryModel);
    }
    $candidateModels = [$primaryModel];
    $seenModels = [strtolower($primaryModel) => true];
    foreach ($fallbacks as $fb) {
        $fb = is_string($fb) ? trim($fb) : '';
        if ($fb !== '' && !isset($seenModels[strtolower($fb)])) {
            $seenModels[strtolower($fb)] = true;
            $candidateModels[] = $fb;
        }
    }
    $url = isset($options['url']) && is_string($options['url']) && trim($options['url']) !== ''
        ? trim($options['url'])
        : gncbot_groq_api_url();
    $timeout = isset($options['timeout'])
        ? max(2, (int)$options['timeout'])
        : max(5, (int)(function_exists('env') ? env('GROQ_TIMEOUT', defined('GROQ_TIMEOUT') ? GROQ_TIMEOUT : 20) : 20));
    $maxTokens = isset($options['max_tokens'])
        ? max(128, min(4096, (int)$options['max_tokens']))
        : max(128, min(4096, (int)(function_exists('env') ? env('GROQ_MAX_TOKENS', defined('GROQ_MAX_TOKENS') ? GROQ_MAX_TOKENS : 1024) : 1024)));

    $chatMessages = [];
    if (trim($systemInstruction) !== '') {
        $chatMessages[] = ['role' => 'system', 'content' => $systemInstruction];
    }
    foreach ($messages as $m) {
        if (!is_array($m)) { continue; }
        $role = (string)($m['role'] ?? '');
        if ($role === 'model') { $role = 'assistant'; }
        if ($role !== 'user' && $role !== 'assistant') { continue; }
        $content = (string)($m['content'] ?? ($m['text'] ?? ''));
        if (trim($content) === '') { continue; }
        $chatMessages[] = ['role' => $role, 'content' => $content];
    }
    if (!$chatMessages) {
        return ['ok' => false, 'error' => 'bad_request'];
    }

    $skipBudget = !empty($options['skip_budget']);
    if (!$skipBudget) {
        require_once __DIR__ . '/../../includes/request-protection.php';
    }

    $dailyLimit = max(1, (int)(function_exists('env') ? env('GNCBOT_DAILY_LIMIT', defined('GNCBOT_DAILY_LIMIT') ? GNCBOT_DAILY_LIMIT : 1000) : 1000));
    $deadline   = microtime(true) + max(10, min(28, $timeout + 8));
    $lastError  = ['ok' => false, 'error' => 'unavailable'];

    foreach ($candidateModels as $modelIndex => $model) {
        if ($modelIndex > 0) {
            error_log('[gncbot] groq switching to fallback model=' . $model);
        }
        // Reasoning models (e.g. openai/gpt-oss-120b) perform faster and use fewer free-tier tokens with low reasoning effort.
        $useReasoningEffort = stripos($model, 'gpt-oss') !== false;
        $buildPayload = static function (bool $withReasoningEffort) use ($model, $chatMessages, $maxTokens): string|false {
            $body = [
                'model'                 => $model,
                'messages'              => $chatMessages,
                'temperature'           => 0.2,
                'top_p'                 => 0.9,
                'max_completion_tokens' => $maxTokens,
            ];
            if ($withReasoningEffort) {
                $body['reasoning_effort'] = 'low';
            }
            return json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        };

        $payload = $buildPayload($useReasoningEffort);
        if ($payload === false) {
            return ['ok' => false, 'error' => 'bad_response'];
        }

        $hasFallback = $modelIndex < count($candidateModels) - 1;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $remaining = (int)floor($deadline - microtime(true));
            if ($remaining < 1) {
                return ['ok' => false, 'error' => 'timeout'];
            }
            if (!$skipBudget && !gncIntegrationReserve('chatbot-groq', 1000, $dailyLimit * 2)) {
                return ['ok' => false, 'error' => 'rate_limited'];
            }

            if (isset($options['transport']) && is_callable($options['transport'])) {
                $resp = ($options['transport'])($url, $payload, $key, $timeout);
                $raw  = $resp['raw'] ?? false;
                $errn = (int)($resp['errno'] ?? 0);
                $code = (int)($resp['code'] ?? 0);
            } else {
                $ch = curl_init($url);
                if ($ch === false) {
                    error_log('[gncbot] groq curl_init failed');
                    return ['ok' => false, 'error' => 'unavailable'];
                }
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $payload,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT        => min($remaining, max(2, $timeout)),
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HTTPHEADER     => [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $key,
                    ],
                ]);
                $raw  = curl_exec($ch);
                $errn = curl_errno($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $ch   = null;
            }

            if ($raw === false) {
                error_log('[gncbot] groq curl error #' . $errn);
                if ($attempt === 0 && in_array($errn, [CURLE_COULDNT_CONNECT, CURLE_RECV_ERROR], true)) {
                    usleep(400000);
                    continue;
                }
                return ['ok' => false, 'error' => $errn === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'unavailable'];
            }

            $data = json_decode((string)$raw, true);

            if ($code >= 200 && $code < 300) {
                if (!is_array($data)) {
                    error_log('[gncbot] groq malformed JSON response model=' . $model);
                    return ['ok' => false, 'error' => 'bad_response'];
                }
                $choice = $data['choices'][0] ?? null;
                $text   = is_array($choice) && isset($choice['message']['content']) && is_string($choice['message']['content'])
                    ? trim($choice['message']['content'])
                    : '';
                if ($text === '') {
                    $finish = is_array($choice) ? (string)($choice['finish_reason'] ?? 'none') : 'none';
                    error_log('[gncbot] groq empty response, finish_reason=' . $finish . ' model=' . $model);
                    return ['ok' => false, 'error' => 'bad_response'];
                }
                return ['ok' => true, 'text' => $text, 'model' => $model];
            }

            // Log HTTP status and short error type only (never the API key, headers, or visitor text).
            $errType = is_array($data) ? (string)($data['error']['type'] ?? ($data['error']['code'] ?? '')) : '';
            error_log('[gncbot] groq http ' . $code . ($errType !== '' ? ' ' . $errType : '') . ' model=' . $model);

            // Retry once without reasoning_effort if a model rejects that optional parameter.
            if ($code === 400 && $useReasoningEffort) {
                $useReasoningEffort = false;
                $payload = $buildPayload(false);
                if ($payload === false) {
                    return ['ok' => false, 'error' => 'bad_response'];
                }
                continue;
            }

            if ($code === 401 || $code === 403) {
                return ['ok' => false, 'error' => 'invalid_key', 'http_code' => $code];
            }
            if ($code === 429) {
                $lastError = ['ok' => false, 'error' => 'rate_limited', 'http_code' => $code];
                if ($hasFallback) { break; }
                return $lastError;
            }
            if ($code === 400) {
                $lastError = ['ok' => false, 'error' => 'bad_request', 'http_code' => $code];
                if ($hasFallback) { break; }
                return $lastError;
            }
            if (in_array($code, [500, 502, 503], true)) {
                $lastError = ['ok' => false, 'error' => 'unavailable', 'http_code' => $code];
                if ($hasFallback) { break; }
                if ($attempt === 0) {
                    usleep(500000);
                    continue;
                }
                return $lastError;
            }
            return ['ok' => false, 'error' => ($code >= 500 || $code === 0) ? 'unavailable' : 'bad_response', 'http_code' => $code];
        }
    }

    return $lastError;
}

/**
 * Keep only URLs that were actually supplied in the retrieved information.
 * Markdown links to unknown URLs are reduced to their label; bare unknown URLs are removed.
 */
function gncbot_sanitize_reply(string $text, array $allowedUrls): string
{
    $allowed = array_flip($allowedUrls);
    $isOk = function (string $u) use ($allowed): bool {
        $u = rtrim($u, '.,;:)');
        return isset($allowed[$u]) || isset($allowed[html_entity_decode($u)]);
    };
    $friendlyLabel = static function (string $url): string {
        $clean = rtrim($url, '.,;:)');
        if (preg_match('/\.pdf(?:[?#]|$)/i', $clean)) {
            return 'View PDF Schedule';
        }
        if (str_contains($clean, 'tuition-fees')) { return 'Tuition and Fees'; }
        if (str_contains($clean, 'scholarship')) { return 'Scholarship Opportunities'; }
        if (str_contains($clean, 'enrollment-procedures')) { return 'Enrollment Procedures'; }
        if (str_contains($clean, 'admission-req')) { return 'Admission Requirements'; }
        if (str_contains($clean, 'contact-us')) { return 'Contact Us'; }
        return 'View Page';
    };
    $looksLikePath = static function (string $label): bool {
        $t = trim($label);
        return str_starts_with($t, '/') || str_starts_with($t, 'http://') || str_starts_with($t, 'https://')
            || (bool)preg_match('#(?:^|\s)/(?:uploads|pages|assets|chatbot)/#i', $t);
    };
    $text = preg_replace_callback('/\[([^\]]{1,200})\]\(([^)\s]{1,300})\)/u', function ($m) use ($isOk, $friendlyLabel, $looksLikePath) {
        if (!$isOk($m[2])) {
            return $looksLikePath($m[1]) ? '' : $m[1];
        }
        $label = $looksLikePath($m[1]) ? $friendlyLabel($m[2]) : $m[1];
        return '[' . $label . '](' . $m[2] . ')';
    }, $text) ?? $text;
    // bare URLs / root-relative paths that are not inside a markdown link
    $text = preg_replace_callback('~(?<![\(\[/\w])(https?://[^\s)\]]+|/[A-Za-z0-9_\-./]+\.(?:php|html|pdf)[^\s)\]]*|/\?program=[^\s)\]]+)~u', function ($m) use ($isOk, $friendlyLabel) {
        if (!$isOk($m[1])) { return ''; }
        $raw = $m[1];
        $trail = '';
        if (preg_match('/([.,;:]+)$/', $raw, $tm)) {
            $trail = $tm[1];
            $raw = substr($raw, 0, -strlen($trail));
        }
        return '[' . $friendlyLabel($raw) . '](' . $raw . ')' . $trail;
    }, $text) ?? $text;
    $text = strip_tags($text);
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    $len = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    if ($len > 2000) {
        $cut = function_exists('mb_substr') ? mb_substr($text, 0, 2000) : substr($text, 0, 2000);
        return rtrim($cut) . '...';
    }
    return trim($text);
}
