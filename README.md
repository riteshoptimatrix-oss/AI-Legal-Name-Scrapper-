# GSTIN Legal Name Search (Single & Bulk)

A full-stack GSTIN Legal Name lookup tool powered by **Python (FastAPI + Playwright)** with a single & bulk web UI (`index.html`).

## Features

- **Single & Bulk Lookup (`index.html`):** Paste 1 GSTIN or up to 500 GSTINs (newline, comma, or space-separated).
- **Live Client-Side Validation:** Instant Mod-36 check-digit & 15-character format counter (`pasted`, `unique & valid format`, `invalid format`).
- **Results Table & Export:** Search/filter (`All`, `Valid`, `Invalid`), pagination, one-click copy, and CSV export.
- **FastAPI + Playwright Backend (`backend/`):** Automates `https://my.gstzen.in/p/gstin-validator/home/free/` (with automatic HTTP fallback if Chromium is unavailable).

## Project Structure

```text
GSTIN Scrapper/
├── backend/
│   ├── main.py              # FastAPI server (default port 6141)
│   ├── scraper.py           # Playwright + HTTP fallback scraper for GSTZen
│   └── requirements.txt     # Python dependencies (fastapi, uvicorn, playwright)
├── index.html               # Single & Bulk frontend UI (configured for port 8980 -> 6141)
├── .gitignore
└── README.md
```

## Run Locally or on a Droplet

### 1. Setup Python Environment

```bash
python3 -m venv backend/myenv
source backend/myenv/bin/activate   # Windows: .\backend\myenv\Scripts\Activate.ps1
pip install -r backend/requirements.txt
playwright install chromium
```

### 2. Start Backend on Port `6141`

```bash
uvicorn main:app --app-dir backend --host 0.0.0.0 --port 6141
```

### 3. Start Frontend on Port `8980`

From the project root folder:

```bash
python3 -m http.server 8980 --bind 0.0.0.0
```

Open `http://<YOUR_SERVER_IP>:8980/` (or `http://127.0.0.1:8980/` locally).
The frontend automatically connects to `<YOUR_SERVER_IP>:6141`.

## API Reference

- `GET /health`
- `POST /api/lookup` (or `POST /api/bulk-lookup`) with:
  - Single: `{"gstin": "24AAXFT8617P1Z2"}`
  - Bulk string: `{"gstin": "09AAHFG2355H1ZD\n24AAXFT8617P1Z2"}`
  - Bulk array: `{"gstins": ["09AAHFG2355H1ZD", "24AAXFT8617P1Z2"]}`
- `GET /api/lookup?gstin=09AAHFG2355H1ZD,24AAXFT8617P1Z2`
