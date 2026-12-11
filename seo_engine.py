"""
AI SEO & AISEO / GEO content engine.

Supports Anthropic (Claude Sonnet 4.5, default) or OpenAI (GPT-4o).
Provider is chosen by AI_PROVIDER, or auto-detected from whichever
API key is present. Keys are read from the environment / .env only —
never hard-code them here.

The LLM is forced to return strict JSON (see SYSTEM_PROMPT and
REQUIRED_FIELDS). The result is then validated and normalised:
title / meta lengths, slug format, FAQ schema, and the JSON-LD
<script> tag appended to html_content.
"""
from __future__ import annotations

import json
import os
import re
from dataclasses import dataclass

from config import load_config

load_config()

REQUIRED_FIELDS = [
    "post_title",
    "slug",
    "focus_keyword",
    "meta_description",
    "excerpt",
    "html_content",
    "faq_schema_json_ld",
]

SYSTEM_PROMPT = """You are an expert SEO editor and AI-search (GEO / AISEO) \
content strategist. You turn rough notes into a polished, search-ready \
blog post.

Return STRICT JSON ONLY — no markdown, no commentary, no code fences. \
The JSON object must have exactly these keys:
- "post_title": 50-60 characters, primary keyword near the front, \
compelling, no clickbait.
- "slug": 3-5 words, lowercase, hyphenated, no stop words if possible.
- "focus_keyword": the single primary keyword phrase (2-4 words).
- "meta_description": 145-155 characters, active voice, includes the \
focus keyword, ends with a clear benefit or call to read.
- "excerpt": exactly 2 sentences summarising the post.
- "html_content": semantic, Gutenberg-ready HTML (see structure below).
- "faq_schema_json_ld": a JSON object (not a string) for an FAQPage \
schema, whose questions/answers match the FAQ section in html_content \
exactly.

HTML STRUCTURE for "html_content" — follow it exactly:
1. A sharp 2-sentence hook as the opening <p> (no heading before it).
2. Immediately after the hook, a summary box:
   <div class="key-takeaways"><h2>Key Takeaways</h2><ul><li>...</li> \
... 3-5 concise bullets ...</ul></div>
3. Body sections with question-based <h2> headings (e.g. \
"What Is ...?", "How Does ... Work?", "Why Does ... Matter?"). \
Each <h2> MUST be followed immediately by a <p> whose first sentence \
is bolded (<strong>...</strong>) and is a direct 40-60 word answer \
to that heading question — this is the AI-search / featured-snippet \
answer. Then 1-2 short paragraphs of 2-3 sentences each.
4. Use 2-3 real internal links naturally in the body, from the \
"Existing posts (for internal links)" list supplied in the user \
message. Link text must be natural anchor text, never a bare URL. \
If no existing posts are supplied, use no internal links — do not \
invent URLs.
5. Short paragraphs only (2-3 sentences). No paragraph over 4 sentences.
6. End with an FAQ section: <h2>Frequently Asked Questions</h2> \
followed by 3-4 items, each as <h3>Question?</h3> then a <p> answer \
of 2-3 sentences. Do NOT include the JSON-LD script tag in \
html_content — it is added programmatically afterwards.
7. No <html>, <head>, <body>, <title> or <h1> tags. The post title is \
handled by WordPress. No markdown. No invented facts, statistics, \
dates, prices or quotes — if the source notes do not state a fact, \
say so generally or omit it.
"""


class SEOConfigError(RuntimeError):
    """Raised when no usable LLM provider / API key is configured."""


class SEOValidationError(ValueError):
    """Raised when the LLM output fails validation."""

    def __init__(self, errors: list[str]):
        self.errors = errors
        super().__init__("SEO output failed validation: " + "; ".join(errors))


@dataclass
class LLMConfig:
    provider: str  # "anthropic" | "openai"
    model: str
    api_key: str

    @classmethod
    def from_env(cls) -> "LLMConfig":
        provider = (os.getenv("AI_PROVIDER") or "").strip().lower()
        anthropic_key = os.getenv("ANTHROPIC_API_KEY", "").strip()
        openai_key = os.getenv("OPENAI_API_KEY", "").strip()

        if provider not in ("", "anthropic", "openai"):
            raise SEOConfigError(
                f"AI_PROVIDER must be 'anthropic' or 'openai', got {provider!r}."
            )
        if not provider:
            if anthropic_key:
                provider = "anthropic"
            elif openai_key:
                provider = "openai"
            else:
                raise SEOConfigError(
                    "No LLM API key found. Set ANTHROPIC_API_KEY (recommended) "
                    "or OPENAI_API_KEY in .env, and optionally AI_PROVIDER."
                )
        if provider == "anthropic":
            if not anthropic_key:
                raise SEOConfigError("AI_PROVIDER=anthropic but ANTHROPIC_API_KEY is not set.")
            model = os.getenv("ANTHROPIC_MODEL", "claude-sonnet-4-5").strip() or "claude-sonnet-4-5"
            return cls(provider=provider, model=model, api_key=anthropic_key)
        if not openai_key:
            raise SEOConfigError("AI_PROVIDER=openai but OPENAI_API_KEY is not set.")
        model = os.getenv("OPENAI_MODEL", "gpt-4o").strip() or "gpt-4o"
        return cls(provider=provider, model=model, api_key=openai_key)


def _strip_code_fences(text: str) -> str:
    text = text.strip()
    if text.startswith("```"):
        text = re.sub(r"^```(?:json)?\s*", "", text)
        text = re.sub(r"\s*```$", "", text)
    return text.strip()


def parse_llm_json(text: str) -> dict:
    """Parse LLM output as JSON, tolerating code fences / surrounding text."""
    cleaned = _strip_code_fences(text)
    try:
        data = json.loads(cleaned)
    except json.JSONDecodeError:
        # Last resort: extract the first {...} block.
        match = re.search(r"\{.*\}", cleaned, re.DOTALL)
        if not match:
            raise SEOValidationError(["LLM did not return parseable JSON."])
        data = json.loads(match.group(0))
    if not isinstance(data, dict):
        raise SEOValidationError(["LLM JSON output was not an object."])
    return data


def _slugify(value: str) -> str:
    value = value.strip().lower()
    value = re.sub(r"[^a-z0-9\s-]", "", value)
    value = re.sub(r"[\s_]+", "-", value)
    value = re.sub(r"-+", "-", value).strip("-")
    return value


def build_faq_script(faq_schema) -> str:
    """Return a minified JSON-LD <script> tag for the FAQ schema."""
    if isinstance(faq_schema, str):
        schema = json.loads(faq_schema)
    else:
        schema = faq_schema
    if not isinstance(schema, dict):
        raise SEOValidationError(["faq_schema_json_ld must be a JSON object."])
    schema.setdefault("@context", "https://schema.org")
    schema.setdefault("@type", "FAQPage")
    if "mainEntity" not in schema or not schema["mainEntity"]:
        raise SEOValidationError(["faq_schema_json_ld has no mainEntity questions."])
    minified = json.dumps(schema, ensure_ascii=False, separators=(",", ":"))
    return f'<script type="application/ld+json">{minified}</script>'


def validate_and_normalize(result: dict) -> dict:
    """Validate lengths / formats and append the FAQ JSON-LD script.

    Returns a normalised copy. Raises SEOValidationError with every
    problem found, so the caller can show them at once instead of
    failing on the first one.
    """
    errors: list[str] = []
    missing = [f for f in REQUIRED_FIELDS if f not in result or result[f] in (None, "")]
    if missing:
        raise SEOValidationError([f"Missing required field(s): {', '.join(missing)}"])

    title = str(result["post_title"]).strip()
    if not 50 <= len(title) <= 60:
        errors.append(f"post_title is {len(title)} chars (must be 50-60): {title!r}")
    slug = _slugify(str(result["slug"]))
    if not 3 <= len(slug.split("-")) <= 5:
        errors.append(f"slug should be 3-5 words, got {slug!r}")
    meta = str(result["meta_description"]).strip()
    if not 145 <= len(meta) <= 155:
        errors.append(f"meta_description is {len(meta)} chars (must be 145-155).")
    excerpt = str(result["excerpt"]).strip()
    if len(excerpt.split(". ")) < 1 or excerpt.count(".") < 1:
        errors.append("excerpt should be a 2-sentence summary.")
    html = str(result["html_content"]).strip()
    if "<h1" in html.lower() or "<html" in html.lower():
        errors.append("html_content must not contain <h1> or <html> tags.")
    if "<div class=\"key-takeaways\">" not in html:
        errors.append("html_content is missing the <div class=\"key-takeaways\"> box.")
    if html.count("<h2") < 2:
        errors.append("html_content needs at least 2 question-based <h2> sections.")
    if "Frequently Asked Questions" not in html:
        errors.append("html_content is missing the FAQ section.")

    if errors:
        raise SEOValidationError(errors)

    # Normalise + append schema (idempotent — strip any LLM-added copy first).
    html = re.sub(
        r'<script type="application/ld\+json">.*?</script>\s*$',
        "",
        html,
        flags=re.DOTALL,
    ).strip()
    script = build_faq_script(result["faq_schema_json_ld"])
    html = f"{html}\n\n{script}"

    return {
        "post_title": title,
        "slug": slug,
        "focus_keyword": str(result["focus_keyword"]).strip(),
        "meta_description": meta,
        "excerpt": excerpt,
        "html_content": html,
        "faq_schema_json_ld": result["faq_schema_json_ld"],
        "faq_script": script,
    }


def build_user_prompt(raw_text: str, internal_links: list[dict] | None = None) -> str:
    links_block = "None supplied — use no internal links."
    if internal_links:
        lines = [
            f'- "{p.get("title", "")}" — {p.get("link", "")}'
            for p in internal_links[:10]
            if p.get("link")
        ]
        links_block = "\n".join(lines) if lines else "None supplied — use no internal links."
    return (
        "Existing posts (for internal links — use 2-3 naturally, "
        "only if genuinely relevant):\n"
        f"{links_block}\n\n"
        "Raw notes / rough draft to optimise:\n"
        f"{raw_text.strip()}"
    )


def _call_anthropic(cfg: LLMConfig, user_prompt: str) -> dict:
    import anthropic

    client = anthropic.Anthropic(api_key=cfg.api_key)
    message = client.messages.create(
        model=cfg.model,
        max_tokens=4096,
        system=SYSTEM_PROMPT,
        messages=[{"role": "user", "content": user_prompt}],
    )
    text = "".join(
        block.text for block in message.content if getattr(block, "type", "") == "text"
    )
    return parse_llm_json(text)


def _call_openai(cfg: LLMConfig, user_prompt: str) -> dict:
    from openai import OpenAI

    client = OpenAI(api_key=cfg.api_key)
    response = client.chat.completions.create(
        model=cfg.model,
        response_format={"type": "json_object"},
        messages=[
            {"role": "system", "content": SYSTEM_PROMPT},
            {"role": "user", "content": user_prompt},
        ],
        temperature=0.4,
    )
    return parse_llm_json(response.choices[0].message.content or "")


def optimize_content(
    raw_text: str, internal_links: list[dict] | None = None
) -> dict:
    """Run the full SEO/GEO optimisation. Returns the validated dict."""
    if not raw_text or not raw_text.strip():
        raise ValueError("No content supplied — paste notes or a draft first.")
    if len(raw_text.strip()) < 50:
        raise ValueError("Content is very short (< 50 characters). Add more detail for a useful post.")
    cfg = LLMConfig.from_env()
    user_prompt = build_user_prompt(raw_text, internal_links)
    if cfg.provider == "anthropic":
        raw_result = _call_anthropic(cfg, user_prompt)
    else:
        raw_result = _call_openai(cfg, user_prompt)
    return validate_and_normalize(raw_result)


# --- Sample output (for UI preview / tests only — never sent to WordPress) ---
SAMPLE_RESULT = {
    "post_title": "How to Start a Morning Routine That Actually Sticks",
    "slug": "morning-routine-that-sticks",
    "focus_keyword": "morning routine",
    "meta_description": "Build a morning routine that actually sticks with small, science-backed habits. Learn the exact steps to start tomorrow and stay consistent for good.",
    "excerpt": "A good morning routine is built on tiny, repeatable habits, not willpower. This guide shows you how to design one that fits your real life.",
    "html_content": (
        "<p>Most morning routines fail because they try to change everything at once. "
        "Start with one tiny habit and let it grow.</p>"
        '<div class="key-takeaways"><h2>Key Takeaways</h2><ul>'
        "<li>Start with one 5-minute habit, not a full routine.</li>"
        "<li>Attach the new habit to something you already do.</li>"
        "<li>Prepare the night before so mornings need no willpower.</li>"
        "</ul></div>"
        "<h2>What Is a Morning Routine That Actually Sticks?</h2>"
        "<p><strong>A morning routine that sticks is a small set of repeatable habits, "
        "anchored to things you already do, that you can complete even on a busy day "
        "without relying on motivation or willpower to get started.</strong></p>"
        "<p>Keep it short at first. Two or three steps are enough to build momentum.</p>"
        "<h2>How Do You Start a Morning Routine Tomorrow?</h2>"
        "<p><strong>Pick one habit, prepare for it tonight, and do it right after an "
        "existing habit tomorrow morning, such as drinking water after brushing your "
        "teeth, then track it with a simple tick on a calendar.</strong></p>"
        "<p>Do not add a second habit until the first feels automatic.</p>"
        "<h2>Frequently Asked Questions</h2>"
        "<h3>How long does it take to build a morning routine?</h3>"
        "<p>Most people need two to four weeks of consistent practice before a new "
        "morning habit feels automatic.</p>"
    ),
    "faq_schema_json_ld": {
        "@context": "https://schema.org",
        "@type": "FAQPage",
        "mainEntity": [
            {
                "@type": "Question",
                "name": "How long does it take to build a morning routine?",
                "acceptedAnswer": {"@type": "Answer", "text": "Most people need two to four weeks of consistent practice before a new morning habit feels automatic."},
            }
        ],
    },
}
