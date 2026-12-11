"""Offline smoke tests — no network, no API keys needed.

Run:  python test_smoke.py
Checks: SEO validation / FAQ schema, WP date formatting + payloads,
indexing rules (publish vs schedule/draft), and that app.py imports.
"""
from __future__ import annotations

import sys
from datetime import datetime

sys.path.insert(0, ".")

from indexer import index_for_post, should_index_now  # noqa: E402
from seo_engine import SAMPLE_RESULT, validate_and_normalize  # noqa: E402
from wp_publisher import WPConfig, WordPressPublisher, format_wp_date  # noqa: E402


def check(name, cond, detail=""):
    print(f"{'PASS' if cond else 'FAIL'}  {name} {detail}")
    if not cond:
        raise SystemExit(1)


def main():
    # 1. SEO validation — sample must pass its own length rules
    seo = validate_and_normalize(dict(SAMPLE_RESULT))
    check("seo title 50-60 chars", 50 <= len(seo["post_title"]) <= 60, f"({len(seo['post_title'])})")
    check("seo meta 145-155 chars", 145 <= len(seo["meta_description"]) <= 155, f"({len(seo['meta_description'])})")
    check("seo slug 3-5 words", 3 <= len(seo["slug"].split("-")) <= 5, f"({seo['slug']})")
    check("faq script appended", seo["faq_script"] in seo["html_content"])

    # 2. WP date formatting (site timezone, no offset suffix)
    check("wp date format", format_wp_date(datetime(2026, 12, 11, 9, 0), "America/Los_Angeles") == "2026-12-11T09:00:00")
    check("wp date converts aware dt",
          format_wp_date(datetime(2026, 12, 11, 17, 0, tzinfo=__import__("zoneinfo").ZoneInfo("UTC")), "America/Los_Angeles") == "2026-12-11T09:00:00")

    # 3. Payloads for all three modes (no network — build_payload only)
    cfg = WPConfig(site_url="https://example.com", username="u", app_password="p", timezone="America/Los_Angeles")
    pub = WordPressPublisher(cfg)
    future = datetime(2099, 1, 1, 9, 0)
    p_publish = pub.build_payload(seo, "publish")
    p_future = pub.build_payload(seo, "schedule", future)
    p_draft = pub.build_payload(seo, "draft")
    check("publish status", p_publish["status"] == "publish" and "date" not in p_publish)
    check("schedule status+date", p_future["status"] == "future" and p_future["date"] == "2099-01-01T09:00:00", p_future.get("date", ""))
    check("draft status", p_draft["status"] == "draft")
    check("yoast meta in payload",
          p_publish["meta"] == {"_yoast_wpseo_title": seo["post_title"],
                                 "_yoast_wpseo_metadesc": seo["meta_description"],
                                 "_yoast_wpseo_focuskw": seo["focus_keyword"]})

    # 4. Indexing rules
    check("index live only", should_index_now("publish") and not should_index_now("future") and not should_index_now("draft"))
    skipped = index_for_post({"status": "future", "link": "https://example.com/x", "date": "2099-01-01T09:00:00"}, "https://example.com")
    check("scheduled skips indexing", not skipped["indexed"] and "automatically" in skipped["note"])

    # 5. app.py imports (Streamlit import is exercised by running the app;
    # here we just confirm the module compiles — full run is in the README)
    import py_compile
    for f in ("app.py", "seo_engine.py", "wp_publisher.py", "indexer.py"):
        py_compile.compile(f, doraise=True)
    check("py_compile all modules", True)

    print("\nAll smoke tests passed.")


if __name__ == "__main__":
    main()
