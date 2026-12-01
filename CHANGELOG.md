## [1.1.0] - 12-1-2026

### Added
- Added a dedicated stylesheet (`assets/css/admin-events.css`) for the Events & Calendar admin page, cache-busted via `filemtime()`.
- Added semantic `data-stat-type` attributes to Admin Dashboard KPI stat cards for color-coded visual accents.
- Added expanded homepage Christmas decorations (hero twinkling string lights, swaying Filipino Parol star lanterns, hanging jewel baubles, wrapped gift boxes beside the Christmas trees, a Season's Greetings holiday ribbon banner, holly accents on the pinned showcase and President's portrait card, festive program frames, and twinkling footer lights), active December 1–31 and excluded from Content Editor previews.

### Changed
- Redesigned the Admin Panel navigation shell, including the evergreen sidebar (layered brand header, refined group labels, gold active pills, and styled notification badges) and frosted topbar/navbar (breadcrumb hierarchy, bordered action tiles, notifications dropdown, and profile pill menu).
- Upgraded the Admin Dashboard with an executive evergreen-and-gold header banner, color-coded KPI stat cards, refined quick-action tiles, and cleaner recent activity/pending review panels.
- Redesigned the Announcements, News, and Facebook Posts admin pages with consistent executive headers, pinned-slot summary cards, upgraded filter toolbars, hover-accented tables, and responsive mobile cards.
- Redesigned the Events & Calendar admin page and the Import Calendar of Activities modal (header stepper, callouts, dropzone, and form controls).
- Redesigned the Approvals / My Submissions queue, Users management page, Activity Logs view, Help / User Guide, and Settings pages to follow a unified GNCI Evergreen & Gold design system while preserving all existing permissions, forms, font-size scaling (`data-admin-font-size`), and reduced-motion accessibility.
- Updated the homepage hero slideshow so video slides play to completion (`ended`) before advancing to the next slide, with a 10-second fallback timer if autoplay is unavailable or reduced motion is enabled.
- Removed the overlay Play/Pause background video button (`.media-play-control`) from hero video slides while keeping on-demand loading and active-slide autoplay intact.
- Upgraded the Cian AI Assistant chatbot UI (`chatbot/chatbot.css`) with an evergreen-and-gold header, framed privacy consent card, full-width primary CTA, refined message bubbles, gold-accented suggestion chips, and status allowance bar while preserving all chat functionality.

### Bug Fixes
- Fixed the Calendar Name input (`#calendarImportName`) in the Import Calendar modal not displaying typed text cleanly by adding explicit `type="text"`, correcting disabled/text/caret styling rules, and synchronizing series-name field state on load.
- Fixed a Bootstrap 5 table cell `box-shadow` transition conflict on Activity Logs row hover that caused a green flash in the first column.
- Fixed portrait framing (`object-position: center top`) on the Developers Corner team cards so taller portraits are no longer cropped at the top of the head.
