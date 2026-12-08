## [1.2.0] - 12-9-2026

### Added
- Added Facebook Page feed protection helpers (`includes/facebook-feed-guard.php`) with configurable caching (`FB_FEED_CACHE_TTL`, default 30 minutes), a live-fetch toggle (`FB_FEED_ENABLED=false` for cache-only local development), credential validation before spending API quota, and file-backed backoff for Meta errors and empty feeds.

### Changed
- Tightened homepage Facebook Page post fetch limits in `index.php`: increased the database cache TTL from 10 to 30 minutes, raised the refresh cooldown from 2 to 10 minutes, reduced feed quotas to 4 calls/hour and 48/day (and image downloads to 24/hour and 180/day), aligned `fb_api_call_log` to 4 calls/hour, and skipped live Graph API fetches during Content Editor previews and homepage calendar AJAX requests.
- Hardened the Facebook Graph API fetch request to validate HTTP status codes, disallow redirects/non-HTTPS protocols, and back off 1 hour on auth/permission errors (`401`/`403`, Meta codes `10`/`190`/`200`), 30 minutes (or `Retry-After`) on rate-limit errors (`429`, Meta codes `4`/`17`/`32`/`613`), and 15 minutes on network/provider errors.

### Bug Fixes
- Fixed the homepage Facebook post cache freshness check comparing MySQL `NOW()` against PHP `time()`, which could cause constant cache misses across differing PHP/MySQL timezones; freshness now computes elapsed seconds inside MySQL via `TIMESTAMPDIFF`.
- Fixed missing `FB_PAGE_ID` / `FB_ACCESS_TOKEN` environment entries in `config/config.php` raising undefined-index warnings by falling back cleanly via `env()`.
- Fixed file-backed request and chatbot rate limiters (`includes/request-protection.php`, `chatbot/inc/ratelimit.php`) staying locked with oversized `Retry-After` values (clamped to `86400s` in the browser) after a backward system clock change.

