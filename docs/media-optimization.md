# Centralized media uploads — implementation and deployment report

## Behavior

New raster uploads use `includes/image-upload.php` for preparation and
`includes/media-upload.php` for validated storage and WebP encoding. GD with
WebP support is preferred; Imagick WebP is the fallback. Capability checks run
in the actual PHP process. There is no FFmpeg, FFprobe, worker or new package.

Static PNG/JPG/JPEG become WebP. Alpha and displayed EXIF orientation are
preserved. Existing WebP is decoded/validated and stored without re-encoding.
GIF and animated PNG retain their formats; animations are never flattened for
WebP conversion. The existing sanitized SVG and PDF paths remain in place.
Images retain dimensions unless their size exceeds the existing 5 MiB saved
image limit. Oversized static originals use the existing size optimizer first;
oversized WebP is refused rather than recompressed. The existing avatar crop
to at most 256 pixels is intentional and now uses the shared WebP encoder.
Legacy JPEG avatars remain readable.

Quality is 85 for home/program/department banners and personnel portraits,
80 for news, announcements and other images. Encoder failure or missing WebP
support retains the validated source format. Without any usable decoder,
uploads fail with an actionable error: headers alone cannot establish that
compressed image pixels are valid. Images exceeding the decode memory budget
are rejected before allocation. `MEDIA_IMAGE_MAX_PIXELS` defaults to 40 million.

The exact bytes **received by PHP** are retained before server optimization.
The existing browser optimizer may already have reduced a large local file
before upload. Successful image storage saves a verified SHA-256 original under
`config/image-originals/uploads/`. `manifest.jsonl` maps public storage paths to
original filenames, stored hashes and before/after byte sizes. Backups are
private under the existing Apache config-directory denial and ignored by Git.
Request-local backup copies are removed at shutdown. Originals survive failed
publication and database rollback. Retention is deliberate: total disk use can
increase during this initial deployment despite smaller delivered images.
No cleanup job or bulk rewrite of existing media has been run or introduced.

## Video uploads and delivery

`includes/video-upload.php` checks the actual MP4 box structure, brands, track
sample descriptions, H.264 configuration, optional MPEG-4 audio configuration,
sample sizes, chunk offsets, payload bounds and movie duration. Fileinfo adds
another MIME check when available. The browser MIME is never trusted. New
uploads must have an `.mp4` filename, H.264 video and optional AAC audio. New
MOV/AVI/WebM uploads are refused; existing files and database references remain
readable. Uploaded videos are stored byte-for-byte under random filenames.

Defaults, configurable through the existing environment loader:

| Setting | Default |
| --- | ---: |
| `MEDIA_VIDEO_MAX_BYTES` | 52428800 (50 MiB) |
| `MEDIA_VIDEO_MAX_SECONDS` | 600 |
| `MEDIA_IMAGE_MAX_PIXELS` | 40000000 |

PHP `upload_max_filesize` and `post_max_size` can impose lower request limits.
The editor retains its existing 50 MiB client ceiling. Duration checks use
container metadata; this is **not** full decoding, malware scanning, or proof
that every compressed frame/audio sample is intact. Fragmented MP4s, unsupported
tracks/codecs, very large metadata and unusual container structures are refused
with an export-as-H.264-MP4 message. Export conventional MP4 with web/fast-start
enabled in the source video editor. The server does not re-encode, move MP4
metadata, or extract thumbnails.

Home and program videos use `preload="none"`, deferred `data-src`, muted inline
HTML5 playback and a keyboard-accessible manual control. The homepage and its
Content Editor preview load and play each video when its slide becomes active.
The control stays hidden during autoplay. Reduced motion and browser autoplay
restrictions leave playback available through Play. Program videos load after
Play. Existing responsive aspect/crop styling remains. Hidden
slides and background tabs pause playback. Static Apache delivery retains range
request support; no PHP streaming endpoint is introduced.

Homepage **Thumbnail** uses the existing slide mobile-image slot for video
slides, through the same private draft/publication workflow. Existing
`poster_path` values remain a rendering fallback. Program video thumbnails use
the existing `program_items.image_media_id` alongside the video `image_path`;
the editor's Upload thumbnail action is staged in its existing snapshot and
published through the same endpoint. Both thumbnail paths use the shared WebP
utility. No database migration or role/approval change is required.

## Coverage and changed files

The shared upload calls cover News, Announcements, all Administration personnel
sections (Administration, Heads of Student Services, Trustees, Corporate
Officers and Board of Administration), department logos/banners/deans, homepage
president/images/slides/mobile images, program cards/banners/images, facilities,
uniforms, history/campus content, enrollment/payment illustrations, community
activities, student achievements and personal avatars. Events currently has
no independent file upload to convert. Other page managers delegate to the same
department upload utility. Private approval uploads validate bytes when staged;
encoding occurs through the existing authorized publication path.

Created:

- `includes/media-upload.php`, `includes/video-upload.php`
- `components/video-delivery.php`, `assets/js/video-delivery.js`
- `scripts/check-media.php`
- `tests/media-optimization-test.php`, `tests/media-fallback-test.php`
- `tests/media-upload-http-test.php`, `tests/media-upload-http-router.php`
- `tests/media-delivery-browser-test.cjs`
- `tests/media-archive-permissions-test.php`
- This report

Modified:

- `includes/image-upload.php`, `includes/profile-picture.php`
- `includes/community-activities.php`, `includes/student-achievements.php`
- `includes/content-submissions.php`
- `admin/admin-functions.php`
- `admin/action/payment-guide-handler.php`, `admin/action/program-page-handler.php`
- `components/program-page-public.php`
- `assets/js/content-edit.js`, `assets/js/index.js`
- `index.php`, `pages/academics/college/program.php`
- `tests/profile-picture-test.php`, `tests/home-slides-browser-test.cjs`
- `architecture.md`, `docs/image-optimization.md`, `docs/hosted-image-uploads.md`

## Observed environment and verification

Local Docker: PHP 8.2.31; GD and `imagewebp()` available with WebP support;
Imagick available with WebP support; Fileinfo available. Effective limits:
64M upload, 256M POST, 512M memory, CLI execution time unlimited. Available
local storage at inspection was about 50.9 GB. These findings **do not establish
TigerNet capabilities**. The Windows PHP executable has optional extensions
disabled by default; explicitly loading its GD/EXIF DLLs also exercised GD-only
conversion without Imagick or Fileinfo.

Tests exercised:

- Image conversion: opaque/transparent PNG, JPEG, indexed PNG, tiny and large
  dimensions, EXIF rotation, unchanged existing WebP, truncated PNG/JPEG,
  non-images and pixel limits; original hashes and alpha verified.
- GD-only conversion, Imagick encoding with `imagewebp` disabled, missing WebP
  encoder fallback, and missing-decoder rejection.
- Real multipart PNG/WebP and malicious-file uploads through all 18 shared
  storage paths, with media-library type/size/path and crop metadata assertions.
  Avatar conversion and program thumbnail persistence preserve the video URL.
  Tests use temporary tables and a disposable local poster schema.
- Existing published MP4 validation, audio/no-audio track variants, size and
  duration limits, misleading extensions, invalid/truncated video and unchanged
  source hashes. Audio-free tests use a disposable copy with its audio track
  disabled; they do not alter the published file.
- Existing Administration HTTP integration, homepage publication/approval
  boundary checks and profile role restrictions. The homepage editor browser
  regression also passed for Super Admin and Content Editor, including image/video
  draft restoration and approval review. Its setup now acquires/releases the
  required editing reservation and explicitly resumes its mocked private draft.
- Headless Chrome at 1440, 768 and 390 pixels: zero initial video requests,
  accessible Play control and actual playback of the existing MP4. The first
  browser run exposed a chatbot overlap; relocating the control fixed it.
  Anonymous upload endpoints and direct original-archive access were refused.

Final suite results: 37 media validation/conversion checks, 125 multipart
integration checks, 28 Administration HTTP checks, 49 homepage workflow checks,
18 profile checks and 15 existing optimizer checks passed. PHP syntax checks,
JavaScript syntax checks and `git diff --check` passed. The fallback and browser
checks above passed separately; no production records were used as write targets.

Example measured synthetic fixtures (1600 × 900, quality 80):

| Source | Input bytes | WebP bytes |
| --- | ---: | ---: |
| JPEG gradient | 78853 | 11270 |
| Opaque PNG gradient | 7746 | 11222 |
| Transparent PNG gradient | 7747 | 10952 |

JPEG saved about 86%. Tiny/compressible PNGs can grow when converted; WebP is
not a guarantee of fewer bytes for every image. No subjective photographic
quality study, physical iOS/Safari playback test or TigerNet upload test has
been performed. Browser viewport emulation is not physical-device coverage.

## Deploy and rollback

Deploy the changed application files together. Preserve `.env`, uploaded media,
and `config/image-originals` in deployment. Ensure PHP can write uploads and
the private original archive, with enough disk quota for retained originals.
The existing `.htaccess` protections must remain enabled. No migration, binary
installation, production database operation or media batch conversion is needed.

Run storage checks as the **web PHP account**, not root. Local Docker uses
`www-data`; the original archive was initially created by root with mode 0700,
which prevented actual Apache uploads even though root-run CLI tests passed.
Its local ownership has been corrected without making originals public. For
this Docker setup, if the same issue recurs after root-run maintenance:

```sh
docker compose exec -T web chown -R www-data:www-data /var/www/html/config/image-originals
docker compose exec -T --user www-data web php tests/media-archive-permissions-test.php
```

The permission test creates and removes only its own generated image backup and
checks append access to the manifest. On cPanel use the site's actual PHP account;
do not assume its username is `www-data` or make the private folder world-writable.
The environment diagnostic now includes `original_image_storage_writable`.

On TigerNet run `php scripts/check-media.php`, or sign in with existing Content
Editor permissions and GET
`/admin/action/page-content-handler.php?action=upload_environment` to inspect
the **web runtime**. It reports GD/WebP/Imagick support, PHP limits and free space
without secrets or internal paths. cPanel CLI and web PHP configurations may
differ. Then test one image, one portrait, one video and both thumbnail flows
with the host's effective limits. This production check remains outstanding.

Code rollback does not require rewriting database media paths: the prior site
already reads WebP. Keep the new avatar reader if rolling back other files,
because new avatars can be WebP in the existing settings field. Keep program
poster-aware rendering or roll back only the new poster associations, otherwise
the prior reader would display the thumbnail as the main media. Retain private
originals and their manifest for recovery; do not run the legacy in-place batch
optimizer as part of this rollout.
