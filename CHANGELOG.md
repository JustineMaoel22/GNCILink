## [1.0.0] - 12-1-2026

### Added
- Added view-only presence and tab-bound editing reservations to the Content Editor, with guarded saves and clearer recovery when another editor holds the page.
- Added private draft saving and reopening for the Mirror and Content Editor News and Announcements workflows, including draft filters, dashboard summaries, and explicit submission for approval.
- Added configurable GroqCloud chatbot support with fallback models, cached standalone answers keyed to live GNCI content, and improved tuition PDF retrieval, citations, and quota protections.
- Added shared media delivery for optimized WebP image uploads while retaining verified originals, strict H.264/AAC MP4 validation, video poster support, and on-demand video loading.
- Added holiday decorations to the public homepage, limited to the live page and excluded from editor previews.
- Added an announcement thumbnail fallback and a colors-only department manager view.

### Changed
- Reorganized the visual editor toolbar into navigation, preview, workspace, collaboration, history, and settings groups, with clearer accessible labels and responsive styling.
- Standardized square corners across public site surfaces and refined spacing and image placeholders on several public pages.
- Updated the campus navigator's homepage presentation and corrected the Office of Student Affairs portal link.
- Updated shared image and profile-picture handling to use the media pipeline and support compact WebP avatars.
- Restricted newly uploaded hero and program banner videos to validated MP4 files and deferred loading until needed.

### Bug Fixes
- Fixed category filtering and draft/list behavior across News, Announcements, and Facebook posts, including secondary-category matches without duplicate results.
- Fixed editor draft and reservation edge cases, including restored drafts, page identity checks, stale saves, and dashboard links for drafts and pending review.
- Fixed image upload and replacement handling, including profile pictures, unsupported image selections, and preserving previously chosen files after cancelled or invalid replacements.
- Fixed chatbot retrieval and configuration handling for published tuition schedules, provider errors, and cached answers after content changes.
- Fixed public video slides and campus map presentation across the homepage and program pages.

