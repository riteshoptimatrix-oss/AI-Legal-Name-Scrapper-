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
MAX_BATCH_SIZE = 500

# Default headless mode; set PLAYWRIGHT_HEADLESS=false to watch the browser visually.
DEFAULT_HEADLESS = os.getenv("PLAYWRIGHT_HEADLESS", "true").strip().lower() != "false"

POPUP_CLOSE_SELECTOR = (
    '#zpspb-pst-popup-container [aria-label="close"], '
    '#zpspb-pst-popup-container [role="button"]:has-text("×"), '
    '[aria-label="close"]'
)


def parse_gstin_list(raw_input: str | list[str]) -> list[str]:
    """Parse single or bulk GSTIN input (newlines, commas, spaces, semicolons) into unique uppercase tokens."""
    if isinstance(raw_input, list):
        joined = "\n".join(str(item) for item in raw_input)
    else:
        joined = str(raw_input or "")

    tokens = [tok.strip().upper() for tok in re.split(r"[\s,;]+", joined) if tok.strip()]
    seen: set[str] = set()
    unique: list[str] = []
    for tok in tokens:
        if tok not in seen:
            seen.add(tok)
            unique.append(tok)
    return unique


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


def _normalize_api_rows(payload: dict[str, Any]) -> list[dict[str, str]]:
    """Convert GSTZen JSON API results into normalized row dicts."""
    rows: list[dict[str, str]] = []
    for item in payload.get("results", []):
        is_valid = bool(item.get("valid"))
        legal_name = (item.get("legal_name") or "").strip()
        if not legal_name and not is_valid:
            legal_name = ""
        rows.append(
            {
                "gstin": (item.get("input") or "").strip().upper(),
                "legal_name": legal_name,
                "format_check": "Valid" if is_valid else "Invalid",
            }
        )
    return rows


def _build_response(
    tokens: list[str],
    rows: list[dict[str, str]],
    ad_closed: bool = False,
    error: str | None = None,
) -> dict[str, Any]:
    """Build a consistent single-and-bulk response payload."""
    is_bulk = len(tokens) > 1
    valid_count = sum(1 for r in rows if r["format_check"].lower() == "valid")
    invalid_count = len(rows) - valid_count

    if not rows:
        return {
            "ok": False,
            "is_bulk": is_bulk,
            "total_count": len(tokens),
            "valid_count": 0,
            "invalid_count": len(tokens),
            "gstin": tokens[0] if tokens else "",
            "legal_name": None,
            "format_check": "Unknown",
            "ad_closed": ad_closed,
            "source_url": GSTZEN_URL,
            "results": [],
            "error": error or "No result rows were returned by GSTZen.",
        }

    primary = rows[0]
    if not is_bulk and primary["format_check"].lower() != "valid":
        return {
            "ok": False,
            "is_bulk": False,
            "total_count": 1,
            "valid_count": 0,
            "invalid_count": 1,
            "gstin": primary["gstin"],
            "legal_name": None,
            "format_check": "Invalid",
            "ad_closed": ad_closed,
            "source_url": GSTZEN_URL,
            "results": rows,
            "error": error or "Invalid GSTIN format or check digit.",
        }

    return {
        "ok": True,
        "is_bulk": is_bulk,
        "total_count": len(rows),
        "valid_count": valid_count,
        "invalid_count": invalid_count,
        "gstin": primary["gstin"],
        "legal_name": primary["legal_name"] or None,
        "format_check": primary["format_check"],
        "ad_closed": ad_closed,
        "source_url": GSTZEN_URL,
        "results": rows,
        "error": error,
    }


def _http_fallback_batch(tokens: list[str]) -> list[dict[str, str]]:
    """Fallback direct HTTP lookup for a batch of up to 500 GSTINs."""
    cj = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
    opener.addheaders = [
        (
            "User-Agent",
            "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
            "(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        )
    ]

    with opener.open(GSTZEN_URL, timeout=20):
        pass

    csrf_token = ""
    for cookie in cj:
        if cookie.name == "csrftoken":
            csrf_token = cookie.value
            break

    data = urllib.parse.urlencode({"text": "\n".join(tokens), "validator": "free"}).encode()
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
    with opener.open(req, timeout=30) as resp:
        payload = json.loads(resp.read().decode("utf-8"))

    return _normalize_api_rows(payload)


def _playwright_lookup_batch(
    tokens: list[str], use_headless: bool
) -> tuple[list[dict[str, str]], bool, str | None]:
    """Run Playwright automation on GSTZen for a batch of up to 500 GSTINs."""
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=use_headless)
        context = browser.new_context(viewport={"width": 1280, "height": 800})
        page = context.new_page()

        try:
            page.goto(GSTZEN_URL, wait_until="domcontentloaded", timeout=30000)

            textarea = page.locator("#gstin-input")
            textarea.wait_for(state="visible", timeout=15000)

            ad_closed = _dismiss_ad_popup(page, wait_ms=5000)
            _dismiss_cookie_banner(page)

            textarea.fill("\n".join(tokens))
            page.wait_for_timeout(400)

            if _dismiss_ad_popup(page, wait_ms=400):
                ad_closed = True

            card = textarea.locator("xpath=ancestor::div[@data-slot='card']")
            submit_btn = card.locator("button", has_text=re.compile(r"Look up", re.I)).first
            submit_btn.wait_for(state="visible", timeout=10000)

            if submit_btn.is_disabled():
                reason = _extract_rejection_reason(card.inner_text())
                invalid_rows = [
                    {"gstin": tok, "legal_name": "", "format_check": "Invalid"}
                    for tok in tokens
                ]
                return invalid_rows, ad_closed, reason

            captured_payload: dict[str, Any] | None = None
            try:
                with page.expect_response(
                    lambda r: "/gstin-validator/validate" in r.url
                    and r.request.method == "POST",
                    timeout=30000,
                ) as resp_info:
                    try:
                        submit_btn.click(timeout=5000)
                    except PlaywrightTimeoutError:
                        if _dismiss_ad_popup(page, wait_ms=1000):
                            ad_closed = True
                        _dismiss_cookie_banner(page)
                        submit_btn.click(timeout=10000)
                captured_payload = resp_info.value.json()
            except Exception:
                captured_payload = None

            if captured_payload and isinstance(captured_payload.get("results"), list):
                return _normalize_api_rows(captured_payload), ad_closed, None

            # Fallback to DOM table scraping if API interception didn't capture JSON
            rows_locator = page.locator("table tbody tr")
            rows_locator.first.wait_for(state="visible", timeout=20000)

            scraped_rows: list[dict[str, str]] = []
            for idx in range(rows_locator.count()):
                cells = rows_locator.nth(idx).locator("td")
                if cells.count() >= 3:
                    scraped_rows.append(
                        {
                            "gstin": cells.nth(0).inner_text().strip().upper(),
                            "legal_name": cells.nth(1).inner_text().strip(),
                            "format_check": cells.nth(2).inner_text().strip(),
                        }
                    )

            return scraped_rows, ad_closed, None
        finally:
            context.close()
            browser.close()


def lookup_gstin(
    gstin_input: str | list[str], headless: bool | None = None
) -> dict[str, Any]:
    """Look up a single GSTIN or a bulk list of GSTINs from GSTZen."""
    tokens = parse_gstin_list(gstin_input)
    if not tokens:
        raise ValueError("Please enter at least one valid GSTIN number.")

    use_headless = DEFAULT_HEADLESS if headless is None else headless
    all_rows: list[dict[str, str]] = []
    any_ad_closed = False
    last_error: str | None = None

    for i in range(0, len(tokens), MAX_BATCH_SIZE):
        batch = tokens[i : i + MAX_BATCH_SIZE]
        try:
            batch_rows, ad_closed, batch_error = _playwright_lookup_batch(
                batch, use_headless
            )
            any_ad_closed = any_ad_closed or ad_closed
            if batch_error:
                last_error = batch_error
            all_rows.extend(batch_rows)
        except Exception as exc:
            if "Executable doesn't exist" in str(exc) or "browser" in str(exc).lower():
                all_rows.extend(_http_fallback_batch(batch))
            else:
                raise

    return _build_response(tokens, all_rows, ad_closed=any_ad_closed, error=last_error)
