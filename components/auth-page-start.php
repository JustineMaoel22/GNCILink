<?php $e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); ?>
<!doctype html>
<html lang="en">
<head>
    <script src="/assets/js/request-guard.js?v=<?= (int) filemtime(__DIR__.'/../assets/js/request-guard.js') ?>"></script>
    <meta charset="utf-8">
    <?php require_once __DIR__.'/../includes/pwa.php'; echo gncPwaHead(true); ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($authTitle) ?> — GNCILink Admin Panel</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&amp;family=Noto+Serif:wght@600;700&amp;display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="/assets/css/login-style.css?v=<?= (int) filemtime(__DIR__.'/../assets/css/login-style.css') ?>">
    <link rel="stylesheet" href="/assets/css/auth-security.css?v=<?= (int) filemtime(__DIR__.'/../assets/css/auth-security.css') ?>">
</head>
<body class="auth-page">
<div class="auth-shell">
    <aside class="auth-stage" aria-label="Guagua National Colleges institutional showcase">
        <div class="auth-stage-backdrop" aria-hidden="true"></div>
        <div class="auth-stage-inner">
            <div class="auth-stage-copy">
                <p class="auth-stage-kicker">Official Administration Portal</p>
                <h2 class="auth-stage-title">GNCILink Content &amp; Campus Workspace</h2>
                <p class="auth-stage-desc">Authorized workspace for managing institutional announcements, academic programs, events, and official web publications.</p>
            </div>
        </div>
    </aside>
    <main class="login-wrapper auth-wrapper">
        <section class="login-card" aria-labelledby="auth-title">
            <header class="login-header">
                <div class="brand-row">
                    <img class="login-logo" src="/assets/images/logos/gnc-logo-v1.svg" alt="Guagua National Colleges logo" width="44" height="44">
                    <span class="brand-name">GNCILink <small>ADMIN PANEL</small></span>
                </div>
                <h1 id="auth-title"><?= $e($authTitle) ?></h1>
                <p class="auth-intro"><?= $e($authIntro) ?></p>
            </header>
            <div class="login-body">
