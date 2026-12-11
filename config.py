"""Shared config loading for the Streamlit app.

Order of precedence (first set wins):
  1. Real environment variables / .env (local dev, Railway, Render, Docker)
  2. Streamlit Cloud secrets — root-level secrets are already exposed
     as environment variables by Streamlit Cloud, but this also copies
     any flat string values from st.secrets into os.environ as a
     fallback, so the app works even if a secret was pasted under a
     TOML section.

Keep this import-light and failure-proof: if Streamlit is not
installed or no secrets file exists, it silently does nothing.
"""
from __future__ import annotations

import os

from dotenv import load_dotenv


def load_config() -> None:
    load_dotenv()
    try:
        import streamlit as st

        secrets = st.secrets  # raises if no secrets file / not on Cloud
    except Exception:
        return
    try:
        items = list(secrets.items())
    except Exception:
        return
    for key, value in items:
        if isinstance(value, str) and key not in os.environ:
            os.environ[key] = value
        elif isinstance(value, dict):
            # Tolerate secrets pasted under a [section] in TOML.
            for sub_key, sub_value in value.items():
                if isinstance(sub_value, str) and sub_key not in os.environ:
                    os.environ[sub_key] = sub_value
