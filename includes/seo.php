<?php
/**
 * Site-wide technical and on-page SEO metadata & JSON-LD structured data
 * for Guagua National Colleges, Inc. (gncipampanga.com).
 *
 * Hooked automatically via gncBrowserHtml() in includes/browser-urls.php so
 * every public page receives consistent, non-duplicate SEO tags while admin,
 * preview, and utility pages are marked noindex, nofollow.
 */

function gncSeoOrigin(): string {
    return 'https://gncipampanga.com';
}

function gncSeoDefaultImage(): string {
    return gncSeoOrigin() . '/assets/images/pwa/icon-512.png';
}

function gncSeoDefaultDescription(): string {
    return 'Guagua National Colleges, Inc. (GNCI) is a premier educational institution in Guagua, Pampanga offering Basic Education, College, and Graduate School programs since 1918.';
}

/** Curated SEO meta descriptions for core public routes. */
function gncSeoRouteDescriptions(): array {
    return [
        '/'                               => 'Guagua National Colleges, Inc. (GNCI) in Guagua, Pampanga — nurturing globally competitive graduates since 1918 through Basic Education, College, and Graduate School programs.',
        '/vision-mission'                 => 'Read the Vision and Mission of Guagua National Colleges, Inc. (GNCI) in Guagua, Pampanga, guided by Fides, Scientia et. Patria.',
        '/gnc-history'                    => 'Discover the heritage and history of Guagua National Colleges, Inc. (GNCI), serving learners in Guagua and Western Pampanga since 1918.',
        '/core-values'                    => 'Explore the founding core values of Guagua National Colleges, Inc. — Fides (Faith), Scientia (Knowledge), and Patria (Love of Country).',
        '/logo-meaning'                   => 'Learn the symbolism and heritage behind the official institutional seal and logo of Guagua National Colleges, Inc. (GNCI).',
        '/administration'                 => 'Meet the Board of Trustees, Corporate Officers, Board of Administration, and Heads of Student Services at Guagua National Colleges, Inc.',
        '/the-devs'                       => 'Meet the capstone development team behind GNCILink, the official web platform of Guagua National Colleges, Inc.',
        '/basic-edu-dept'                 => 'Explore the Basic Education Department of Guagua National Colleges, Inc., including CASA and Grade School Montessori, High School Montessori, Junior High School, and Senior High School.',
        '/casa-gradeschool'               => 'CASA and Grade School Montessori program at Guagua National Colleges, Inc. — holistic early childhood and elementary education in Guagua, Pampanga.',
        '/hs-monte'                       => 'High School Montessori program at Guagua National Colleges, Inc. — student-centered secondary education in Guagua, Pampanga.',
        '/jhs-regular'                    => 'Junior High School Regular program at Guagua National Colleges, Inc. — building strong academic foundations, character, and leadership.',
        '/shs-regular'                    => 'Senior High School Regular program at Guagua National Colleges, Inc. — preparing Pampanga students for college, careers, and lifelong success.',
        '/college-dept'                   => 'Discover the College Departments and undergraduate degree programs offered at Guagua National Colleges, Inc. in Guagua, Pampanga.',
        '/graduate-school'                => 'Advance your career with Graduate School master’s and doctoral programs at Guagua National Colleges, Inc. in Guagua, Pampanga.',
        '/phd-educ-mgt'                   => 'Doctor of Philosophy in Educational Management (PhD) at Guagua National Colleges, Inc. Graduate School in Guagua, Pampanga.',
        '/ma-public-admin'                => 'Master in Public Administration (MPA) at Guagua National Colleges, Inc. Graduate School in Guagua, Pampanga.',
        '/ma-educ'                        => 'Master of Arts in Education (MAEd) at Guagua National Colleges, Inc. Graduate School in Guagua, Pampanga.',
        '/ma-business-admin'              => 'Master in Business Administration (MBA) at Guagua National Colleges, Inc. Graduate School in Guagua, Pampanga.',
        '/basic-education-admission-req'  => 'View Basic Education admission requirements for incoming CASA, Grade School, Junior High School, and Senior High School students at Guagua National Colleges, Inc.',
        '/admission-req'                  => 'Check College admission requirements for freshmen, transferees, and returning students at Guagua National Colleges, Inc.',
        '/enrollment-procedures'          => 'Step-by-step enrollment procedures for Basic Education, College, and Graduate School applicants at Guagua National Colleges, Inc.',
        '/tuition-fees'                   => 'View tuition and fees information and downloadable fee guides for Guagua National Colleges, Inc. programs.',
        '/scholarship'                    => 'Explore academic, athletic, institutional, and government scholarship opportunities at Guagua National Colleges, Inc.',
        '/online-payment-guide'           => 'Follow the official online payment guide for tuition and school fees at Guagua National Colleges, Inc.',
        '/student-org'                    => 'Explore student organizations and leadership programs at Guagua National Colleges, Inc.',
        '/campus-event'                   => 'Stay updated on campus events, celebrations, and school activities at Guagua National Colleges, Inc.',
        '/community-activity'             => 'Discover community extension activities and outreach initiatives led by Guagua National Colleges, Inc.',
        '/athletics-sports'               => 'Celebrate GNCI athletic spirit — explore varsity teams, sports programs, and facilities at Guagua National Colleges, Inc.',
        '/student-achievement'            => 'Read about student honors, board passers, competitions, and achievements at Guagua National Colleges, Inc.',
        '/alumni'                         => 'Connect with the Guagua National Colleges, Inc. Alumni community, stories, and homecoming updates.',
        '/news-and-announcement'          => 'Read the latest official news, campus announcements, and upcoming events from Guagua National Colleges, Inc.',
        '/news'                           => 'Browse official news stories and campus updates from Guagua National Colleges, Inc.',
        '/announcement'                   => 'Read official advisories, schedules, and school announcements from Guagua National Colleges, Inc.',
        '/faq'                            => 'Find answers to frequently asked questions about admissions, enrollment, scholarships, portals, and student services at Guagua National Colleges, Inc.',
        '/contact-us'                     => 'Contact Guagua National Colleges, Inc. in Guagua, Pampanga — view our address, office hours, phone number, email, and inquiry form.',
        '/privacy-policy'                 => 'Privacy Policy for the official website of Guagua National Colleges, Inc. (GNCILink).',
        '/terms-of-use'                   => 'Terms of Use for the official website of Guagua National Colleges, Inc. (GNCILink).',
        '/cookie-policy'                  => 'Cookie Policy and browser privacy choices for the official website of Guagua National Colleges, Inc. (GNCILink).',
    ];
}

function gncSeoCleanText(string $html, int $maxLength = 160): string {
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string)preg_replace('/\s+/u', ' ', $text));
    if ($text === '') return '';
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxLength) {
        $slice = mb_substr($text, 0, $maxLength - 1, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace > (int)($maxLength * 0.6)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }
        return rtrim($slice, " \t\n\r\0\x0B.,;:-") . '…';
    }
    if (strlen($text) > $maxLength) {
        return rtrim(substr($text, 0, $maxLength - 1)) . '…';
    }
    return $text;
}

function gncSeoAbsoluteUrl(string $url): string {
    $url = trim($url);
    if ($url === '') return '';
    if (preg_match('~^https?://~i', $url)) return $url;
    if (str_starts_with($url, '//')) return 'https:' . $url;
    return gncSeoOrigin() . '/' . ltrim($url, '/');
}

function gncSeoExtractFirstParagraph(string $html): string {
    $scope = $html;
    if (preg_match('~<main\b[^>]*>(.*?)</main\s*>~is', $html, $m)) {
        $scope = $m[1];
    }
    $scope = (string)preg_replace('~<(?:script|style|nav|form|dialog|noscript)\b[^>]*>.*?</(?:script|style|nav|form|dialog|noscript)\s*>~is', ' ', $scope);
    if (preg_match_all('~<p\b[^>]*>(.*?)</p\s*>~is', $scope, $matches)) {
        foreach ($matches[1] as $raw) {
            $clean = gncSeoCleanText($raw, 160);
            if (strlen($clean) >= 45) return $clean;
        }
    }
    return '';
}

function gncSeoExtractFirstImage(string $html): string {
    $scope = $html;
    if (preg_match('~<main\b[^>]*>(.*?)</main\s*>~is', $html, $m)) {
        $scope = $m[1];
    }
    if (preg_match_all('~<img\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1~is', $scope, $matches)) {
        foreach ($matches[2] as $rawSrc) {
            $src = html_entity_decode(trim($rawSrc), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($src === '' || str_starts_with($src, 'data:') || str_starts_with($src, 'blob:')) continue;
            if (!preg_match('~\.(?:png|jpe?g|webp)(?:[?#].*)?$~i', $src)) continue;
            if (stripos($src, 'chatbot') !== false || stripos($src, 'placeholder') !== false) continue;
            return gncSeoAbsoluteUrl($src);
        }
    }
    return '';
}

function gncSeoExtractBreadcrumbs(string $html): array {
    if (!preg_match('~<nav\b[^>]*aria-label\s*=\s*(["\'])breadcrumb\1[^>]*>(.*?)</nav\s*>~is', $html, $m)) {
        return [];
    }
    $navHtml = $m[2];
    $items = [];
    $pos = 1;
    // Match anchors, plain/current spans, and list items inside breadcrumb nav (skip separator glyphs)
    if (preg_match_all('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>|<li\b[^>]*>(.*?)</li\s*>|<span\b[^>]*>(.*?)</span\s*>~is', $navHtml, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $row) {
            if (isset($row[2]) && $row[2] !== '') {
                $href = html_entity_decode(trim($row[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $name = gncSeoCleanText($row[3] ?? '', 90);
                if ($name === '' && ($href === '/' || $href === '/index.php')) $name = 'Home';
                if ($name === '') continue;
                $cleanHref = gncBrowserUrl($href);
                $items[] = [
                    '@type'    => 'ListItem',
                    'position' => $pos++,
                    'name'     => $name,
                    'item'     => gncSeoAbsoluteUrl($cleanHref),
                ];
            } else {
                $rawInner = ($row[4] ?? '') !== '' ? $row[4] : ($row[5] ?? '');
                // If an <li> wraps an <a>, handle the anchor cleanly instead of duplicating
                if (stripos($rawInner, '<a ') !== false && preg_match('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>~is', $rawInner, $am)) {
                    $href = html_entity_decode(trim($am[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $name = gncSeoCleanText($am[3], 90);
                    if ($name === '' && ($href === '/' || $href === '/index.php')) $name = 'Home';
                    if ($name === '') continue;
                    $items[] = [
                        '@type'    => 'ListItem',
                        'position' => $pos++,
                        'name'     => $name,
                        'item'     => gncSeoAbsoluteUrl(gncBrowserUrl($href)),
                    ];
                    continue;
                }
                $name = gncSeoCleanText($rawInner, 90);
                if ($name === '' || preg_match('~^[/›»>•·\-–—]+$~u', $name)) continue;
                $items[] = [
                    '@type'    => 'ListItem',
                    'position' => $pos++,
                    'name'     => $name,
                ];
            }
        }
    }
    return count($items) >= 2 ? $items : [];
}

function gncSeoExtractFaqItems(string $html): array {
    $items = [];
    // Primary GNCI FAQ structure: <details class="faq-item"><summary>...</summary><div class="faq-answer">...</div></details>
    if (preg_match_all('~<details\b[^>]*class\s*=\s*(["\'])[^"\']*faq-item[^"\']*\1[^>]*>.*?<summary\b[^>]*>(.*?)</summary\s*>.*?<div\b[^>]*class\s*=\s*(["\'])[^"\']*faq-answer[^"\']*\3[^>]*>(.*?)</div\s*>~is', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $q = gncSeoCleanText($m[2], 240);
            $a = gncSeoCleanText($m[4], 600);
            if ($q !== '' && $a !== '') {
                $items[] = [
                    '@type'          => 'Question',
                    'name'           => $q,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a],
                ];
            }
            if (count($items) >= 30) break;
        }
    }
    // Fallback for Bootstrap accordion items
    if (empty($items) && preg_match_all('~class\s*=\s*(["\'])[^"\']*accordion-item[^"\']*\1.*?(?:accordion-button|faq-question)[^>]*>(.*?)</(?:button|h[2-6]|div)\s*>.*?(?:accordion-body|faq-answer)[^>]*>(.*?)</div>~is', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $q = gncSeoCleanText($m[2], 240);
            $a = gncSeoCleanText($m[3], 600);
            if ($q !== '' && $a !== '') {
                $items[] = [
                    '@type'          => 'Question',
                    'name'           => $q,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a],
                ];
            }
            if (count($items) >= 30) break;
        }
    }
    return count($items) >= 2 ? $items : [];
}

function gncSeoOrganizationSchema(): array {
    $origin = gncSeoOrigin();
    $address = 'Rep. Eligio Lagman St, Sta. Filomena Rd, Guagua, Pampanga';
    $phone = '';
    $email = 'info@gnc.edu.ph';
    $sameAs = [];
    try {
        if (function_exists('getDB')) {
            $rows = getDB()->query(
                "SELECT ps.section_key, ps.content
                 FROM page_sections ps
                 JOIN pages p ON p.page_id = ps.page_id
                 WHERE p.slug = 'contact-us' AND ps.status = 'published'
                   AND ps.section_key IN ('contact_address','contact_phone','contact_email','contact_facebook','contact_instagram','contact_linkedin','contact_tiktok')"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $val = gncSeoCleanText((string)$row['content'], 260);
                if ($val === '') continue;
                switch ($row['section_key']) {
                    case 'contact_address': $address = $val; break;
                    case 'contact_phone':   $phone = $val; break;
                    case 'contact_email':
                        if (filter_var($val, FILTER_VALIDATE_EMAIL)) $email = $val;
                        break;
                    default:
                        if (preg_match('~^https?://~i', $val)) $sameAs[] = $val;
                        break;
                }
            }
        }
    } catch (Throwable $ignored) {}

    $org = [
        '@type'         => 'CollegeOrUniversity',
        '@id'           => $origin . '/#organization',
        'name'          => 'Guagua National Colleges, Inc.',
        'alternateName' => ['GNCI', 'GNC', 'Guagua National Colleges'],
        'url'           => $origin . '/',
        'logo'          => gncSeoDefaultImage(),
        'image'         => gncSeoDefaultImage(),
        'foundingDate'  => '1918',
        'slogan'        => 'Fides, Scientia et. Patria',
        'description'   => gncSeoDefaultDescription(),
        'email'         => $email,
        'address'       => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => $address,
            'addressLocality' => 'Guagua',
            'addressRegion'   => 'Pampanga',
            'addressCountry'  => 'PH',
        ],
    ];
    if ($phone !== '') $org['telephone'] = $phone;
    if (!empty($sameAs)) $org['sameAs'] = array_values(array_unique($sameAs));
    return $org;
}

function gncSeoHtml(string $html, string $legacyPath): string {
    if (stripos($html, '</head>') === false) return $html;
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return $html;

    $cleanPath = gncBrowserUrl($legacyPath);
    $cleanPathOnly = rawurldecode((string)parse_url($cleanPath, PHP_URL_PATH));
    $cleanPathOnly = rtrim($cleanPathOnly, '/') ?: '/';

    $isAdminArea = str_starts_with($legacyPath, '/admin/')
        || str_starts_with($cleanPathOnly, '/admin/')
        || $cleanPathOnly === '/verify-login'
        || (function_exists('gncAdminRequestOrigin') && gncAdminRequestOrigin() !== null);
    $isUtility = in_array($cleanPathOnly, ['/coming-soon', '/coming-soon.php', '/offline.html'], true)
        || str_starts_with($cleanPathOnly, '/errors/');
    $isPreview = isset($_GET['ce_preview']) || ($_GET['embed'] ?? '') === '1' || isset($_GET['preview']);
    $isErrorStatus = http_response_code() >= 400;

    // 1. Non-indexable areas: admin, previews, coming-soon, offline, error pages
    if ($isAdminArea || $isUtility || $isPreview || $isErrorStatus) {
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }
        if (!preg_match('~<meta\b[^>]*name\s*=\s*(["\'])robots\1~i', $html)) {
            $html = (string)preg_replace('~</head\s*>~i', '<meta name="robots" content="noindex, nofollow"></head>', $html, 1);
        }
        return $html;
    }

    // 2. Determine canonical URL (keep essential content query params, strip tracking/noise)
    $canonicalPath = $cleanPathOnly;
    if (in_array($cleanPathOnly, ['/news-article', '/announcement-article', '/organization'], true)) {
        $slug = trim((string)($_GET['slug'] ?? ''));
        $id   = (int)($_GET['id'] ?? 0);
        if ($slug !== '') $canonicalPath .= '?slug=' . rawurlencode($slug);
        elseif ($id > 0)  $canonicalPath .= '?id=' . $id;
    } elseif ($cleanPathOnly === '/event') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id > 0) $canonicalPath .= '?id=' . $id;
    }
    $canonicalUrl = gncSeoOrigin() . ($canonicalPath === '/' ? '/' : $canonicalPath);

    // 3. Inspect existing <head> metadata
    $headHtml = '';
    if (preg_match('~<head\b[^>]*>(.*?)</head\s*>~is', $html, $headMatch)) {
        $headHtml = $headMatch[1];
    }
    if (preg_match('~<meta\b[^>]*name\s*=\s*(["\'])robots\1[^>]*content\s*=\s*(["\'])[^"\']*noindex[^"\']*\2~i', $headHtml)) {
        return $html;
    }

    $title = 'Guagua National Colleges, Inc.';
    if (preg_match('~<title\b[^>]*>(.*?)</title\s*>~is', $headHtml, $titleMatch)) {
        $rawTitle = gncSeoCleanText($titleMatch[1], 120);
        if ($rawTitle !== '') {
            if ($cleanPathOnly === '/' && strcasecmp($rawTitle, 'Guagua National Colleges') === 0) {
                $title = 'Guagua National Colleges, Inc. (GNCI) | Guagua, Pampanga';
                $html = (string)preg_replace('~<title\b[^>]*>.*?</title\s*>~is', '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>', $html, 1);
            } elseif (!preg_match('~\b(?:Guagua National Colleges|GNCI|GNC)\b~i', $rawTitle)) {
                $title = $rawTitle . ' | Guagua National Colleges';
                $html = (string)preg_replace('~<title\b[^>]*>.*?</title\s*>~is', '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>', $html, 1);
            } else {
                $title = $rawTitle;
            }
        }
    }

    $hasDescription = false;
    $description = '';
    if (preg_match('~<meta\b[^>]*name\s*=\s*(["\'])description\1[^>]*content\s*=\s*(["\'])(.*?)\2~is', $headHtml, $descMatch)
        || preg_match('~<meta\b[^>]*content\s*=\s*(["\'])(.*?)\1[^>]*name\s*=\s*(["\'])description\3~is', $headHtml, $descMatch)) {
        $existingDesc = gncSeoCleanText($descMatch[3] ?? $descMatch[2] ?? '', 170);
        if ($existingDesc !== '') {
            $hasDescription = true;
            $description = $existingDesc;
        }
    }
    if ($description === '') {
        $routeDescriptions = gncSeoRouteDescriptions();
        $description = $routeDescriptions[$cleanPathOnly]
            ?? gncSeoExtractFirstParagraph($html)
            ?: gncSeoDefaultDescription();
    }

    $ogImage = '';
    if (preg_match('~<meta\b[^>]*property\s*=\s*(["\'])og:image\1[^>]*content\s*=\s*(["\'])(.*?)\2~is', $headHtml, $imgMatch)) {
        $ogImage = trim(html_entity_decode($imgMatch[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if ($ogImage === '') {
        $ogImage = gncSeoExtractFirstImage($html) ?: gncSeoDefaultImage();
    }

    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hasMeta = static fn(string $attr, string $name) => (bool)preg_match('~<meta\b[^>]*\b' . preg_quote($attr, '~') . '\s*=\s*(["\'])' . preg_quote($name, '~') . '\1~i', $headHtml);

    $tags = [];
    if (!$hasDescription) {
        $tags[] = '<meta name="description" content="' . $e($description) . '">';
    }
    if (!$hasMeta('name', 'robots')) {
        $tags[] = '<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">';
    }
    if (!preg_match('~<link\b[^>]*rel\s*=\s*(["\'])canonical\1~i', $headHtml)) {
        $tags[] = '<link rel="canonical" href="' . $e($canonicalUrl) . '">';
    }

    // Open Graph tags (fill in any not already provided by the page)
    if (!$hasMeta('property', 'og:site_name'))   $tags[] = '<meta property="og:site_name" content="Guagua National Colleges, Inc.">';
    if (!$hasMeta('property', 'og:locale'))      $tags[] = '<meta property="og:locale" content="en_PH">';
    if (!$hasMeta('property', 'og:type'))        $tags[] = '<meta property="og:type" content="' . (in_array($cleanPathOnly, ['/news-article', '/announcement-article'], true) ? 'article' : 'website') . '">';
    if (!$hasMeta('property', 'og:title'))       $tags[] = '<meta property="og:title" content="' . $e($title) . '">';
    if (!$hasMeta('property', 'og:description')) $tags[] = '<meta property="og:description" content="' . $e($description) . '">';
    if (!$hasMeta('property', 'og:url'))         $tags[] = '<meta property="og:url" content="' . $e($canonicalUrl) . '">';
    if (!$hasMeta('property', 'og:image')) {
        $tags[] = '<meta property="og:image" content="' . $e($ogImage) . '">';
        $tags[] = '<meta property="og:image:alt" content="' . $e($title) . '">';
    }

    // Twitter / X Card tags
    if (!$hasMeta('name', 'twitter:card'))        $tags[] = '<meta name="twitter:card" content="summary_large_image">';
    if (!$hasMeta('name', 'twitter:title'))       $tags[] = '<meta name="twitter:title" content="' . $e($title) . '">';
    if (!$hasMeta('name', 'twitter:description')) $tags[] = '<meta name="twitter:description" content="' . $e($description) . '">';
    if (!$hasMeta('name', 'twitter:image'))       $tags[] = '<meta name="twitter:image" content="' . $e($ogImage) . '">';

    // 4. Structured Data (JSON-LD)
    if (stripos($headHtml, 'application/ld+json') === false && stripos($html, 'application/ld+json') === false) {
        $graph = [];
        if ($cleanPathOnly === '/') {
            $graph[] = gncSeoOrganizationSchema();
            $graph[] = [
                '@type'         => 'WebSite',
                '@id'           => gncSeoOrigin() . '/#website',
                'name'          => 'Guagua National Colleges, Inc.',
                'alternateName' => 'GNCILink',
                'url'           => gncSeoOrigin() . '/',
                'publisher'     => ['@id' => gncSeoOrigin() . '/#organization'],
            ];
        } elseif (in_array($cleanPathOnly, ['/news-article', '/announcement-article'], true)) {
            $graph[] = [
                '@type'            => 'NewsArticle',
                'headline'         => $title,
                'description'      => $description,
                'image'            => [$ogImage],
                'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonicalUrl],
                'publisher'        => [
                    '@type' => 'CollegeOrUniversity',
                    'name'  => 'Guagua National Colleges, Inc.',
                    'logo'  => ['@type' => 'ImageObject', 'url' => gncSeoDefaultImage()],
                ],
            ];
        }

        $crumbs = gncSeoExtractBreadcrumbs($html);
        if (!empty($crumbs)) {
            $graph[] = [
                '@type'           => 'BreadcrumbList',
                'itemListElement' => $crumbs,
            ];
        }

        if ($cleanPathOnly === '/faq') {
            $faqItems = gncSeoExtractFaqItems($html);
            if (!empty($faqItems)) {
                $graph[] = [
                    '@type'      => 'FAQPage',
                    'mainEntity' => $faqItems,
                ];
            }
        }

        if (!empty($graph)) {
            $ldPayload = count($graph) === 1
                ? array_merge(['@context' => 'https://schema.org'], $graph[0])
                : ['@context' => 'https://schema.org', '@graph' => $graph];
            $json = json_encode($ldPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
            if ($json !== false) {
                $tags[] = '<script type="application/ld+json">' . $json . '</script>';
            }
        }
    }

    if (empty($tags)) return $html;
    return (string)preg_replace('~</head\s*>~i', implode("\n    ", $tags) . "\n</head>", $html, 1);
}
