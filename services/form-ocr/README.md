# Form Builder Scan OCR (legacy parity)

FastAPI service used by public form **Scan**:

`POST /process-ocr-updated/` → `{ "ocr_text": "..." }`

Laravel posts the captured/uploaded image here (`FORM_OCR_PYTHON_URL`), then maps OCR text to form fields with the tenant OpenAI key.

## Requirements

- Python 3.10+
- System package: `tesseract-ocr` (and language data, usually `eng`)

```bash
# macOS
brew install tesseract

# Debian/Ubuntu
sudo apt-get install -y tesseract-ocr
```

## Run locally

```bash
cd services/form-ocr
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
uvicorn app:app --host 0.0.0.0 --port 5000
```

Set in app `.env`:

```env
FORM_OCR_PYTHON_URL=http://127.0.0.1:5000/process-ocr-updated/
```

## Production

Point `FORM_OCR_PYTHON_URL` at this service (or the existing legacy host that still exposes `/process-ocr-updated/`).

Also ensure each tenant has an OpenAI key under **AI Settings** (`openai_api_key`).

## Health

`GET /health` → `{ "ok": true }`
