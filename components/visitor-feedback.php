<?php
$studentEmailTabPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (isset($_GET['ce_preview']) || str_starts_with($studentEmailTabPath, '/admin') || http_response_code() === 404 || defined('GNC_STUDENT_EMAIL_TAB_RENDERED')) return;
define('GNC_STUDENT_EMAIL_TAB_RENDERED', true);
require_once __DIR__ . '/../admin/settings-functions.php';
try {
    $gncStudentEmailUrl = studentEmailUrl();
} catch (Throwable $exception) {
    $gncStudentEmailUrl = GNC_STUDENT_EMAIL_DEFAULT_URL;
    error_log('Student email link setting unavailable.');
}
$studentEmailEscape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="/assets/css/visitor-feedback.css?v=<?= filemtime(__DIR__ . '/../assets/css/visitor-feedback.css') ?>">
<a id="gncStudentEmailTab" class="gnc-student-email-tab" href="<?= $studentEmailEscape($gncStudentEmailUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="Access Student Email (opens in a new tab)">
    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true">
        <path d="M.05 3.555A2 2 0 0 1 2 2h12a2 2 0 0 1 1.95 1.555L8 8.414zM0 4.697v7.104l5.803-3.558zM6.761 8.83l-6.57 4.027A2 2 0 0 0 2 14h12a2 2 0 0 0 1.808-1.144l-6.57-4.027L8 9.586zm3.436-.586L16 11.801V4.697z"/>
    </svg>
    <span>ACCESS STUDENT EMAIL</span>
</a>
