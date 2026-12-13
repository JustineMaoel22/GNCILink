## [1.2.1] - 12-13-2026

### Added
- Added a dedicated **Portals** section in the site footer (`components/footer.php`) grouping Student Portal, Office of Student Affairs Portal, GNCI Library, and GNCI Clinic separately from Student Resources.

### Changed
- Updated the homepage `<title>` to `Guagua National Colleges, Inc.` and removed redundant site-name suffixes (`| Guagua National Colleges`, `— Guagua National Colleges`, `| GNCILink`) from `includes/seo.php` and public page templates (`news-article.php`, `announcement-article.php`, `event.php`, `coming-soon.php`, `offline.html`, `components/legal-page.php`, `pages/admission/online-payment-guide.php`, `pages/admission/scholarship.php`).
- Updated portal URLs in the navbar and footer: pointed GNCI Clinic (`components/navbar.php`, `components/footer.php`) to `https://clinic.gncipampanga.com/` and Office of Student Affairs Portal (`components/footer.php`) to `https://osagnc.com/`.
- Updated the homepage Facebook Graph API endpoint version in `index.php` from `v19.0` to `v26.0`.
- Updated the **Parking 2** route path in `campus_navigator.html`.

### Removed
- Removed the visitor site-disclaimer modal (`components/site-disclaimer.php`, `assets/css/site-disclaimer.css`, `assets/js/site-disclaimer.js`) and its navbar include (`components/navbar.php`), and updated `tests/visitor-news-search-browser-test.cjs` to assert it is no longer rendered.

### Bug Fixes
- Fixed on-demand hero slideshow video playback (`assets/js/video-delivery.js`, `index.php`) by pausing/resuming videos based on viewport visibility (`IntersectionObserver`), enforcing muted autoplay, preventing concurrent play/pause race conditions, and letting `video-delivery.js` manage `data-on-demand` video elements without interference from the homepage slideshow helper.
- Preserved circular styling for `.gh-backtop` in `assets/css/public-corners.css`.

