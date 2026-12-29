"""Playwright scraper for GSTZen Public GSTIN Validator."""

from __future__ import annotations

import http.cookiejar
import json
import os
import re
import urllib.parse
import urllib.request
from typing import Any

from playwright.sync_api import Page, TimeoutError as PlaywrightTimeoutError, sync_playwright

GSTZEN_URL = "https://my.gstzen.in/p/gstin-validator/home/free/"
GSTZEN_VALIDATE_API = "https://my.gstzen.in/api/v1/publicutil/gstin-validator/validate"

# Default headless mode; set PLAYWRIGHT_HEADLESS=false to watch the browser visually.
DEFAULT_HEADLESS = os.getenv("PLAYWRIGHT_HEADLESS", "true").strip().lower() != "false"

POPUP_CLOSE_SELECTOR = (
    '#zpspb-pst-popup-container [aria-label="close"], '
    '#zpspb-pst-popup-container [role="button"]:has-text("×"), '
    '[aria-label="close"]'
)


def _dismiss_ad_popup(page: Page, wait_ms: int = 4500) -> bool:
    """Wait briefly for the GSTZen ad popup and close it if visible."""
    close_btn = page.locator(POPUP_CLOSE_SELECTOR).first
    try:
        close_btn.wait_for(state="visible", timeout=wait_ms)
        close_btn.click()
        page.wait_for_timeout(300)
        return True
    except PlaywrightTimeoutError:
        return False
    except Exception:
        return False


def _dismiss_cookie_banner(page: Page) -> None:
    """Dismiss the GDPR cookie banner if it is visible so it cannot overlap controls."""
    try:
        accept_btn = (
            page.locator("#gdpr_banner button, #gdpr_banner [role='button']")
            .filter(has_text=re.compile(r"Accept|Use Essential", re.I))
            .first
        )
        if accept_btn.count() and accept_btn.is_visible():
            accept_btn.click()
            page.wait_for_timeout(200)
    except Exception:
        pass


def _extract_rejection_reason(card_text: str) -> str:
    """Extract GSTZen's client-side validation error message from the lookup card."""
    lines = [line.strip() for line in card_text.splitlines() if line.strip()]
    for line in lines:
        if any(
            phrase in line.lower()
            for phrase in ("check digit", "characters", "invalid", "not a valid gstin")
        ):
            if "left out" not in line.lower():
                return line
    for line in lines:
        if "not a valid gstin" in line.lower():
            return line
    return "GSTZen rejected the entered GSTIN format."


def _http_fallback_lookup(cleaned: str) -> dict[str, Any]:
    """Fallback direct lookup if Playwright browser binary cannot launch on the host."""
    cj = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
    opener.addheaders = [
        (
            "User-Agent",
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
            "(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        )
    ]

    with opener.open(GSTZEN_URL, timeout=15):
        pass

    csrf_token = ""
    for cookie in cj:
        if cookie.name == "csrftoken":
            csrf_token = cookie.value
            break

    data = urllib.parse.urlencode({"text": cleaned, "validator": "free"}).encode()
    req = urllib.request.Request(
        GSTZEN_VALIDATE_API,
        data=data,
        headers={
            "Content-Type": "application/x-www-form-urlencoded",
            "Accept": "application/json, text/plain, */*",
            "Origin": "https://my.gstzen.in",
            "Referer": GSTZEN_URL,
            "X-CSRFToken": csrf_token,
        },
        method="POST",
    )
    with opener.open(req, timeout=15) as resp:
        payload = json.loads(resp.read().decode("utf-8"))

    rows = []
    for item in payload.get("results", []):
        is_valid = bool(item.get("valid"))
        legal_name = (item.get("legal_name") or "").strip()
        if not legal_name and not is_valid:
            legal_name = "Read on lookup"
        rows.append(
            {
                "gstin": (item.get("input") or "").strip(),
                "legal_name": legal_name,
                "format_check": "Valid" if is_valid else "Invalid",
            }
        )

    if not rows:
        return {
            "ok": False,
            "gstin": cleaned,
            "legal_name": None,
            "format_check": "Unknown",
            "ad_closed": False,
            "source_url": GSTZEN_URL,
            "results": [],
            "error": "No result rows were returned by GSTZen.",
        }

    primary = rows[0]
    if primary["format_check"] != "Valid" and len(rows) == 1:
        return {
            "ok": False,
            "gstin": primary["gstin"],
            "legal_name": None,
            "format_check": "Invalid",
            "ad_closed": False,
            "source_url": GSTZEN_URL,
            "results": rows,
            "error": "Invalid GSTIN format or check digit.",
        }

    return {
        "ok": True,
        "gstin": primary["gstin"],
        "legal_name": primary["legal_name"],
        "format_check": primary["format_check"],
        "ad_closed": False,
        "source_url": GSTZEN_URL,
        "results": rows,
        "error": None,
    }


def lookup_gstin(gstin_input: str, headless: bool | None = None) -> dict[str, Any]:
    """Open GSTZen free GSTIN validator, close the ad popup, search GSTIN, and scrape Legal Name."""
    cleaned = gstin_input.strip().upper()
    if not cleaned:
        raise ValueError("Please enter a valid GSTIN number.")

    use_headless = DEFAULT_HEADLESS if headless is None else headless

    try:
        with sync_playwright() as p:
            browser = p.chromium.launch(headless=use_headless)
            context = browser.new_context(viewport={"width": 1280, "height": 800})
            page = context.new_page()

            try:
                page.goto(GSTZEN_URL, wait_until="domcontentloaded", timeout=30000)

                textarea = page.locator("#gstin-input")
                textarea.wait_for(state="visible", timeout=15000)

                # Close the promotional ad popup when it appears after page load.
                ad_closed = _dismiss_ad_popup(page, wait_ms=5000)
                _dismiss_cookie_banner(page)

                textarea.fill(cleaned)
                page.wait_for_timeout(400)

                # Guard against a late-rendering popup before clicking submit.
                if _dismiss_ad_popup(page, wait_ms=400):
                    ad_closed = True

                card = textarea.locator("xpath=ancestor::div[@data-slot='card']")
                submit_btn = card.locator("button", has_text=re.compile(r"Look up", re.I)).first
                submit_btn.wait_for(state="visible", timeout=10000)

                if submit_btn.is_disabled():
                    reason = _extract_rejection_reason(card.inner_text())
                    return {
                        "ok": False,
                        "gstin": cleaned,
                        "legal_name": None,
                        "format_check": "Invalid",
                        "ad_closed": ad_closed,
                        "source_url": GSTZEN_URL,
                        "results": [],
                        "error": reason,
                    }

                try:
                    submit_btn.click(timeout=5000)
                except PlaywrightTimeoutError:
                    if _dismiss_ad_popup(page, wait_ms=1000):
                        ad_closed = True
                    _dismiss_cookie_banner(page)
                    submit_btn.click(timeout=10000)

                rows_locator = page.locator("table tbody tr")
                rows_locator.first.wait_for(state="visible", timeout=20000)

                scraped_rows: list[dict[str, str]] = []
                for idx in range(rows_locator.count()):
                    cells = rows_locator.nth(idx).locator("td")
                    if cells.count() >= 3:
                        row_gstin = cells.nth(0).inner_text().strip()
                        row_legal_name = cells.nth(1).inner_text().strip()
                        row_status = cells.nth(2).inner_text().strip()
                        scraped_rows.append(
                            {
                                "gstin": row_gstin,
                                "legal_name": row_legal_name,
                                "format_check": row_status,
                            }
                        )

                if not scraped_rows:
                    return {
                        "ok": False,
                        "gstin": cleaned,
                        "legal_name": None,
                        "format_check": "Unknown",
                        "ad_closed": ad_closed,
                        "source_url": GSTZEN_URL,
                        "results": [],
                        "error": "No result rows were returned by GSTZen.",
                    }

                primary = scraped_rows[0]
                return {
                    "ok": True,
                    "gstin": primary["gstin"],
                    "legal_name": primary["legal_name"],
                    "format_check": primary["format_check"],
                    "ad_closed": ad_closed,
                    "source_url": GSTZEN_URL,
                    "results": scraped_rows,
                    "error": None,
                }
            finally:
                context.close()
                browser.close()
    except Exception as exc:
        if "Executable doesn't exist" in str(exc) or "browser" in str(exc).lower():
            return _http_fallback_lookup(cleaned)
        raise
