"""
WordPress REST API integration (including scheduling).

Auth: Application Passwords — WP_USERNAME + WP_APP_PASSWORD
(Basic Auth). Create one in WP Admin > Users > Profile >
Application Passwords. Never use your real login password here.

Endpoints used:
  GET  /wp-json/                     site info (incl. timezone)
  GET  /wp-json/wp/v2/posts         existing posts (for internal links)
  GET  /wp-sitemap.xml              sitemap (fallback link source)
  POST /wp-json/wp/v2/posts         create publish / future / draft

Yoast fields (_yoast_wpseo_title / _yoast_wpseo_metadesc /
_yoast_wpseo_focuskw) are sent inside `meta`. They only persist if
the site has wp-yoast-rest-snippet.php installed (register_meta with
show_in_rest=True) — see README.md. Without it WordPress silently
drops unknown meta keys, so create_post() warns in that case.
"""
from __future__ import annotations

import os
from dataclasses import dataclass
from datetime import datetime
from urllib.parse import urlparse
from zoneinfo import ZoneInfo

import requests
from config import load_config

load_config()

YOAST_META_FIELDS = [
    "_yoast_wpseo_title",
    "_yoast_wpseo_metadesc",
    "_yoast_wpseo_focuskw",
]


class WordPressError(RuntimeError):
    """Raised for configuration or WordPress API failures."""


@dataclass
class WPConfig:
    site_url: str
    username: str
    app_password: str
    timezone: str = "UTC"  # site timezone; refreshed from /wp-json/ when possible
    timeout: int = 30

    @classmethod
    def from_env(cls) -> "WPConfig":
        site_url = os.getenv("WP_SITE_URL", "").strip().rstrip("/")
        username = os.getenv("WP_USERNAME", "").strip()
        app_password = os.getenv("WP_APP_PASSWORD", "").strip()
        if not site_url or not site_url.startswith(("http://", "https://")):
            raise WordPressError("WP_SITE_URL is missing or not a valid http(s) URL in .env.")
        if not username or not app_password:
            raise WordPressError("WP_USERNAME / WP_APP_PASSWORD are missing in .env.")
        return cls(
            site_url=site_url,
            username=username,
            app_password=app_password,
            timezone=os.getenv("WP_TIMEZONE", "UTC").strip() or "UTC",
            timeout=int(os.getenv("WP_TIMEOUT", "30") or 30),
        )


def format_wp_date(dt: datetime, site_timezone: str) -> str:
    """Format a datetime as WordPress expects: YYYY-MM-DDTHH:MM:SS
    in the *site's* local timezone (no UTC offset suffix).

    Naive datetimes are treated as already being in the site timezone;
    aware datetimes are converted to it.
    """
    tz = ZoneInfo(site_timezone)
    if dt.tzinfo is None:
        local = dt.replace(tzinfo=tz)
    else:
        local = dt.astimezone(tz)
    return local.strftime("%Y-%m-%dT%H:%M:%S")


class WordPressPublisher:
    def __init__(self, config: WPConfig | None = None):
        self.config = config or WPConfig.from_env()
        self.session = requests.Session()
        self.session.auth = (self.config.username, self.config.app_password)
        self.session.headers.update(
            {"User-Agent": "wp-auto-blogger/1.0", "Content-Type": "application/json"}
        )

    # -- helpers ---------------------------------------------------------
    def _url(self, path: str) -> str:
        return f"{self.config.site_url}{path}"

    def _raise_for(self, resp: requests.Response, action: str) -> None:
        if resp.status_code in (401, 403):
            raise WordPressError(
                f"{action} failed ({resp.status_code}): check WP_USERNAME / "
                "WP_APP_PASSWORD and that the user can create posts."
            )
        if resp.status_code == 404:
            raise WordPressError(
                f"{action} failed (404): is the REST API enabled at "
                f"{self.config.site_url}/wp-json/ ?"
            )
        try:
            resp.raise_for_status()
        except requests.HTTPError as exc:
            detail = ""
            try:
                detail = f" — {resp.json().get('message', '')}"
            except Exception:
                detail = f" — {resp.text[:200]}"
            raise WordPressError(f"{action} failed ({resp.status_code}){detail}") from exc

    # -- site info / existing content ------------------------------------
    def get_site_info(self) -> dict:
        """GET /wp-json/ — returns name, description, timezone_string, etc.
        Also refreshes self.config.timezone from the site when present."""
        resp = self.session.get(self._url("/wp-json/"), timeout=self.config.timeout)
        self._raise_for(resp, "Fetching site info")
        data = resp.json()
        tz = data.get("timezone_string") or data.get("gmt_offset")
        if isinstance(tz, str) and tz:
            self.config.timezone = tz
        return data

    def fetch_existing_posts(self, per_page: int = 20) -> list[dict]:
        """Latest published posts: [{title, link, slug}] for internal links."""
        resp = self.session.get(
            self._url("/wp-json/wp/v2/posts"),
            params={
                "per_page": max(1, min(per_page, 100)),
                "status": "publish",
                "_fields": "title,link,slug",
                "orderby": "date",
                "order": "desc",
            },
            timeout=self.config.timeout,
        )
        self._raise_for(resp, "Fetching existing posts")
        posts = []
        for item in resp.json():
            title = item.get("title", {}).get("rendered", "")
            if title and item.get("link"):
                posts.append({"title": title, "link": item["link"], "slug": item.get("slug", "")})
        return posts

    def fetch_sitemap_urls(self) -> list[dict]:
        """Parse /wp-sitemap.xml (or /sitemap_index.xml) for post URLs.
        Best-effort fallback — returns [] on any failure, never raises."""
        import xml.etree.ElementTree as ET

        for path in ("/wp-sitemap.xml", "/sitemap_index.xml", "/sitemap.xml"):
            try:
                resp = self.session.get(self._url(path), timeout=15)
                if resp.status_code != 200 or not resp.content:
                    continue
                root = ET.fromstring(resp.content)
                urls = []
                for elem in root.iter():
                    if elem.tag.endswith("}loc") or elem.tag == "loc":
                        url = (elem.text or "").strip()
                        if url and urlparse(url).path not in ("/", ""):
                            urls.append({"title": "", "link": url, "slug": ""})
                if urls:
                    return urls[:50]
            except Exception:
                continue
        return []

    def get_internal_link_candidates(self, per_page: int = 20) -> list[dict]:
        """Posts first, sitemap as fallback. Returns [] if both fail."""
        try:
            posts = self.fetch_existing_posts(per_page=per_page)
            if posts:
                return posts
        except WordPressError:
            pass
        return self.fetch_sitemap_urls()

    # -- publishing --------------------------------------------------------
    def build_payload(
        self, seo_result: dict, mode: str, scheduled_dt: datetime | None = None
    ) -> dict:
        """Build the POST /wp/v2/posts payload for a publish mode.

        mode: "publish" | "schedule" | "draft"
        """
        if mode not in ("publish", "schedule", "draft"):
            raise ValueError(f"Unknown publish mode: {mode!r}")
        status = {"publish": "publish", "schedule": "future", "draft": "draft"}[mode]
        payload: dict = {
            "title": seo_result["post_title"],
            "slug": seo_result["slug"],
            "content": seo_result["html_content"],
            "excerpt": seo_result["excerpt"],
            "status": status,
            "meta": {
                "_yoast_wpseo_title": seo_result["post_title"],
                "_yoast_wpseo_metadesc": seo_result["meta_description"],
                "_yoast_wpseo_focuskw": seo_result["focus_keyword"],
            },
        }
        if mode == "schedule":
            if scheduled_dt is None:
                raise ValueError("Schedule mode requires a scheduled date/time.")
            if scheduled_dt.tzinfo is None:
                aware = scheduled_dt.replace(tzinfo=ZoneInfo(self.config.timezone))
            else:
                aware = scheduled_dt
            # Compare in site timezone; must be in the future.
            now_site = datetime.now(ZoneInfo(self.config.timezone))
            if aware.astimezone(ZoneInfo(self.config.timezone)) <= now_site:
                raise ValueError("Scheduled date/time must be in the future.")
            payload["date"] = format_wp_date(scheduled_dt, self.config.timezone)
        return payload

    def create_post(
        self, seo_result: dict, mode: str, scheduled_dt: datetime | None = None
    ) -> dict:
        """POST the optimised post. Returns {id, link, status, date, slug}."""
        payload = self.build_payload(seo_result, mode, scheduled_dt)
        resp = self.session.post(
            self._url("/wp-json/wp/v2/posts"),
            json=payload,
            timeout=self.config.timeout,
        )
        self._raise_for(resp, "Creating WordPress post")
        data = resp.json()
        result = {
            "id": data.get("id"),
            "link": data.get("link"),
            "status": data.get("status"),
            "date": data.get("date"),
            "slug": data.get("slug"),
            "title": (data.get("title") or {}).get("rendered", ""),
        }
        # Yoast meta is silently dropped if the snippet is not installed.
        returned_meta = data.get("meta") or {}
        missing = [f for f in YOAST_META_FIELDS if not returned_meta.get(f)]
        if missing:
            result["yoast_warning"] = (
                "Yoast meta may not have saved — install "
                "wp-yoast-rest-snippet.php on the site (see README.md). "
                f"Missing in response: {', '.join(missing)}"
            )
        return result
