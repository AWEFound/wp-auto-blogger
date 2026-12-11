=== WP Auto-Blogger ===
Contributors: AWEFound
Tags: seo, ai, blogging, yoast, indexing, scheduler
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 2.2.1
License: GPLv2 or later

Paste rough notes, optimise them with Claude / GPT-4o for SEO and AI search, then publish, schedule or save as a draft — with Yoast meta and automatic indexing.

== Description ==

WP Auto-Blogger turns rough notes into a search-ready WordPress post, inside WordPress:

1. **Optimise** — Claude Sonnet 4.5 (default) or GPT-4o returns strict JSON: title (50–60 chars), slug, focus keyword, meta description (145–155 chars), excerpt, and Gutenberg-ready HTML with a Key Takeaways box, question-based H2s each followed by a bolded 40–60 word direct answer, short paragraphs, and a 3–4 item FAQ with minified FAQPage JSON-LD. 2–3 real internal links are injected from your existing posts.
2. **Publish** — Publish immediately, schedule (date/time pickers, default tomorrow 9:00 AM, site timezone), or save as a draft, via `wp_insert_post()`. Yoast SEO title / meta description / focus keyword are saved directly.
3. **Index** — Live posts are pinged to Google Indexing API and IndexNow immediately. Scheduled posts ping nothing until they go live, when the `publish_future_post` hook pings both automatically.

No REST API or Application Password needed — this plugin runs inside WordPress. It is the PHP twin of the Streamlit app of the same name.

== Installation ==

1. Upload the `wp-auto-blogger` folder to `/wp-content/plugins/` (or upload the zip in Plugins > Add New > Upload), then Activate.
2. Go to Settings > Auto-Blogger and add your Anthropic or OpenAI API key, and (optionally) your IndexNow key and Google service-account JSON.
3. Go to Posts > Auto-Blogger, paste your notes, pick a Publish Mode, and click “Optimize & Send to WordPress”.

For IndexNow, also create a file named `{KEY}.txt` containing just the key at your site root. For Google, the service account needs the Indexing API enabled and must be added as an Owner in Search Console.

== Frequently Asked Questions ==

= Does it need Yoast SEO installed? =

Yoast meta fields are saved as post meta whether or not Yoast is active. If Yoast is active, it reads them as usual. If not, they are stored harmlessly.

= Does it work with scheduled posts? =

Yes. A scheduled post is saved with status `future`. Indexing is skipped until WordPress publishes it, then the plugin pings Google + IndexNow automatically.

= Where are API keys stored? =

In the `wpab_settings` WordPress option, editable only by administrators. They are never displayed in full after saving (password fields) and are never sent anywhere except to the AI provider you selected.

== Changelog ==

= 2.2.1 =
* Plugin author is now "Orohu Edwin Agi" (with a link to github.com/AWEFound) — shown as "By Orohu Edwin Agi" on the Plugins page and in the version-details popup.

= 2.2.0 =
* Dashboard redesigned in Google Site Kit style: light page, rounded white cards, Key metrics / Content / Indexing / Connections tabs, hero banner, six key-metric cards (published, scheduled, drafts, average SEO score, indexing success, services connected), responsive down to mobile. No invented data — every number is a real plugin count.
* Updater now accepts a pasted full GitHub URL (https://github.com/owner/repo.git) as well as owner/repo in the Updates repo field.

= 2.1.1 =
* Connections page: "Get key" buttons next to every API field — Anthropic Console, OpenAI Platform, Google Cloud Console / Indexing API, GitHub token page — plus an IndexNow guide link and a Generate key button (IndexNow has no key portal, the key is one you invent).

= 2.1.0 =
* Self-hosted updates: the plugin now checks your GitHub releases and shows "Update Now" on the Plugins page, like a wordpress.org plugin. Set the repo under Auto-Blogger → Connections → Updates, tag a release (v2.1.0, …) and the included GitHub workflow builds and attaches wp-auto-blogger.zip automatically. Dashboard shows an update banner and Connections has a "Check for updates now" button.

= 2.0.0 =
* New Dashboard: stats, API connections with Test buttons, recent posts with SEO scores, and the indexing log — all in Auto-Blogger → Dashboard.
* New Connections page: Anthropic, OpenAI, IndexNow, Google Indexing API (Search Console) and Yoast SEO, all connectable and testable from the dashboard.
* New SEO Tools: per-post SEO analyser (title, meta, keyword placement, slug, internal links, FAQ schema, headings, word count, featured image) and bulk scores.
* New Media page: alt-text SEO for images, editable inline and saved to the Media Library. Featured image picker + alt text in the composer.
* New Analytics: posts per month, average SEO score, indexing success rate, top focus keywords.
* Composer now shows editable SEO fields (title, slug, focus keyword, meta, excerpt, canonical, robots, Open Graph, Twitter) after optimisation, before publishing.

= 1.0.1 =
* Added a top-level Auto-Blogger menu (Create Post + Settings), Settings / Create Post links on the Plugins page, and a one-time notice after activation pointing at them. v1.0.0 only added submenus under Posts and Settings, so the plugin was easy to miss.
* PHP 7.4 compatibility fix in the Google service-account check.

= 1.0.0 =
* Initial release.
