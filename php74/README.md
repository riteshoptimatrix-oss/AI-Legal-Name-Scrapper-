# PHP 7.4 GSTIN Legal Name Search

Pure **PHP 7.4** implementation with **zero external Composer dependencies** and **no Chrome / Playwright / `exec` requirement** — works out of the box on shared Linux hosting (cPanel/Apache) as well as local PHP development servers.

## Files

- `scraper.php` — Pure PHP 7.4 HTTP scraper using `cURL` (with PHP stream wrapper fallback) and local Mod-36 GSTIN check-digit validation (`lookup_gstin()`).
- `api.php` — JSON API endpoint (`GET ?action=health`, `GET ?gstin=...`, `POST` JSON payload).
- `router.php` — Router for PHP's built-in server supporting `/`, `/health`, `/api/lookup`, and `/api.php`.
- `index.html` — Search-only frontend UI connected to `api.php`.

## Requirements

- PHP 7.4+ (with `json`, `pcre`, and `curl` or `allow_url_fopen`)
- No browser binary or `exec()` / `shell_exec()` / `proc_open()` permissions needed

## Run on Shared Hosting / Apache / XAMPP

Upload the contents of `php74/` to your web root or folder (for example, `ppinds.in/`) and open `index.html` or call `api.php?gstin=24AAXFT8617P1Z2`.

## Run with PHP Built-in Server

From the project root:

```powershell
php -S 127.0.0.1:8001 -t php74 php74/router.php
```

Open [http://127.0.0.1:8001/](http://127.0.0.1:8001/) in your browser.

## API Examples

- Health check: `GET /api.php?action=health`
- Lookup (POST):

```json
POST /api.php
Content-Type: application/json

{
  "gstin": "24AAXFT8617P1Z2"
}
```

- Lookup (GET): `GET /api.php?gstin=24AAXFT8617P1Z2`
