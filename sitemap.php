<?php
/**
 * Dynamic XML Sitemap for Guagua National Colleges, Inc. (gncipampanga.com).
 * Served at /sitemap.xml via .htaccess rewrite.
 */
require_once __DIR__ . '/config/config.php';

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}

$origin = 'https://gncipampanga.com';
$urls = [];

$addUrl = static function (string $path, string $changefreq = 'monthly', string $priority = '0.7', ?string $lastmod = null) use ($origin, &$urls): void {
    $normalized = gncBrowserUrl($path);
    $loc = str_starts_with($normalized, 'http://') || str_starts_with($normalized, 'https://')
        ? $normalized
        : $origin . '/' . ltrim($normalized, '/');
    if ($normalized === '/') {
        $loc = $origin . '/';
    }
    if (isset($urls[$loc])) {
        if ($lastmod && empty($urls[$loc]['lastmod'])) {
            $urls[$loc]['lastmod'] = $lastmod;
        }
        return;
    }
    $isoDate = null;
    if ($lastmod !== null && trim($lastmod) !== '') {
        $ts = strtotime($lastmod);
        if ($ts !== false) {
            $isoDate = gmdate('Y-m-d', $ts);
        }
    }
    $urls[$loc] = [
        'loc'        => $loc,
        'lastmod'    => $isoDate,
        'changefreq' => $changefreq,
        'priority'   => $priority,
    ];
};

// 1. Homepage & core listing routes
$addUrl('/', 'weekly', '1.0');
$addUrl('/news-and-announcement', 'daily', '0.9');
$addUrl('/news', 'daily', '0.8');
$addUrl('/announcement', 'daily', '0.8');

// 2. Indexable static public routes from the route registry
$excludedAliases = [
    '/college-department',
    '/department',
    '/organization',
    '/program',
];
$highPriorityAliases = [
    '/vision-mission',
    '/gnc-history',
    '/core-values',
    '/administration',
    '/basic-edu-dept',
    '/college-dept',
    '/graduate-school',
    '/admission-req',
    '/basic-education-admission-req',
    '/enrollment-procedures',
    '/tuition-fees',
    '/scholarship',
    '/contact-us',
    '/faq',
];

foreach (gncBrowserRoutes() as $alias => $target) {
    if (!str_starts_with($target, '/pages/')) continue;
    if (in_array($alias, $excludedAliases, true)) continue;
    // Skip dynamic program/department alias entries here; DB query below supplies active published records.
    if (preg_match('~^/pages/academics/college/(program|college-department)/[a-z0-9-]+$~', $target)) continue;

    $isLegal = str_starts_with($target, '/pages/legal/');
    $priority = $isLegal ? '0.3' : (in_array($alias, $highPriorityAliases, true) ? '0.8' : '0.7');
    $freq = $isLegal ? 'yearly' : ($alias === '/campus-event' || $alias === '/student-achievement' ? 'weekly' : 'monthly');
    $addUrl($alias, $freq, $priority);
}

// 3. Dynamic database-backed public content
try {
    $db = getDB();

    // Active college departments
    try {
        $stmt = $db->query(
            "SELECT slug, updated_at FROM departments
             WHERE archived_at IS NULL AND department_type = 'college' AND slug IS NOT NULL AND slug <> ''
             ORDER BY dept_id ASC"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = trim((string)($row['slug'] ?? ''));
            if ($slug === '' || preg_match('/graduate\s*-?\s*school/i', $slug)) continue;
            $addUrl('/departments/' . rawurlencode($slug), 'monthly', '0.8', $row['updated_at'] ?? null);
        }
    } catch (Throwable $e) {
        // Fallback if updated_at column differs
        try {
            $stmt = $db->query(
                "SELECT slug FROM departments
                 WHERE archived_at IS NULL AND department_type = 'college' AND slug IS NOT NULL AND slug <> ''
                 ORDER BY dept_id ASC"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $slug = trim((string)($row['slug'] ?? ''));
                if ($slug === '' || preg_match('/graduate\s*-?\s*school/i', $slug)) continue;
                $addUrl('/departments/' . rawurlencode($slug), 'monthly', '0.8');
            }
        } catch (Throwable $ignored) {}
    }

    // Published college & graduate programs
    try {
        $stmt = $db->query(
            "SELECT slug, program_code, updated_at FROM programs
             WHERE is_published = 1 AND dept_id IS NOT NULL
             ORDER BY program_id ASC"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = trim((string)($row['slug'] ?? ''));
            if ($slug === '') $slug = strtolower(trim((string)($row['program_code'] ?? '')));
            if ($slug === '') continue;
            $addUrl('/programs/' . rawurlencode($slug), 'monthly', '0.8', $row['updated_at'] ?? null);
        }
    } catch (Throwable $e) {
        try {
            $stmt = $db->query(
                "SELECT slug, program_code FROM programs
                 WHERE is_published = 1 AND dept_id IS NOT NULL
                 ORDER BY program_id ASC"
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $slug = trim((string)($row['slug'] ?? ''));
                if ($slug === '') $slug = strtolower(trim((string)($row['program_code'] ?? '')));
                if ($slug === '') continue;
                $addUrl('/programs/' . rawurlencode($slug), 'monthly', '0.8');
            }
        } catch (Throwable $ignored) {}
    }

    // Published news articles
    try {
        $stmt = $db->query(
            "SELECT news_id, slug, COALESCE(updated_at, published_at, created_at) AS lastmod
             FROM news
             WHERE status = 'published'
             ORDER BY COALESCE(published_at, created_at) DESC
             LIMIT 500"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = trim((string)($row['slug'] ?? ''));
            $path = $slug !== '' ? '/news-article?slug=' . rawurlencode($slug) : '/news-article?id=' . (int)$row['news_id'];
            $addUrl($path, 'monthly', '0.6', $row['lastmod'] ?? null);
        }
    } catch (Throwable $ignored) {}

    // Published announcements
    try {
        $stmt = $db->query(
            "SELECT announcement_id, slug, COALESCE(updated_at, published_at, created_at) AS lastmod
             FROM announcements
             WHERE status = 'published'
             ORDER BY COALESCE(published_at, created_at) DESC
             LIMIT 500"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = trim((string)($row['slug'] ?? ''));
            $path = $slug !== '' ? '/announcement-article?slug=' . rawurlencode($slug) : '/announcement-article?id=' . (int)$row['announcement_id'];
            $addUrl($path, 'monthly', '0.6', $row['lastmod'] ?? null);
        }
    } catch (Throwable $ignored) {}

    // Published events
    try {
        $stmt = $db->query(
            "SELECT event_id, COALESCE(updated_at, created_at) AS lastmod
             FROM events
             WHERE status = 'published'
             ORDER BY event_date DESC
             LIMIT 500"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $addUrl('/event?id=' . (int)$row['event_id'], 'monthly', '0.6', $row['lastmod'] ?? null);
        }
    } catch (Throwable $ignored) {}

    // Published student organizations (if helper exists)
    try {
        $orgHelper = __DIR__ . '/includes/student-organizations.php';
        if (is_file($orgHelper)) {
            require_once $orgHelper;
            if (function_exists('studentOrganizations')) {
                foreach (studentOrganizations(false) as $org) {
                    $slug = trim((string)($org['slug'] ?? ''));
                    if ($slug === '') continue;
                    $addUrl('/organization?slug=' . rawurlencode($slug), 'monthly', '0.5', $org['updated_at'] ?? null);
                }
            }
        }
    } catch (Throwable $ignored) {}
} catch (Throwable $e) {
    error_log('Sitemap DB warning: ' . $e->getMessage());
}

$xmlEscape = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
foreach ($urls as $entry) {
    echo "  <url>\n";
    echo "    <loc>" . $xmlEscape($entry['loc']) . "</loc>\n";
    if (!empty($entry['lastmod'])) {
        echo "    <lastmod>" . $xmlEscape($entry['lastmod']) . "</lastmod>\n";
    }
    echo "    <changefreq>" . $xmlEscape($entry['changefreq']) . "</changefreq>\n";
    echo "    <priority>" . $xmlEscape($entry['priority']) . "</priority>\n";
    echo "  </url>\n";
}
echo "</urlset>\n";
