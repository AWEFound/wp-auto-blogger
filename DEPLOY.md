# Deploying WP Auto-Blogger live — both versions

## A. Hosted Streamlit app (external tool, talks to WordPress by REST API)

### 1. Push to GitHub (one-time)

```bash
cd wp-auto-blogger
git init
git add .
git commit -m "WP Auto-Blogger v1.0.0"
git branch -M main
git remote add origin https://github.com/<your-username>/wp-auto-blogger.git
git push -u origin main
```

`.env` and `service_account.json` are gitignored and will **not** be pushed.

### 2a. Streamlit Community Cloud (free, easiest)

1. Go to [share.streamlit.io](https://share.streamlit.io) → New app.
2. Pick your repo / branch / `app.py`.
3. **Advanced settings → Secrets** — paste the lines from
   `.streamlit/secrets.toml.example`, with your real values. **This is TOML,
   not `.env` format: use quotes, and keep every key at root level (no
   `[section]` header)** — root-level secrets are also exposed as
   environment variables, which is how the app reads them:
   ```toml
   WP_SITE_URL = "https://example.com"
   WP_USERNAME = "your-wp-username"
   WP_APP_PASSWORD = "xxxx xxxx xxxx xxxx"
   ANTHROPIC_API_KEY = "sk-ant-..."
   INDEXNOW_KEY = "your-indexnow-key"
   ```
   Google indexing: Streamlit Cloud has no file upload, so there is no
   `service_account.json` file there. Either skip Google (IndexNow still
   works, and the app will say so), or paste the whole service-account
   JSON as a single-line string under
   `GOOGLE_SERVICE_ACCOUNT_JSON_CONTENT = "{...}"` in Secrets.
4. Deploy. You get a public URL like `https://wp-auto-blogger.streamlit.app`.

Notes: the free tier sleeps after inactivity (first load takes ~30s to wake), and the URL is public — anyone with the link can open the form, so don't share it publicly. Your keys stay in Streamlit Secrets, never in the repo. If the app says a key is missing after deploy, check first that the secret is at root level in TOML with quotes — that is the most common mistake.

### 2b. Railway / Render (~$5–7/month, always on)

- **Railway:** New Project → Deploy from GitHub repo. Add the same variables above under Variables. Railway runs the `Dockerfile` in this folder automatically.
- **Render:** New → Blueprint, point at the repo — `render.yaml` in this folder defines the service. Set the env vars in the Render dashboard (they are marked `sync: false`, so Render will prompt for them).

Both give you a stable URL and optional custom domain.

### 2c. Your own VPS (Docker)

```bash
docker build -t wp-auto-blogger .
docker run -d -p 8501:8501 --env-file .env --name wp-auto-blogger wp-auto-blogger
# Put it behind HTTPS (Caddy / Nginx) before sharing the link.
```

### WordPress side (all hosted options)

Install `wp-yoast-rest-snippet.php` on your site (Plugins upload, `mu-plugins/`, or Code Snippets) so Yoast meta saves via REST and scheduled posts auto-index on publish. Create an Application Password in WP Admin → Users → Profile.

## B. WordPress plugin (runs inside WordPress, no separate hosting)

No hosting, no REST API, no Application Password — the plugin is PHP and lives in your WordPress admin.

### Install

1. Zip the plugin folder:
   ```bash
   cd wordpress-plugin
   zip -r wp-auto-blogger.zip wp-auto-blogger
   ```
   (A pre-built `wp-auto-blogger.zip` is included in `wordpress-plugin/` if you downloaded the release.)
2. WP Admin → Plugins → Add New → Upload Plugin → choose the zip → Install → Activate.
3. Settings → Auto-Blogger: pick Anthropic or OpenAI, paste your API key, and optionally your IndexNow key and Google service-account JSON (paste the JSON, or a server path to the file).
4. Posts → Auto-Blogger: paste notes, pick Publish / Schedule / Draft, click “Optimize & Send to WordPress”.

### How it differs from the Streamlit app

| | Streamlit (hosted) | WordPress plugin |
|---|---|---|
| Runs on | Streamlit Cloud / Railway / VPS | Your WordPress host |
| Talks to WP via | REST API + Application Password | `wp_insert_post()` directly |
| Yoast meta | Needs `wp-yoast-rest-snippet.php` | Saved directly with `update_post_meta()` |
| API keys stored in | Host secrets / env vars | `wpab_settings` option (admins only) |
| Scheduling / indexing | Same rules (future/draft skip pings; snippet hooks `publish_future_post`) | Same rules (plugin hooks `publish_future_post` itself) |

You can run both: use the plugin day-to-day inside WordPress, and keep the hosted Streamlit app as a second way in for anyone without a WP login.

## Security checklist (both)

- Never commit `.env`, `service_account.json`, or real API keys.
- Use an Application Password (Streamlit) or admin-only settings (plugin), never your WP login password.
- Keep the Streamlit URL private — it has no login screen.
- Revoke keys in the provider dashboard / WP Admin if one ever leaks.

## C. Plugin updates — "Update Now" in WordPress (v2.1.0+)

WordPress only checks wordpress.org by default, so this plugin checks
your GitHub releases instead. One-time setup:

1. Push this repo to GitHub (see section A.1).
2. In WordPress: Auto-Blogger → Connections → Updates, set **GitHub repo**
   to `owner/repo` (e.g. `AWEFound/wp-auto-blogger`) and save. No token
   needed for a public repo.
3. To ship an update: bump the version in
   `wordpress-plugin/wp-auto-blogger/wp-auto-blogger.php` and in
   `readme.txt` (Stable tag), commit, then tag and push:
   ```bash
   git tag v2.1.0
   git push origin v2.1.0
   ```
   The workflow in `.github/workflows/release.yml` builds
   `wp-auto-blogger.zip` and attaches it to the GitHub Release.
4. WordPress checks every 12 hours, or click **Check for updates now**
   in Connections. When a newer release exists, the Plugins page shows
   **Update Now** — click it and WordPress downloads and replaces the
   plugin in place. The Dashboard also shows an update banner.

If the repo is private, add a GitHub personal access token in the same
Updates section. Alternative: submit the plugin to the wordpress.org
plugin directory — then WordPress checks wordpress.org and no repo
setting is needed — but that requires a public listing and a review.
