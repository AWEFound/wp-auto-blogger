"""
WordPress Auto-Blogger — Streamlit dashboard.

Paste rough notes -> AI SEO/GEO optimisation (Claude / GPT-4o) ->
WordPress REST API (publish / schedule / draft, Yoast meta) ->
smart indexing (Google + IndexNow only for live posts).

Run:  streamlit run app.py
Setup: copy .env.example to .env and fill in your keys first.
"""
from __future__ import annotations

import os
from datetime import date, datetime, time, timedelta

import streamlit as st

from config import load_config

load_config()  # .env first, then Streamlit Cloud secrets as fallback

from indexer import index_for_post, scheduled_indexing_note  # noqa: E402
from seo_engine import SEOConfigError, SEOValidationError, optimize_content  # noqa: E402
from wp_publisher import WordPressError, WordPressPublisher, WPConfig  # noqa: E402

st.set_page_config(
    page_title="WP Auto-Blogger",
    page_icon="✍️",
    layout="centered",
    initial_sidebar_state="expanded",
)

# Minimalist styling: clean type, subtle key-takeaways box in preview.
st.markdown(
    """
    <style>
      .block-container { max-width: 760px; padding-top: 2rem; }
      .key-takeaways { background: #f0f7ff; border-left: 4px solid #2563eb;
        padding: 1rem 1.25rem; border-radius: 0 8px 8px 0; margin: 1rem 0; }
      .log-line { font-family: monospace; font-size: 0.85rem; }
      textarea { font-size: 1rem !important; }
    </style>
    """,
    unsafe_allow_html=True,
)

SAMPLE_DRAFT = (
    "Morning routines. Most people fail because they try to change everything at once. "
    "Start small: wake up 15 minutes earlier, drink water, get sunlight, move for 5 minutes. "
    "Habit stacking works — attach a new habit to something you already do, like coffee. "
    "Track it simply, don't break the chain twice. Sleep the night before matters more than willpower."
)


def _env_status() -> list[tuple[str, bool, str]]:
    """Config checklist for the sidebar — values never displayed."""
    return [
        ("WordPress site", bool(os.getenv("WP_SITE_URL")), "WP_SITE_URL"),
        ("WordPress user", bool(os.getenv("WP_USERNAME")), "WP_USERNAME"),
        ("WordPress app password", bool(os.getenv("WP_APP_PASSWORD")), "WP_APP_PASSWORD"),
        ("Anthropic key", bool(os.getenv("ANTHROPIC_API_KEY")), "ANTHROPIC_API_KEY"),
        ("OpenAI key", bool(os.getenv("OPENAI_API_KEY")), "OPENAI_API_KEY"),
        ("IndexNow key", bool(os.getenv("INDEXNOW_KEY")), "INDEXNOW_KEY"),
        (
            "Google service account",
            os.path.exists(os.getenv("GOOGLE_SERVICE_ACCOUNT_JSON", "service_account.json")),
            "service_account.json",
        ),
    ]


def log(container, lines: list[str], message: str, ok: bool = True):
    lines.append(message)
    container.markdown(
        "<br>".join(f"<div class='log-line'>{'✅' if ok else '❌'} {m}</div>" for m in lines),
        unsafe_allow_html=True,
    )


# --- Sidebar: configuration status ---------------------------------------
with st.sidebar:
    st.header("⚙️ Configuration")
    st.caption("From `.env` — secrets are never shown here.")
    for label, present, var in _env_status():
        st.markdown(f"{'✅' if present else '⚠️'} **{label}** — `{var}`")
    ai_provider = os.getenv("AI_PROVIDER", "auto (Anthropic if set, else OpenAI)")
    st.caption(f"AI provider: {ai_provider}")
    st.divider()
    st.caption(
        "Setup: copy `.env.example` → `.env`, fill in your keys, "
        "and install `wp-yoast-rest-snippet.php` on WordPress "
        "so Yoast meta + scheduled-post indexing work."
    )
    dry_run = st.checkbox(
        "Dry run — optimise only, don't send to WordPress",
        value=False,
        help="Useful for testing the SEO engine without publishing anything.",
    )

# --- Main UI --------------------------------------------------------------
st.title("✍️ WordPress Auto-Blogger")
st.caption("Paste rough notes → SEO / AI-search optimisation → WordPress → Indexing.")

raw_text = st.text_area(
    "Your notes / rough draft",
    height=280,
    placeholder="Paste raw notes, a rough draft, or unformatted content here…",
    help="The AI will turn this into a full SEO-optimised, GEO-ready post.",
)
col_a, col_b = st.columns([1, 1])
with col_a:
    if st.button("📋 Load sample draft", use_container_width=True):
        st.session_state["draft_text"] = SAMPLE_DRAFT
        st.rerun()
with col_b:
    if st.button("Clear", use_container_width=True):
        st.session_state["draft_text"] = ""
        st.rerun()
if "draft_text" in st.session_state and st.session_state["draft_text"]:
    raw_text = st.session_state["draft_text"]

publish_mode = st.radio(
    "Publish Mode",
    options=["Publish Immediately", "Schedule Post", "Save as Draft"],
    horizontal=True,
    help="Schedule uses your WordPress site's local timezone.",
)

scheduled_dt: datetime | None = None
if publish_mode == "Schedule Post":
    s_col1, s_col2 = st.columns(2)
    with s_col1:
        sched_date = st.date_input(
            "Publish date",
            value=date.today() + timedelta(days=1),
            min_value=date.today(),
        )
    with s_col2:
        sched_time = st.time_input("Publish time", value=time(9, 0))
    scheduled_dt = datetime.combine(sched_date, sched_time)
    st.info(f"🕒 Will publish as `future` on **{scheduled_dt.strftime('%Y-%m-%d %H:%M')}** (site local time).")

send = st.button("🚀 Optimize & Send to WordPress", type="primary", use_container_width=True)

log_box = st.empty()
result_box = st.container()

# --- Run ------------------------------------------------------------------
if send:
    log_lines: list[str] = []
    if not raw_text or not raw_text.strip():
        st.error("Paste some notes or a draft first.")
        st.stop()
    if publish_mode == "Schedule Post" and scheduled_dt is not None and scheduled_dt <= datetime.now():
        st.error("Scheduled date/time must be in the future.")
        st.stop()

    mode = {"Publish Immediately": "publish", "Schedule Post": "schedule", "Save as Draft": "draft"}[publish_mode]

    try:
        with st.status("Working…", expanded=True) as status:
            # 1. Config + internal links
            log(log_box, log_lines, "Checking configuration…")
            wp_config = WPConfig.from_env()  # raises WordPressError if WP vars missing
            publisher = WordPressPublisher(wp_config)
            try:
                site_info = publisher.get_site_info()
                log(log_box, log_lines, f"Connected to {site_info.get('name', wp_config.site_url)} (tz: {publisher.config.timezone}).")
            except WordPressError as exc:
                log(log_box, log_lines, f"Site info check failed ({exc}) — continuing with .env timezone.", ok=False)
            log(log_box, log_lines, "Fetching existing posts / sitemap for internal links…")
            internal_links = publisher.get_internal_link_candidates()
            log(log_box, log_lines, f"Found {len(internal_links)} existing post(s) for internal linking.")

            # 2. AI optimisation
            log(log_box, log_lines, "Optimizing SEO / GEO…")
            status.update(label="Optimizing SEO / GEO…")
            try:
                seo = optimize_content(raw_text, internal_links=internal_links)
            except SEOConfigError as exc:
                st.error(str(exc))
                st.stop()
            log(log_box, log_lines, f"Optimised: “{seo['post_title']}” (keyword: {seo['focus_keyword']}).")

            # 3. Schema
            log(log_box, log_lines, "Generating Schema (FAQPage JSON-LD)…")
            status.update(label="Generating Schema…")
            assert seo["faq_script"].startswith('<script type="application/ld+json">')

            # 4. WordPress
            if dry_run:
                log(log_box, log_lines, "Dry run — skipping WordPress send.")
                post_result = {"id": None, "link": "(dry run — not sent)", "status": mode, "date": None, "slug": seo["slug"]}
                indexing = {"indexed": False, "note": "Dry run — no indexing.", "results": []}
            else:
                log(log_box, log_lines, "Sending / Scheduling on WordPress…")
                status.update(label="Sending to WordPress…")
                post_result = publisher.create_post(seo, mode, scheduled_dt)
                log(log_box, log_lines, f"WordPress {post_result['status']}: {post_result['link']}")

                # 5. Indexing (live posts only)
                log(log_box, log_lines, "Indexing Status…")
                status.update(label="Checking indexing…")
                indexing = index_for_post(post_result, wp_config.site_url)
                log(log_box, log_lines, indexing["note"])

            status.update(label="Done ✅", state="complete")

        # --- Results -------------------------------------------------------
        with result_box:
            st.success("Done — see the details below.")
            if post_result.get("link") and post_result["link"] != "(dry run — not sent)":
                st.markdown(f"**Post URL:** [{post_result['link']}]({post_result['link']})")
            if mode == "schedule" and scheduled_dt is not None:
                st.markdown(f"**Scheduled for:** `{scheduled_dt.strftime('%Y-%m-%d %H:%M')}` (site local time, status `future`)")
            st.markdown(f"**Status:** `{post_result.get('status')}`")
            st.markdown(f"**Focus Keyword:** `{seo['focus_keyword']}`")
            st.markdown(f"**Meta Description:** {seo['meta_description']}")
            if post_result.get("yoast_warning"):
                st.warning(post_result["yoast_warning"])
            st.markdown("**Indexing:** " + indexing["note"])
            for r in indexing.get("results", []):
                st.markdown(f"- {'✅' if r['ok'] else '⚠️'} **{r['provider']}** — {r['detail']}")

            with st.expander("📄 Optimised post — title, slug & excerpt"):
                st.markdown(f"**Title ({len(seo['post_title'])} chars):** {seo['post_title']}")
                st.markdown(f"**Slug:** `{seo['slug']}`")
                st.markdown(f"**Excerpt:** {seo['excerpt']}")
            with st.expander("👀 HTML preview"):
                st.html(seo["html_content"])
            with st.expander("💻 Raw HTML + FAQ schema"):
                st.code(seo["html_content"], language="html")

    except (WordPressError, SEOValidationError, ValueError) as exc:
        st.error(f"Failed: {exc}")
        log(log_box, log_lines, f"Failed: {exc}", ok=False)
    except Exception as exc:  # noqa: BLE001 — show, don't crash the app
        st.error(f"Unexpected error: {exc}")
        log(log_box, log_lines, f"Unexpected error: {exc}", ok=False)
