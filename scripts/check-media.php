<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/image-upload.php';
echo json_encode(imageUploadEnvironment(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
