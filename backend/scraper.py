"""Fast GSTZen Public GSTIN Validator scraper (HTTP-first with Playwright fallback)."""

from __future__ import annotations

import http.cookiejar
import json
import os
import re
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any

from playwright.sync_api import Page, TimeoutError as PlaywrightTimeoutError, sync_playwright

GSTZEN_URL = "https://my.gstzen.in/p/gstin-validator/home/free/"
GSTZEN_VALIDATE_API = "https://my.gstzen.in/api/v1/publicutil/gstin-validator/validate"
MAX_BATCH_SIZE = 500
HTTP_TIMEOUT_SEC = 12
SESSION_TTL_SEC = 600  # Reuse CSRF session for 10 minutes for sub-second lookups

# Default headless mode; set PLAYWRIGHT_HEADLESS=false to watch the browser visually.
DEFAULT_HEADLESS = os.getenv("PLAYWRIGHT_HEADLESS", "true").strip().lower() != "false"
# "auto" = fast HTTP-first with Playwright fallback; "playwright" = always use browser.
SCRAPER_MODE = os.getenv("SCRAPER_MODE", "auto").strip().lower()

GSTIN_CHARSET = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ"
GSTIN_REGEX = re.compile(r"^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$")

POPUP_CLOSE_SELECTOR = (
    '#zpspb-pst-popup-container [aria-label="close"], '
    '#zpspb-pst-popup-container [role="button"]:has-text("×"), '
    '[aria-label="close"]'
)

_session_lock = threading.Lock()
_cached_opener: urllib.request.OpenerDirector | None = None
_cached_csrf: str = ""
_cached_at: float = 0.0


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


def _gstin_validation_error(gstin: str) -> str | None:
    """Return a clear format/check-digit error message if GSTIN is invalid, else None."""
    if len(gstin) != 15:
        return f"GSTIN must be 15 characters long (got {len(gstin)})."
    if not GSTIN_REGEX.match(gstin):
        return "Invalid GSTIN format."
    total = 0
    for i, ch in enumerate(gstin[:14]):
        val = GSTIN_CHARSET.index(ch)
        factor = 2 if i % 2 == 1 else 1
        prod = val * factor
        total += (prod // 36) + (prod % 36)
    expected = GSTIN_CHARSET[(36 - (total % 36)) % 36]
    if expected != gstin[14]:
        return f"The check digit should be {expected}, not {gstin[14]}."
    return None


def _get_http_session(force_refresh: bool = False) -> tuple[urllib.request.OpenerDirector, str]:
    """Get or refresh a cached GSTZen HTTP session with CSRF token."""
    global _cached_opener, _cached_csrf, _cached_at

    with _session_lock:
        now = time.monotonic()
        if (
            not force_refresh
            and _cached_opener is not None
            and _cached_csrf
            and (now - _cached_at) < SESSION_TTL_SEC
        ):
            return _cached_opener, _cached_csrf

        cj = http.cookiejar.CookieJar()
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
        opener.addheaders = [
            (
                "User-Agent",
                "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
                "(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
            )
        ]

        with opener.open(GSTZEN_URL, timeout=HTTP_TIMEOUT_SEC) as resp:
            resp.read(1024)

        csrf_token = ""
        for cookie in cj:
            if cookie.name == "csrftoken":
                csrf_token = cookie.value
                break

        _cached_opener = opener
        _cached_csrf = csrf_token
        _cached_at = time.monotonic()
        return opener, csrf_token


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


def _http_lookup_batch(tokens: list[str]) -> list[dict[str, str]]:
    """Fast direct HTTP lookup for a batch of up to 500 GSTINs (typically 1-3s)."""
    for attempt in range(2):
        opener, csrf_token = _get_http_session(force_refresh=(attempt > 0))
        data = urllib.parse.urlencode(
            {"text": "\n".join(tokens), "validator": "free"}
        ).encode()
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
        try:
            with opener.open(req, timeout=HTTP_TIMEOUT_SEC) as resp:
                payload = json.loads(resp.read().decode("utf-8"))
            return _normalize_api_rows(payload)
        except urllib.error.HTTPError as exc:
            if exc.code in (401, 403) and attempt == 0:
                continue
            raise
    raise RuntimeError("Failed to query GSTZen API after session refresh.")


def _dismiss_ad_popup(page: Page, wait_ms: int = 2000) -> bool:
    """Wait briefly for the GSTZen ad popup and close it if visible."""
    close_btn = page.locator(POPUP_CLOSE_SELECTOR).first
    try:
        close_btn.wait_for(state="visible", timeout=wait_ms)
        close_btn.click()
        page.wait_for_timeout(200)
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
            page.wait_for_timeout(150)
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


def _playwright_lookup_batch(
    tokens: list[str], use_headless: bool
) -> tuple[list[dict[str, str]], bool, str | None]:
    """Run Playwright automation on GSTZen for a batch of up to 500 GSTINs."""
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=use_headless)
        context = browser.new_context(viewport={"width": 1280, "height": 800})
        page = context.new_page()

        # Block heavy assets/ads so page loads fast
        page.route(
            "**/*",
            lambda route: route.abort()
            if route.request.resource_type in ("image", "media", "font", "stylesheet")
            else route.continue_(),
        )

        try:
            page.goto(GSTZEN_URL, wait_until="domcontentloaded", timeout=15000)

            textarea = page.locator("#gstin-input")
            textarea.wait_for(state="visible", timeout=10000)

            ad_closed = _dismiss_ad_popup(page, wait_ms=1500)
            _dismiss_cookie_banner(page)

            textarea.fill("\n".join(tokens))
            page.wait_for_timeout(300)

            card = textarea.locator("xpath=ancestor::div[@data-slot='card']")
            submit_btn = card.locator("button", has_text=re.compile(r"Look up", re.I)).first
            submit_btn.wait_for(state="visible", timeout=8000)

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
                    timeout=15000,
                ) as resp_info:
                    submit_btn.click(timeout=5000)
                captured_payload = resp_info.value.json()
            except Exception:
                captured_payload = None

            if captured_payload and isinstance(captured_payload.get("results"), list):
                return _normalize_api_rows(captured_payload), ad_closed, None

            rows_locator = page.locator("table tbody tr")
            rows_locator.first.wait_for(state="visible", timeout=12000)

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
        local_err = _gstin_validation_error(primary["gstin"])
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
            "error": error or local_err or "Invalid GSTIN format or check digit.",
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


def lookup_gstin(
    gstin_input: str | list[str], headless: bool | None = None
) -> dict[str, Any]:
    """Look up a single GSTIN or a bulk list of GSTINs from GSTZen."""
    tokens = parse_gstin_list(gstin_input)
    if not tokens:
        raise ValueError("Please enter at least one valid GSTIN number.")

    use_headless = DEFAULT_HEADLESS if headless is None else headless
    force_playwright = SCRAPER_MODE == "playwright" or headless is False
    all_rows: list[dict[str, str]] = []
    any_ad_closed = False
    last_error: str | None = None

    for i in range(0, len(tokens), MAX_BATCH_SIZE):
        batch = tokens[i : i + MAX_BATCH_SIZE]
        if not force_playwright:
            try:
                all_rows.extend(_http_lookup_batch(batch))
                continue
            except Exception:
                pass

        batch_rows, ad_closed, batch_error = _playwright_lookup_batch(
            batch, use_headless
        )
        any_ad_closed = any_ad_closed or ad_closed
        if batch_error:
            last_error = batch_error
        all_rows.extend(batch_rows)

    return _build_response(tokens, all_rows, ad_closed=any_ad_closed, error=last_error)
