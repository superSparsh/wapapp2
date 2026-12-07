# Form Builder Scan (business card OCR)

Public forms include a **Scan** button (legacy parity):

1. Capture/upload a business card image  
2. Laravel posts to Python OCR (`FORM_OCR_PYTHON_URL` → `/process-ocr-updated/`)  
3. OCR text is mapped to form fields with the tenant OpenAI key (`AiSetting: openai_api_key`)  
4. Fields auto-fill; user submits as usual  

## Configure

```env
FORM_OCR_PYTHON_URL=http://127.0.0.1:5000/process-ocr-updated/
FORM_OCR_TIMEOUT=15
```

Run the OCR service: see [`services/form-ocr/README.md`](../services/form-ocr/README.md).

Set the tenant OpenAI key under **AI Settings**.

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
