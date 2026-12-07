# Form Builder Scan (business card OCR)

Public forms include a **Scan** button (legacy parity):

1. Capture/upload a business card image  
2. Laravel posts to Python OCR (`FORM_OCR_PYTHON_URL` → `/process-ocr-updated/`)  
3. OCR text is mapped to form fields with the tenant’s **active AI provider** (OpenAI, Gemini, or Tittu)  
4. Fields auto-fill; user submits as usual  

## Configure

```env
FORM_OCR_PYTHON_URL=http://127.0.0.1:5000/process-ocr-updated/
FORM_OCR_TIMEOUT=15
```

Run the OCR service: see [`services/form-ocr/README.md`](../services/form-ocr/README.md).

Add an active key under **AI Settings** for whichever provider you use (OpenAI / Gemini / Tittu). Scan uses that same key — no separate OpenAI-only requirement.

## Example / demo link

Create (or refresh) a demo form for a tenant:

```bash
php artisan form-builder:scan-demo {tenant-id}
```

That prints a URL like:

```text
{APP_URL}/form/{tenant-id}/scan-demo
```

Open it → **Scan** → capture/upload a card → fields fill → **Submit**.

Requires `FORM_OCR_PYTHON_URL` + an active AI Settings key (OpenAI / Gemini / Tittu).
