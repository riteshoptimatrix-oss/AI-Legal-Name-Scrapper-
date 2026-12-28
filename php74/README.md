# PHP 7.4 GSTIN Legal Name Scraper

Pure **PHP 7.4** implementation matching the Python FastAPI + Playwright scraper, with **zero external Composer dependencies**. It launches local Chrome / Chromium / Edge directly via the Chrome DevTools Protocol (CDP), opens `https://my.gstzen.in/p/gstin-validator/home/free/`, closes the ad popup, submits the GSTIN, and scrapes the Legal Name.

## Files

- `scraper.php` — Pure PHP 7.4 CDP WebSocket client, browser launcher, popup handler, and GSTIN scraper (`lookup_gstin()`).
- `api.php` — JSON API endpoint (`GET ?action=health`, `GET ?gstin=...`, `POST` JSON payload).
- `router.php` — Router for PHP's built-in server supporting `/`, `/health`, `/api/lookup`, and `/api.php`.
- `index.html` — Frontend UI connected to `api.php`.

## Requirements

- PHP 7.4+ (with standard `json`, `pcre`, and `curl` or `allow_url_fopen`)
- Chrome, Chromium, or Microsoft Edge installed locally (or set `BROWSER_PATH` env var)

## Run with PHP Built-in Server

From the project root:

```powershell
php -S 127.0.0.1:8001 -t php74 php74/router.php
```

Open [http://127.0.0.1:8001/](http://127.0.0.1:8001/) in your browser.

## Run on XAMPP / Apache

Copy the `php74/` folder into `htdocs/` and visit `http://localhost/php74/`.

## API Examples

- Health check: `GET http://127.0.0.1:8001/health` or `GET http://127.0.0.1:8001/api.php?action=health`
- Lookup (POST):

```json
POST http://127.0.0.1:8001/api/lookup
Content-Type: application/json

{
  "gstin": "24AAXFT8617P1Z2",
  "headless": true
}
```

- Lookup (GET): `GET http://127.0.0.1:8001/api.php?gstin=24AAXFT8617P1Z2`
