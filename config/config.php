<?php
require_once __DIR__ . '/../includes/browser-urls.php';
function loadEnv(string $path): void {
    if (!file_exists($path)) {
        return; // fine in prod if real env vars are set another way
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        // Strip surrounding quotes if present
        if (strlen($value) >= 2 && (
            ($value[0] === '"' && $value[-1] === '"') ||
            ($value[0] === "'" && $value[-1] === "'")
        )) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv("$key=$value");
        }
        $_ENV[$key] = $value;
    }
}

/** Optional hosted credentials override values loaded from the fallback .env. */
function loadSecretsArray(string $path): void {
    if (!is_file($path)) return;
    $secrets = require $path;
    if (!is_array($secrets)) {
        throw new RuntimeException('config/secrets.php must return an array.');
    }
    // Validate everything before applying any values; never include secrets in errors.
    foreach ($secrets as $key => $value) {
        if (!is_string($key) || !preg_match('/^[A-Z_][A-Z0-9_]*$/D', $key)
            || (!is_string($value) && !is_int($value) && !is_bool($value) && !is_float($value))) {
            throw new RuntimeException('config/secrets.php contains an invalid configuration entry.');
        }
    }
    foreach ($secrets as $key => $value) {
        $_ENV[$key] = (string)$value;
        putenv($key . '=' . (string)$value);
    }
}

loadEnv(__DIR__ . '/../.env');
loadSecretsArray(__DIR__ . '/secrets.php');
require_once __DIR__ . '/../includes/request-protection.php';
gncRequestBoundary();
// Deployment URL routing needs the environment/secrets overrides loaded first.
gncBrowserRoutingStart();

/**
 * Small helper: fetch an env var, with an optional default and the
 * ability to mark it as required (throws instead of silently
 * continuing with an empty secret).
 */
function env(string $key, $default = null, bool $required = false) {
    $value = getenv($key);
    if ($value === false) {
        $value = $_ENV[$key] ?? null;
    }
    if ($value === null || $value === '') {
        if ($required) {
            error_log("Missing required environment variable: $key");
            die(json_encode(['error' => "Server misconfigured (missing $key)."]));
        }
        return $default;
    }
    return $value;
}

// ------------------------------------------------------------
// Database
// ------------------------------------------------------------
$configuredDbHost = $_ENV['DB_HOST'] ?? '127.0.0.1';
if ($configuredDbHost === 'db' && PHP_SAPI === 'cli' && gethostbyname('db') === 'db') {
    $configuredDbHost = '127.0.0.1';
}
define('DB_HOST', $configuredDbHost);
define('DB_NAME', $_ENV['DB_NAME']);
define('DB_USER', $_ENV['DB_USER']);
define('DB_PASS', $_ENV['DB_PASS']);
define('DB_CHARSET', $_ENV['DB_CHARSET'] ?? 'utf8mb4');

// ------------------------------------------------------------
// Application Settings
// ------------------------------------------------------------
define('APP_NAME', $_ENV['APP_NAME'] ?? 'GNC Admin System');
$rawAppUrl = trim((string)($_ENV['APP_URL'] ?? 'http://localhost:8080/admin'));
if ($rawAppUrl !== '' && !preg_match('#^https?://#i', $rawAppUrl)) {
    $rawHost = strtolower((string)preg_replace('#[:/].*$#', '', $rawAppUrl));
    $rawScheme = in_array($rawHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true) ? 'http://' : 'https://';
    $rawAppUrl = $rawScheme . ltrim($rawAppUrl, '/');
}
define('APP_URL', $rawAppUrl ?: 'http://localhost:8080/admin');
define('SESSION_TIMEOUT', max(60,(int)env('SESSION_TIMEOUT',3600))); // 1 hour
// Validate before casting: casting a missing value first turns the fallback into 0.
define('OTP_EXPIRY', filter_var($_ENV['OTP_EXPIRY'] ?? 300, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]) ?: 300);                  // 5 minutes
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_DURATION', 900); // 15 minutes

// ------------------------------------------------------------
// Email Configuration
// ------------------------------------------------------------
// cPanel mailbox SMTP uses the hosting account's mail client settings.
define('MAIL_TRANSPORT', strtolower(trim((string)env('MAIL_TRANSPORT', 'smtp'))));
define('MAIL_HOST', trim((string)env('MAIL_HOST', '')));
define('MAIL_PORT', (int) env('MAIL_PORT',587));
define('MAIL_USERNAME', trim((string)env('MAIL_USERNAME', '')));
define('MAIL_PASSWORD', (string)env('MAIL_PASSWORD', ''));
define('MAIL_FROM_ADDRESS', trim((string)env('MAIL_FROM_ADDRESS', MAIL_USERNAME)));
define('MAIL_FROM_NAME', trim((string)env('MAIL_FROM_NAME', 'GNC Admin System')));
define('MAIL_ENCRYPTION', strtolower(trim((string)env('MAIL_ENCRYPTION', 'tls'))));

// ------------------------------------------------------------
// Facebook Page Feed
// ------------------------------------------------------------
define('FB_PAGE_ID', (string)env('FB_PAGE_ID', ''));
define('FB_ACCESS_TOKEN', (string)env('FB_ACCESS_TOKEN', ''));

// ------------------------------------------------------------
// Upload Setting
// ------------------------------------------------------------
define('UPLOAD_PATH', __DIR__ . '/../uploads/');
define('UPLOAD_URL', APP_URL . '/uploads/');
define('MAX_FILE_SIZE', 5 * 1024 * 1024);// 5 MB per saved image
require_once __DIR__ . '/../includes/image-upload.php';
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);

define('GEMINI_API_KEY', env('GEMINI_API_KEY', ''));
// Dedicated keys override the legacy shared key independently.
define('CHATBOT_API_KEY', env('CHATBOT_API_KEY', GEMINI_API_KEY));
if (!defined('PHOTO_CHECK_API_KEY')) define('PHOTO_CHECK_API_KEY', env('PHOTO_CHECK_API_KEY', GEMINI_API_KEY));
define('GEMINI_MODEL', $_ENV['GEMINI_MODEL'] ?? 'gemini-3.6-flash');
define('GEMINI_FALLBACK_MODELS', $_ENV['GEMINI_FALLBACK_MODELS'] ?? 'gemini-2.5-flash,gemini-2.5-flash-lite');
define('GEMINI_TIMEOUT', (int) env('GEMINI_TIMEOUT', 20));

// ------------------------------------------------------------
// Cian Chatbot (GroqCloud)
// ------------------------------------------------------------
define('GROQ_API_KEY', trim((string) env('GROQ_API_KEY', '')));
define('GROQ_MODEL', trim((string) env('GROQ_MODEL', 'openai/gpt-oss-120b')));
define('GROQ_FALLBACK_MODELS', trim((string) env('GROQ_FALLBACK_MODELS', env('GROQ_FALLBACK_MODEL', 'llama-3.3-70b-versatile,openai/gpt-oss-20b,llama-3.1-8b-instant'))));
define('GROQ_FALLBACK_MODEL', trim((string) explode(',', GROQ_FALLBACK_MODELS)[0]));
define('GROQ_API_URL', trim((string) env('GROQ_API_URL', 'https://api.groq.com/openai/v1/chat/completions')));
define('GROQ_TIMEOUT', max(5, (int) env('GROQ_TIMEOUT', 20)));
define('GROQ_MAX_TOKENS', max(128, min(4096, (int) env('GROQ_MAX_TOKENS', 1024))));
define('GNCBOT_CACHE_TTL', max(0, (int) env('GNCBOT_CACHE_TTL', 21600)));
define('GNCBOT_IP_LIMIT', (int) ($_ENV['GNCBOT_IP_LIMIT'] ?? 20));
define('GNCBOT_DAILY_LIMIT', (int) ($_ENV['GNCBOT_DAILY_LIMIT'] ?? 1000));

/**
 * Get database connection (PDO)
 */
function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('Database connection failed: ' . $e->getMessage());
            die(json_encode(['error' => 'Database connection failed.']));
        }
    }
    return $pdo;
}
