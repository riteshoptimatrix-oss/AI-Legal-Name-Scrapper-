# GSTIN Legal Name Scraper

A full-stack **FastAPI + Playwright** web app that looks up Indian GSTIN numbers using the public [GSTZen GSTIN Validator](https://my.gstzen.in/p/gstin-validator/home/free/), automatically closes the promotional ad popup, submits the GSTIN, scrapes the **Legal Name** and validation status, and displays the result in a clean web UI (`index.html`).

## Features

- **Automated Playwright Scraping:** Opens `https://my.gstzen.in/p/gstin-validator/home/free/`, dismisses the Zoho PageSense ad popup and cookie banner, enters the GSTIN into `#gstin-input`, triggers lookup, and extracts **GSTIN**, **Legal Name**, and **Format Check** from the result table.
- **Validation Error Forwarding:** Captures GSTZen's client-side rejection reasons (such as invalid length or wrong check digit) and displays them in the UI.
- **FastAPI Backend:** Exposes `POST /api/lookup`, `GET /api/lookup`, `GET /health`, and serves `index.html` at `GET /` with CORS enabled.
- **Clean Frontend (`index.html`):** Includes a one-click sample GSTIN (`24AAXFT8617P1Z2`), live loading timer, one-click Legal Name copy button, visible/headless browser toggle, backend status indicator, and `localStorage` lookup history.
- **Works Standalone or Hosted:** `index.html` works directly via `http://127.0.0.1:8000/` or when opened from the filesystem (`file://`) / Live Server.

## Project Structure

```text
GSTIN Scrapper/
├── backend/
│   ├── main.py              # FastAPI server and API endpoints
│   ├── scraper.py           # Playwright automation for GSTZen
│   └── requirements.txt     # Python dependencies (fastapi, uvicorn, playwright)
├── index.html               # Frontend UI
├── .gitignore
└── README.md
```

## Setup & Installation

### 1. Clone the Repository

```bash
git clone <your-repo-url>
cd "GSTIN Scrapper"
```

### 2. Create a Virtual Environment & Install Dependencies

**Windows (PowerShell):**

```powershell
python -m venv backend\myenv
.\backend\myenv\Scripts\Activate.ps1
pip install -r backend\requirements.txt
playwright install chromium
```

**macOS / Linux:**

```bash
python3 -m venv backend/myenv
source backend/myenv/bin/activate
pip install -r backend/requirements.txt
playwright install chromium
```

## Running the App

Start the FastAPI backend from the project root:

**Windows (PowerShell):**

```powershell
.\backend\myenv\Scripts\python.exe -m uvicorn main:app --app-dir backend --host 127.0.0.1 --port 8000
```

**macOS / Linux:**

```bash
./backend/myenv/bin/python -m uvicorn main:app --app-dir backend --host 127.0.0.1 --port 8000
```

Then open [http://127.0.0.1:8000/](http://127.0.0.1:8000/) in your browser (or open `index.html` directly while the backend is running on port `8000`).

### Optional: Watch Browser Window (Non-Headless Mode)

Playwright runs headless by default. To watch Chromium open and perform the steps visually:

- Check **Show Playwright browser window** in `index.html`, **or**
- Set `PLAYWRIGHT_HEADLESS=false` before starting the server:

```powershell
$env:PLAYWRIGHT_HEADLESS="false"
.\backend\myenv\Scripts\python.exe -m uvicorn main:app --app-dir backend --host 127.0.0.1 --port 8000
```

## API Reference

### `GET /health`

Health check used by the frontend status badge.

```json
{
  "status": "ok"
}
```

### `POST /api/lookup`

Request body:

```json
{
  "gstin": "24AAXFT8617P1Z2",
  "headless": true
}
```

Example response (valid GSTIN):

```json
{
  "ok": true,
  "gstin": "24AAXFT8617P1Z2",
  "legal_name": "THE GR GROUP",
  "format_check": "Valid",
  "ad_closed": true,
  "source_url": "https://my.gstzen.in/p/gstin-validator/home/free/",
  "results": [
    {
      "gstin": "24AAXFT8617P1Z2",
      "legal_name": "THE GR GROUP",
      "format_check": "Valid"
    }
  ],
  "error": null
}
```

Example response (invalid check digit):

```json
{
  "ok": false,
  "gstin": "24AAXFT8617P1Z9",
  "legal_name": null,
  "format_check": "Invalid",
  "ad_closed": true,
  "source_url": "https://my.gstzen.in/p/gstin-validator/home/free/",
  "results": [],
  "error": "The check digit should be 2, not 9."
}
```

### `GET /api/lookup?gstin=24AAXFT8617P1Z2`

Convenience `GET` endpoint with optional `headless` query parameter (`true` / `false`).
