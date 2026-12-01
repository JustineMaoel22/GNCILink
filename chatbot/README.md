# GNCILink AI Assistant (Cian Chatbot)

Floating chat widget + PHP endpoint that answers from the live GNCILink MySQL database (RAG) using **GroqCloud**'s OpenAI-compatible Chat Completions API.

For local Docker diagnostics that call GroqCloud, run PHP as the web-server user:
`docker compose exec -T --user www-data web php chatbot/tests/cli_test.php --live`.
Running provider calls as root can create rate-limit counters the web process
cannot update, which can appear as a busy response. Preserve counter contents
when correcting ownership; do not reset or loosen limits to work around it.

## Install & Configuration (cPanel / Local)

1. Upload the `chatbot/` folder to the project root (next to `config/`, `index.php`).
2. Configure your GroqCloud API key in **`config/secrets.php`** (recommended on cPanel) or **`.env`** (loaded by `config/config.php`):

   In `.env`:
   ```ini
   GROQ_API_KEY=gsk_your_groqcloud_api_key_here
   GROQ_MODEL=openai/gpt-oss-120b
   GROQ_FALLBACK_MODELS=llama-3.3-70b-versatile,openai/gpt-oss-20b,llama-3.1-8b-instant
   GROQ_API_URL=https://api.groq.com/openai/v1/chat/completions
   # Optional tuning:
   # GROQ_TIMEOUT=20
   # GROQ_MAX_TOKENS=1024
   # GNCBOT_CACHE_TTL=21600    (FAQ response cache TTL in seconds; 0 disables cache)
   # GNCBOT_IP_LIMIT=20        (requests per IP per 10 min)
   # GNCBOT_DAILY_LIMIT=1000   (requests per day, whole site)
   ```

   Or in `config/secrets.php` on cPanel (overrides `.env`, ignored by Git):
   ```php
   'GROQ_API_KEY' => 'gsk_your_groqcloud_api_key_here',
   'GROQ_MODEL'   => 'openai/gpt-oss-120b',
   'GROQ_API_URL' => 'https://api.groq.com/openai/v1/chat/completions',
   ```

   Note: `PHOTO_CHECK_API_KEY` (Google Gemini) is separate and used only for admin staff portrait validation.

3. Ensure the footer includes the widget (already present in `components/footer.php`):
   ```php
   <?php include_once __DIR__ . '/../chatbot/widget.php'; ?>
   ```

## IMPORTANT: make sure `.env` and `config/secrets.php` are not downloadable
`config/config.php` reads `../.env` and `config/secrets.php`.
Verify that `https://your-site/.env` and `https://your-site/config/secrets.php` return HTTP 403/404 and never print text.

## Response Caching & Quota Optimization
- Standalone (first-turn, no-history) questions are cached in server temp files (`chatbot/inc/cache.php`) using a SHA-256 key that includes the normalized question, page scope, model, system prompt, and the live retrieved GNCI database context.
- Whenever GNCI content (programs, announcements, events, offices, tuition PDFs, etc.) is updated in MySQL, the retrieved context hash changes and affected cached answers invalidate automatically.
- Multi-turn conversations are never cached, so concurrent visitors never share private conversation histories.
- Server-side rate limiting (`GNCBOT_IP_LIMIT`, `GNCBOT_DAILY_LIMIT`, `includes/request-protection.php`) and a 3-second duplicate-submission guard protect GroqCloud free-tier quotas.

## Program / department pages
On a program page set, before the footer include: `<?php $chatbotProgram = 'BSIT'; $chatbotDept = 'cba'; ?>`
(otherwise `?program=CODE` in the URL is used). The assistant then treats "What events are coming up?" as being about that program.

## Tests
- `php chatbot/tests/model_config_test.php` — validates Groq model and HTTPS URL configuration (no network/DB).
- `php chatbot/tests/groq_test.php` — tests GroqCloud HTTP 200/400/401/429/503/empty/malformed handling, FAQ cache + invalidation, duplicate guard, and reply sanitizer using a local mock server.
- `php chatbot/tests/allowance_test.php` — checks rolling per-IP allowance reporting and expiry without AI calls.
- `php chatbot/tests/program_catalog_test.php` — checks department/program catalog retrieval without DB/AI calls.
- `php chatbot/tests/tuition_test.php` — checks published tuition PDF lookup, pure-PHP text extraction, safe paths, and citations.
- `php chatbot/tests/developers_test.php` — checks Developers Corner retrieval and off-topic filtering.
- `php chatbot/tests/cli_test.php` — prints the exact GNCILink data sent to GroqCloud for 10 test questions (free).
- `php chatbot/tests/cli_test.php --live "What programs does GNC offer?"` — calls GroqCloud live with `GROQ_API_KEY`.
- `php chatbot/tests/list_models.php` — lists available GroqCloud models for your `GROQ_API_KEY`.

## Troubleshooting ("having trouble responding")
Look for `[gncbot]` lines in the PHP error log:
- `Groq API key is not configured` — set `GROQ_API_KEY` in `config/secrets.php` or `.env`.
- `groq http 401` — invalid or revoked `GROQ_API_KEY`.
- `groq http 400` — unsupported model or invalid request; run `php chatbot/tests/list_models.php` to verify `GROQ_MODEL`.
- `groq http 429` — GroqCloud rate limit or quota reached.
- `groq curl error #28` — provider request timed out.
