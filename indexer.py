"""
Smart search indexing.

Rules (per spec):
- Published immediately (status == "publish") -> ping BOTH
  Google Indexing API (URL_UPDATED) and IndexNow, right away.
- Scheduled (status == "future") or draft -> ping NEITHER.
  Google would crawl a 404 / unpublished URL. WordPress will trigger
  indexing automatically when the post goes live, via the
  publish_future_post hook in wp-yoast-rest-snippet.php.

Google Indexing API:
  Needs a service account with the Indexing API enabled and the site
  verified in Search Console with that service account added as an
  Owner. Credentials: service_account.json (path via
  GOOGLE_SERVICE_ACCOUNT_JSON, default ./service_account.json).
  Uses google-auth to mint an access token, then a plain requests
  POST — no google-api-python-client dependency needed.

IndexNow:
  Needs INDEXNOW_KEY. The key file {INDEXNOW_KEY}.txt containing the
  key must exist at the site root. POST to https://api.indexnow.org/indexnow
  with {host, key, keyLocation, urlList}.

Every function here returns a result dict and never raises for a
single provider failing — a failed ping must not undo a publish.
"""
from __future__ import annotations

import json
import os
from urllib.parse import urlparse

import requests
from config import load_config

load_config()

GOOGLE_INDEXING_URL = "https://indexing.googleapis.com/v3/urlNotifications:publish"
INDEXNOW_URL = "https://api.indexnow.org/indexnow"


def should_index_now(status: str) -> bool:
    """Only live, published URLs get immediate indexing pings."""
    return status == "publish"


def scheduled_indexing_note(scheduled_dt_str: str | None = None) -> str:
    when = f" at {scheduled_dt_str}" if scheduled_dt_str else ""
    return (
        "Indexing skipped for now — this post is not live yet, so Google "
        f"would crawl a 404. WordPress will ping IndexNow + Google "
        f"automatically when it publishes{when} "
        "(publish_future_post hook in wp-yoast-rest-snippet.php)."
    )


def submit_indexnow(url: str, site_url: str, api_key: str | None = None) -> dict:
    """Ping IndexNow. Returns {provider, ok, status, detail}."""
    key = (api_key or os.getenv("INDEXNOW_KEY", "")).strip()
    if not key:
        return {
            "provider": "IndexNow",
            "ok": False,
            "status": "skipped",
            "detail": "INDEXNOW_KEY not set in .env — skipping IndexNow.",
        }
    host = urlparse(site_url).netloc
    if not host:
        return {"provider": "IndexNow", "ok": False, "status": "error", "detail": "Invalid WP_SITE_URL."}
    payload = {
        "host": host,
        "key": key,
        "keyLocation": f"{site_url.rstrip('/')}/{key}.txt",
        "urlList": [url],
    }
    try:
        resp = requests.post(INDEXNOW_URL, json=payload, timeout=20)
        ok = resp.status_code in (200, 202)
        return {
            "provider": "IndexNow",
            "ok": ok,
            "status": resp.status_code,
            "detail": "URL submitted to IndexNow." if ok else f"IndexNow rejected it ({resp.status_code}): {resp.text[:200]}",
        }
    except requests.RequestException as exc:
        return {"provider": "IndexNow", "ok": False, "status": "error", "detail": f"IndexNow request failed: {exc}"}


def submit_google_indexing(url: str, service_account_path: str | None = None) -> dict:
    """Submit URL_UPDATED to the Google Indexing API.

    Credentials, in order:
      1. GOOGLE_SERVICE_ACCOUNT_JSON_CONTENT — the raw JSON as a string.
         This is how it works on Streamlit Cloud, where you cannot upload
         a file: paste the JSON into the Secrets panel under that key.
      2. A file at GOOGLE_SERVICE_ACCOUNT_JSON (default service_account.json).
    """
    # 1. JSON content supplied directly (Streamlit Cloud secrets).
    json_content = os.getenv("GOOGLE_SERVICE_ACCOUNT_JSON_CONTENT", "").strip()
    credentials = None
    if json_content:
        try:
            from google.oauth2 import service_account as _sa

            credentials = _sa.Credentials.from_service_account_info(
                json.loads(json_content),
                scopes=["https://www.googleapis.com/auth/indexing"],
            )
        except Exception as exc:
            return {
                "provider": "Google Indexing API",
                "ok": False,
                "status": "error",
                "detail": f"GOOGLE_SERVICE_ACCOUNT_JSON_CONTENT is not valid service-account JSON: {exc}",
            }
    path = service_account_path or os.getenv("GOOGLE_SERVICE_ACCOUNT_JSON", "service_account.json")
    if credentials is None and not os.path.exists(path):
        return {
            "provider": "Google Indexing API",
            "ok": False,
            "status": "skipped",
            "detail": f"service_account.json not found at {path} — skipping Google. "
            "Add the file (never commit it) to enable Google indexing.",
        }
    try:
        from google.auth.transport.requests import Request
        from google.oauth2 import service_account

        if credentials is None:
            credentials = service_account.Credentials.from_service_account_file(
                path, scopes=["https://www.googleapis.com/auth/indexing"]
            )
        credentials.refresh(Request())
        token = credentials.token
        resp = requests.post(
            GOOGLE_INDEXING_URL,
            headers={
                "Content-Type": "application/json",
                "Authorization": f"Bearer {token}",
            },
            json={"url": url, "type": "URL_UPDATED"},
            timeout=20,
        )
        ok = resp.status_code == 200
        detail = ""
        if ok:
            try:
                detail = f"Google accepted it ({resp.json().get('urlNotificationMetadata', {}).get('latestUpdate', {}).get('type', 'URL_UPDATED')})."
            except Exception:
                detail = "Google accepted it."
        else:
            detail = f"Google rejected it ({resp.status_code}): {resp.text[:300]}"
        return {"provider": "Google Indexing API", "ok": ok, "status": resp.status_code, "detail": detail}
    except Exception as exc:  # google-auth errors, JSON errors, network errors
        return {
            "provider": "Google Indexing API",
            "ok": False,
            "status": "error",
            "detail": f"Google indexing failed: {exc}",
        }


def index_published_url(url: str, site_url: str) -> list[dict]:
    """Ping both providers for a live URL. Returns one result per provider."""
    return [
        submit_google_indexing(url),
        submit_indexnow(url, site_url),
    ]


def index_for_post(post: dict, site_url: str) -> dict:
    """Decide + run indexing for a just-created post.

    Returns {"indexed": bool, "note": str, "results": [...]}.
    """
    status = (post.get("status") or "").lower()
    if not should_index_now(status):
        return {
            "indexed": False,
            "note": scheduled_indexing_note(post.get("date")),
            "results": [],
        }
    url = post.get("link", "")
    if not url:
        return {"indexed": False, "note": "No post URL returned — indexing skipped.", "results": []}
    results = index_published_url(url, site_url)
    ok_count = sum(1 for r in results if r["ok"])
    note = (
        f"Indexing submitted for {url} — {ok_count}/{len(results)} provider(s) accepted it."
        if ok_count
        else f"Indexing attempted for {url}, but no provider accepted it — check the details below."
    )
    return {"indexed": ok_count > 0, "note": note, "results": results}
