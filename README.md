# GSTIN Legal Name Search

A full-stack GSTIN Legal Name lookup tool available in both **Python (FastAPI + Playwright)** and **PHP 7.4 (pure HTTP cURL, shared-hosting ready)**.

## Features

- **Search-Only UI (`index.html` & `php74/index.html`):** Clean GSTIN input, Legal Name card with one-click copy, format check status, and response timer.
- **Validation Error Reporting:** Validates 15-character GSTIN format and Mod-36 check digits (e.g., `"The check digit should be 2, not 9."`).
- **Python Backend (`backend/`):** FastAPI + Playwright automation opening `https://my.gstzen.in/p/gstin-validator/home/free/`, dismissing popups, searching GSTINs, and scraping Legal Name.
- **PHP 7.4 Backend (`php74/`):** Pure PHP 7.4 HTTP scraper using `cURL` (no Chrome binary, no Playwright, no `exec`/`shell_exec` required—works on shared Linux hosting).

## Project Structure

```text
GSTIN Scrapper/
├── backend/
│   ├── main.py              # FastAPI server and API endpoints
│   ├── scraper.py           # Playwright automation for GSTZen
│   └── requirements.txt     # Python dependencies (fastapi, uvicorn, playwright)
├── php74/
│   ├── api.php              # PHP 7.4 JSON API endpoint
│   ├── scraper.php          # Pure PHP 7.4 cURL scraper (shared-hosting safe)
│   ├── router.php           # Built-in PHP server router
│   ├── index.html           # PHP 7.4 search-only UI
│   └── README.md            # PHP 7.4 deployment & API guide
├── index.html               # FastAPI search-only UI
├── .gitignore
└── README.md
```

## Option 1: Run Python Backend (`backend/`)

```powershell
python -m venv backend\myenv
.\backend\myenv\Scripts\Activate.ps1
pip install -r backend\requirements.txt
playwright install chromium
.\backend\myenv\Scripts\python.exe -m uvicorn main:app --app-dir backend --host 127.0.0.1 --port 8000
```

Open [http://127.0.0.1:8000/](http://127.0.0.1:8000/).

## Option 2: Run PHP 7.4 Backend (`php74/`)

Works on shared Linux hosting (upload `php74/` directly) or locally via PHP built-in server:

```powershell
php -S 127.0.0.1:8001 -t php74 php74/router.php
```

Open [http://127.0.0.1:8001/](http://127.0.0.1:8001/).

## API Reference

- `GET /health` (Python) or `GET /api.php?action=health` (PHP)
- `POST /api/lookup` (Python) or `POST /api.php` (PHP) with JSON `{"gstin": "24AAXFT8617P1Z2"}`
- `GET /api/lookup?gstin=24AAXFT8617P1Z2` (Python) or `GET /api.php?gstin=24AAXFT8617P1Z2` (PHP)
