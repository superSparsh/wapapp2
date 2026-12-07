"""
Minimal Form Builder Scan OCR API (legacy parity).

Endpoint: POST /process-ocr-updated/
Returns: { "ocr_text": "..." }
"""

from __future__ import annotations

import logging
import os
import shutil
import tempfile

from fastapi import FastAPI, File, UploadFile
from ocr_engine import perform_ocr

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s - %(levelname)s - %(message)s",
)

app = FastAPI(title="WapApp Form OCR", version="1.0.0")


@app.get("/health")
def health():
    return {"ok": True}


@app.post("/process-ocr-updated/")
async def process_ocr(image: UploadFile = File(...)):
    suffix = os.path.splitext(image.filename or "scan.jpg")[1] or ".jpg"
    temp_path = None

    try:
        with tempfile.NamedTemporaryFile(delete=False, suffix=suffix) as tmp:
            temp_path = tmp.name
            shutil.copyfileobj(image.file, tmp)

        ocr_text = perform_ocr(temp_path)
        return {"ocr_text": ocr_text}
    except Exception as exc:  # noqa: BLE001 - surface to API client
        logging.exception("OCR failed")
        return {"error": str(exc), "success": False}
    finally:
        if temp_path and os.path.exists(temp_path):
            os.remove(temp_path)
