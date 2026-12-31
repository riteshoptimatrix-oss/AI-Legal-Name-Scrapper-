"""FastAPI server exposing single and bulk GSTIN lookup endpoints."""

from __future__ import annotations

import os
from pathlib import Path
from typing import Any

import uvicorn
from fastapi import FastAPI, HTTPException, Query
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import FileResponse
from pydantic import BaseModel, Field
from starlette.concurrency import run_in_threadpool

from scraper import lookup_gstin, parse_gstin_list

BASE_DIR = Path(__file__).resolve().parent.parent
INDEX_HTML_PATH = BASE_DIR / "index.html"

app = FastAPI(
    title="GSTIN Legal Name Scraper API",
    description="Scrapes Legal Name for single or bulk GSTINs from GSTZen using Playwright.",
    version="2.0.0",
)

app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=False,
    allow_methods=["*"],
    allow_headers=["*"],
)


class LookupRequest(BaseModel):
    """Request body for single or bulk GSTIN lookup."""

    gstin: str | None = Field(
        default=None,
        description="Single 15-character GSTIN or newline/comma-separated list",
    )
    gstins: list[str] | None = Field(
        default=None,
        description="Optional list of GSTIN strings for bulk lookup",
    )
    headless: bool | None = Field(
        default=None,
        description="Optional override for browser headless mode",
    )


async def _execute_lookup(
    gstin_input: str | list[str], headless: bool | None = None
) -> dict[str, Any]:
    """Run synchronous Playwright scraper safely inside a worker thread."""
    tokens = parse_gstin_list(gstin_input)
    if not tokens:
        raise HTTPException(status_code=400, detail="GSTIN cannot be empty.")

    try:
        return await run_in_threadpool(lookup_gstin, tokens, headless)
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc
    except Exception as exc:
        raise HTTPException(
            status_code=502,
            detail=f"Failed to scrape GSTZen: {exc}",
        ) from exc


@app.get("/", include_in_schema=False)
def serve_frontend() -> FileResponse:
    """Serve the root index.html page."""
    if not INDEX_HTML_PATH.exists():
        raise HTTPException(status_code=404, detail="index.html not found.")
    return FileResponse(INDEX_HTML_PATH)


@app.get("/logo.png", include_in_schema=False)
def serve_logo() -> FileResponse:
    """Serve the full OptiMatrix logo."""
    logo_file = BASE_DIR / "logo.png"
    if not logo_file.exists():
        raise HTTPException(status_code=404, detail="logo.png not found.")
    return FileResponse(logo_file)


@app.get("/logo_mark.png", include_in_schema=False)
def serve_logo_mark() -> FileResponse:
    """Serve the OptiMatrix icon mark."""
    mark_file = BASE_DIR / "logo_mark.png"
    if not mark_file.exists():
        raise HTTPException(status_code=404, detail="logo_mark.png not found.")
    return FileResponse(mark_file)


@app.get("/health")
def health_check() -> dict[str, str]:
    """Simple health probe for the frontend status indicator."""
    return {"status": "ok"}


@app.post("/api/lookup")
async def lookup_post(payload: LookupRequest) -> dict[str, Any]:
    """Look up single or bulk GSTIN legal names via POST JSON payload."""
    raw_input: str | list[str] = payload.gstins if payload.gstins else (payload.gstin or "")
    return await _execute_lookup(raw_input, payload.headless)


@app.post("/api/bulk-lookup")
async def bulk_lookup_post(payload: LookupRequest) -> dict[str, Any]:
    """Alias endpoint for bulk GSTIN lookup."""
    raw_input: str | list[str] = payload.gstins if payload.gstins else (payload.gstin or "")
    return await _execute_lookup(raw_input, payload.headless)


@app.get("/api/lookup")
async def lookup_get(
    gstin: str = Query(..., min_length=1, description="Single or comma/newline-separated GSTINs"),
    headless: bool | None = Query(default=None),
) -> dict[str, Any]:
    """Look up GSTIN legal name(s) via GET query parameter."""
    return await _execute_lookup(gstin, headless)


if __name__ == "__main__":
    host = os.getenv("HOST", "0.0.0.0")
    port = int(os.getenv("PORT", "6141"))
    uvicorn.run("main:app", host=host, port=port)
