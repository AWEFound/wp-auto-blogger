# WP Auto-Blogger — SEO / AISEO Optimizer, Scheduler & Indexer

A Streamlit app that turns rough notes into a search-ready WordPress post:

**Paste notes → AI SEO/GEO optimisation (Claude Sonnet 4.5 / GPT-4o) → WordPress REST API (publish / schedule / draft, Yoast meta) → smart indexing (Google + IndexNow, live posts only).**

## Files

| File | What it does |
|---|---|
| `app.py` | Streamlit dashboard: text area, Publish Mode (Publish / Schedule / Draft), live status log, results |
| `seo_engine.py` | LLM client (Anthropic or OpenAI), strict-JSON prompt, length/format validation, FAQ JSON-LD |
| `wp_publisher.py` | WordPress REST API: site info, existing posts/sitemap for internal links, `POST /wp/v2/posts` with `publish` / `future` / `draft`, Yoast `meta` |
| `indexer.py` | Google Indexing API (`URL_UPDATED`) + IndexNow; skipped for scheduled/draft posts |
| `wp-yoast-rest-snippet.php` | WordPress snippet: exposes Yoast meta to REST + pings both indexers on `publish_future_post` |
| `requirements.txt` / `.env.example` | Dependencies / config template |

## Quick start

```bash
cd wp-auto-blogger
python3 -m venv .venv && source .venv/bin/activate
pip install -r requirements.txt

cp .env.example .env   # then fill in your real values
streamlit run app.py   # opens http://localhost:8501
```

## Two ways to use it live

This project now ships **both** versions — see [`DEPLOY.md`](DEPLOY.md) for the full steps.

**1. Hosted Streamlit app** — the Python app in this folder, deployed to
Streamlit Community Cloud (free), Railway, Render (`render.yaml` and
`Dockerfile` included), or a VPS. It talks to WordPress over the REST API.
Install `wp-yoast-rest-snippet.php` on the site for Yoast meta + scheduled
indexing.

**2. WordPress plugin** — `wordpress-plugin/wp-auto-blogger/` (ready-to-upload
`wp-auto-blogger.zip` in `wordpress-plugin/`). A PHP rebuild of the same
workflow, inside WordPress: Posts → Auto-Blogger composer, Settings →
Auto-Blogger for API keys. No REST API or Application Password needed —
it uses `wp_insert_post()` directly and saves Yoast meta with
`update_post_meta()`. Same SEO validation, same publish / schedule / draft
modes, same live-only indexing rules (its own `publish_future_post` hook
covers scheduled posts). Test: `php -l` on all files + `php test_plugin_smoke.php`.

## Configuration (`.env`)

```env
# AI — set one (Anthropic is the default when its key is present)
ANTHROPIC_API_KEY=sk-ant-...
# ANTHROPIC_MODEL=claude-sonnet-4-5
# OPENAI_API_KEY=sk-...
# OPENAI_MODEL=gpt-4o
# AI_PROVIDER=anthropic   # optional: anthropic | openai

# WordPress — Application Password, NOT your login password
# WP Admin > Users > Profile > Application Passwords
WP_SITE_URL=https://example.com
WP_USERNAME=your-wp-username
WP_APP_PASSWORD=xxxx xxxx xxxx xxxx
WP_TIMEZONE=UTC            # fallback; real tz is read from /wp-json/

# Indexing
INDEXNOW_KEY=your-indexnow-key
GOOGLE_SERVICE_ACCOUNT_JSON=service_account.json
```

Also place `service_account.json` in this folder (Google Cloud service
account with the **Indexing API** enabled, added as an **Owner** in
Search Console). Never commit `.env` or `service_account.json` —
both are in `.gitignore`.

## WordPress setup (required for Yoast + scheduled indexing)

Install `wp-yoast-rest-snippet.php` on your site — any one of:

1. **Plugins > Add New > Upload** (zip the file first), or
2. Drop it in `wp-content/mu-plugins/`, or
3. Paste it into the **Code Snippets** plugin (run everywhere).

Without it, WordPress silently drops the `_yoast_wpseo_*` meta keys
(the app will warn you), and scheduled posts won't auto-ping the
indexers when they go live.

IndexNow also needs a file at your site root named
`{INDEXNOW_KEY}.txt` containing just the key.

## How it works

1. **Optimise** — `seo_engine.optimize_content()` sends your notes +
   2–3 real internal links (from your latest posts / sitemap) to the
   LLM, which must return strict JSON: `post_title` (50–60 chars),
   `slug` (3–5 words), `focus_keyword`, `meta_description`
   (145–155 chars), `excerpt`, `html_content`, `faq_schema_json_ld`.
   The HTML has a 2-sentence hook, a `<div class="key-takeaways">`
   box, question-based `<h2>`s each followed by a bolded 40–60 word
   direct answer (for AI search / featured snippets), short
   paragraphs, and a 3–4 item FAQ. The FAQPage JSON-LD is minified
   and appended as a `<script type="application/ld+json">` tag.
2. **Publish** — `wp_publisher.create_post()` posts to
   `/wp-json/wp/v2/posts` with `status=publish` (immediate),
   `status=future` + `date=YYYY-MM-DDTHH:MM:SS` in the site's local
   timezone (scheduled), or `status=draft`. Yoast fields go in `meta`.
3. **Index** — `indexer.index_for_post()` pings Google + IndexNow
   **only** for live posts. Scheduled/draft posts skip the pings
   (so Google never crawls a 404); the PHP snippet's
   `publish_future_post` hook pings both automatically at launch.

## Testing without credentials

```bash
python -m py_compile app.py seo_engine.py wp_publisher.py indexer.py
python test_smoke.py   # no network / no keys needed
```

In the UI, tick **“Dry run — optimise only”** to test the SEO engine
without sending anything to WordPress (still needs an LLM key).
Use **“Load sample draft”** to preview the form quickly.

## Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| `401 / 403` from WordPress | Wrong app password, or user can't create posts. Regenerate it in WP Admin. |
| `404` on `/wp-json/` | REST API disabled / permalink issue. Visit Settings > Permalinks and save. |
| Yoast warning after publish | Snippet not installed — see WordPress setup above. |
| `No LLM API key found` | `.env` missing or not loaded; check you're running from this folder. |
| Google indexing skipped | `service_account.json` missing, or service account not an Owner in Search Console. |
| IndexNow skipped | `INDEXNOW_KEY` not set, or `{KEY}.txt` not at the site root. |
| Scheduled post is in the past | Date/time must be in the future in the *site's* timezone. |

## Security notes

- Application Passwords are scoped to one user — revoke them in WP Admin any time.
- Keep `.env` and `service_account.json` out of git and out of shared folders.
- The PHP snippet only exposes Yoast meta to users who can `edit_posts`.
