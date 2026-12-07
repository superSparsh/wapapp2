<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $form->name }}</title>
    <x-layouts.favicon />
    <style>
        :root {
            --green: #6dbb48;
            --green-dark: #4f9a32;
            --text: #1f2937;
            --muted: #6b7280;
            --border: #e5e7eb;
            --surface: #f3f4f6;
            --card: #ffffff;
            --danger: #dc2626;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            font-family: Inter, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            color: var(--text);
            background:
                radial-gradient(circle at top right, rgba(109, 187, 72, 0.18), transparent 40%),
                linear-gradient(180deg, #f8faf8 0%, var(--surface) 100%);
            padding: 24px 16px 48px;
        }
        .shell { max-width: 480px; margin: 0 auto; }
        .card {
            background: var(--card);
            border: 1px solid rgba(0,0,0,0.04);
            border-radius: 20px;
            padding: 28px 24px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.08);
        }
        .logo { text-align: center; margin-bottom: 18px; }
        .logo img { max-width: 160px; max-height: 72px; object-fit: contain; }
        .header {
            font-size: 22px; font-weight: 800; line-height: 1.3;
            text-align: center; margin-bottom: 8px; color: var(--text);
        }
        .paragraph {
            font-size: 14px; line-height: 1.55; color: var(--muted);
            text-align: center; margin-bottom: 22px;
        }
        .field { margin-bottom: 16px; }
        label {
            display: block; font-size: 13px; font-weight: 600;
            margin-bottom: 6px; color: var(--text);
        }
        .req { color: var(--danger); }
        input[type="text"], input[type="email"], input[type="tel"], select, textarea {
            width: 100%; padding: 12px 14px; border: 1px solid var(--border);
            border-radius: 12px; font-size: 14px; background: #fff; color: var(--text);
            outline: none; transition: border-color .15s ease, box-shadow .15s ease;
        }
        input:focus, select:focus, textarea:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(109, 187, 72, 0.18);
        }
        .checkbox-row { display: flex; align-items: flex-start; gap: 10px; }
        .checkbox-row input { width: 18px; height: 18px; margin-top: 1px; accent-color: var(--green); }
        .checkbox-row label { margin: 0; font-weight: 500; }
        .actions {
            display: flex; flex-direction: column; gap: 10px; margin-top: 8px;
        }
        button[type="submit"], .btn-scan {
            width: 100%; padding: 14px 16px;
            border: 0; border-radius: 12px;
            font-size: 15px; font-weight: 700; cursor: pointer;
            transition: background .15s ease, transform .15s ease, border-color .15s ease;
        }
        button[type="submit"] {
            background: var(--green); color: #fff;
        }
        button[type="submit"]:hover { background: var(--green-dark); }
        button[type="submit"]:active, .btn-scan:active { transform: translateY(1px); }
        .btn-scan {
            background: #fff; color: var(--text);
            border: 1px solid var(--border);
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        }
        .btn-scan:hover { border-color: var(--green); color: var(--green-dark); }
        .success {
            text-align: center; padding: 28px 12px;
        }
        .success-icon {
            width: 56px; height: 56px; margin: 0 auto 14px; border-radius: 999px;
            background: rgba(109, 187, 72, 0.15); color: var(--green-dark);
            display: grid; place-items: center; font-size: 28px; font-weight: 700;
        }
        .success h2 { font-size: 20px; margin-bottom: 6px; }
        .success p { color: var(--muted); font-size: 14px; }
        .error { color: var(--danger); font-size: 12px; margin-top: 6px; }
        .scan-error {
            display: none; margin-top: 10px; padding: 10px 12px;
            border-radius: 10px; background: #fef2f2; color: var(--danger);
            font-size: 13px; line-height: 1.4;
        }
        .scan-error.is-visible { display: block; }
        .footer-note {
            margin-top: 18px; text-align: center; font-size: 13px; color: var(--muted);
            display: flex; align-items: center; justify-content: center; gap: 8px;
            font-weight: 600;
        }
        .footer-note .brand-dot { width: 8px; height: 8px; border-radius: 999px; background: var(--green); }

        .scan-overlay {
            display: none; position: fixed; inset: 0; z-index: 50;
            background: rgba(15, 23, 42, 0.55);
            align-items: center; justify-content: center; padding: 16px;
        }
        .scan-overlay.is-open { display: flex; }
        .scan-modal {
            width: min(420px, 100%); background: #fff; border-radius: 16px;
            padding: 16px; box-shadow: 0 24px 48px rgba(15, 23, 42, 0.25);
        }
        .scan-modal h2 { font-size: 16px; margin-bottom: 10px; }
        .scan-video-wrap {
            position: relative; width: 100%; aspect-ratio: 3 / 4;
            background: #111; border-radius: 12px; overflow: hidden;
        }
        .scan-video-wrap video {
            width: 100%; height: 100%; object-fit: cover;
        }
        .scan-modal-actions {
            display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 12px;
        }
        .scan-modal-actions button, .scan-upload-btn {
            padding: 12px; border-radius: 10px; border: 0; font-weight: 700; cursor: pointer;
        }
        .scan-capture { background: var(--green); color: #fff; }
        .scan-cancel { background: var(--surface); color: var(--text); }
        .scan-upload-row { margin-top: 10px; text-align: center; }
        .scan-upload-btn {
            background: transparent; color: var(--muted); font-size: 13px; text-decoration: underline;
        }
        .loading-overlay {
            display: none; position: fixed; inset: 0; z-index: 60;
            background: rgba(255,255,255,0.72);
            align-items: center; justify-content: center;
        }
        .loading-overlay.is-open { display: flex; }
        .spinner {
            width: 42px; height: 42px; border-radius: 999px;
            border: 3px solid rgba(109, 187, 72, 0.25);
            border-top-color: var(--green);
            animation: spin .7s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        @if (!empty($form->custom_css))
            {!! $form->custom_css !!}
        @endif
    </style>
</head>
<body>
    <div class="shell">
        <div class="card">
            @if (session('status'))
                <div class="success">
                    <div class="success-icon">✓</div>
                    <h2>You're all set</h2>
                    <p>{{ session('status') }}</p>
                </div>
            @else
                <form
                    id="public-form"
                    method="post"
                    action="{{ route('public.form.submit', ['tenant' => tenant('id'), 'slug' => $form->slug]) }}"
                    data-ocr-url="{{ route('public.form.ocr', ['tenant' => $tenantId ?? tenant('id'), 'slug' => $form->slug]) }}"
                >
                    @csrf

                    @foreach ($fields as $index => $field)
                        @php
                            $type = (string) ($field['type'] ?? 'input');
                            $label = (string) ($field['label'] ?? ucfirst(str_replace('_', ' ', $type)));
                            $required = (bool) ($field['required'] ?? false) || $type === 'phone';
                            $placeholder = (string) ($field['placeholder'] ?? '');
                            $text = (string) ($field['text'] ?? '');
                            $displayText = $text !== '' ? $text : $placeholder;
                            $inputName = \App\Domains\FormBuilder\Support\FormFieldNormalizer::inputName($type, $index);
                            $oldValue = old($inputName);
                            $isFillable = \App\Domains\FormBuilder\Support\FormFieldNormalizer::isSubmittable($type);
                        @endphp

                        @if ($type === 'logo')
                            @php
                                $logoPath = $field['image_path'] ?? $form->logo_path;
                                $logoUrl = filled($logoPath)
                                    ? route('public.form.logo', ['tenant' => $tenantId ?? tenant('id'), 'path' => $logoPath])
                                    : null;
                            @endphp
                            @if ($logoUrl)
                                <div class="logo">
                                    <img
                                        src="{{ $logoUrl }}"
                                        alt="{{ $label }}"
                                    >
                                </div>
                            @endif
                        @elseif ($type === 'header')
                            <h1 class="header">{{ $displayText !== '' ? $displayText : $label }}</h1>
                        @elseif ($type === 'paragraph')
                            <p class="paragraph">{{ $displayText !== '' ? $displayText : $label }}</p>
                        @elseif ($type === 'checkbox')
                            <div class="field">
                                <div class="checkbox-row">
                                    <input
                                        type="checkbox"
                                        id="field-{{ $index }}"
                                        name="{{ $inputName }}"
                                        value="1"
                                        @if ($isFillable) data-ocr-field="1" data-ocr-name="{{ $inputName }}" data-ocr-label="{{ $label }}" data-ocr-type="{{ $type }}" @endif
                                        @if ($required) required @endif
                                        @checked((string) $oldValue === '1')
                                    >
                                    <label for="field-{{ $index }}">
                                        {{ $label }}
                                        @if ($required) <span class="req">*</span> @endif
                                    </label>
                                </div>
                                @error($inputName)<div class="error">{{ $message }}</div>@enderror
                            </div>
                        @elseif ($type === 'dropdown')
                            <div class="field">
                                <label for="field-{{ $index }}">
                                    {{ $label }}
                                    @if ($required) <span class="req">*</span> @endif
                                </label>
                                <select
                                    id="field-{{ $index }}"
                                    name="{{ $inputName }}"
                                    @if ($isFillable) data-ocr-field="1" data-ocr-name="{{ $inputName }}" data-ocr-label="{{ $label }}" data-ocr-type="{{ $type }}" @endif
                                    @if ($required) required @endif
                                >
                                    <option value="" disabled @selected($oldValue === null || $oldValue === '')>{{ $placeholder !== '' ? $placeholder : 'Select an option' }}</option>
                                    @foreach ($field['options'] ?? [] as $option)
                                        <option value="{{ $option }}" @selected((string) $oldValue === (string) $option)>{{ $option }}</option>
                                    @endforeach
                                </select>
                                @error($inputName)<div class="error">{{ $message }}</div>@enderror
                            </div>
                        @elseif (in_array($type, ['phone', 'first_name', 'last_name', 'input'], true))
                            <div class="field">
                                <label for="field-{{ $index }}">
                                    {{ $label }}
                                    @if ($required) <span class="req">*</span> @endif
                                </label>
                                <input
                                    id="field-{{ $index }}"
                                    type="{{ $type === 'phone' ? 'tel' : 'text' }}"
                                    name="{{ $inputName }}"
                                    value="{{ $oldValue }}"
                                    placeholder="{{ $placeholder }}"
                                    @if ($isFillable) data-ocr-field="1" data-ocr-name="{{ $inputName }}" data-ocr-label="{{ $label }}" data-ocr-type="{{ $type }}" @endif
                                    @if ($required) required @endif
                                    @if ($type === 'phone') autocomplete="tel" @endif
                                >
                                @error($inputName)<div class="error">{{ $message }}</div>@enderror
                            </div>
                        @endif
                    @endforeach

                    <div class="actions">
                        <button type="submit">Submit</button>
                        <button type="button" class="btn-scan" id="scan-open-btn" aria-label="Scan business card">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                <circle cx="12" cy="12" r="3.5" stroke="currentColor" stroke-width="2"/>
                            </svg>
                            Scan
                        </button>
                    </div>
                    <div class="scan-error" id="scan-error" role="alert"></div>
                </form>
            @endif
        </div>

        <p class="footer-note"><span class="brand-dot"></span> Powered by WapApp</p>
    </div>

    @unless (session('status'))
        <div class="scan-overlay" id="scan-overlay" aria-hidden="true">
            <div class="scan-modal" role="dialog" aria-modal="true" aria-labelledby="scan-title">
                <h2 id="scan-title">Scan business card</h2>
                <div class="scan-video-wrap">
                    <video id="scan-video" playsinline autoplay muted></video>
                </div>
                <div class="scan-modal-actions">
                    <button type="button" class="scan-cancel" id="scan-cancel-btn">Cancel</button>
                    <button type="button" class="scan-capture" id="scan-capture-btn">Capture</button>
                </div>
                <div class="scan-upload-row">
                    <button type="button" class="scan-upload-btn" id="scan-upload-trigger">Or upload an image</button>
                    <input type="file" id="scan-file-input" accept="image/jpeg,image/png,image/jpg,image/gif" hidden>
                </div>
            </div>
        </div>

        <div class="loading-overlay" id="scan-loading" aria-live="polite" aria-busy="true">
            <div class="spinner" aria-label="Processing"></div>
        </div>

        <script>
        (function () {
            const form = document.getElementById('public-form');
            if (!form) return;

            const ocrUrl = form.dataset.ocrUrl;
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content
                || form.querySelector('input[name="_token"]')?.value
                || '';

            const overlay = document.getElementById('scan-overlay');
            const loading = document.getElementById('scan-loading');
            const video = document.getElementById('scan-video');
            const errorEl = document.getElementById('scan-error');
            const fileInput = document.getElementById('scan-file-input');

            let stream = null;

            function showError(message) {
                errorEl.textContent = message || 'An error occurred while processing the image.';
                errorEl.classList.add('is-visible');
            }

            function clearError() {
                errorEl.textContent = '';
                errorEl.classList.remove('is-visible');
            }

            function setLoading(on) {
                loading.classList.toggle('is-open', on);
            }

            async function openCamera() {
                clearError();
                overlay.classList.add('is-open');
                overlay.setAttribute('aria-hidden', 'false');
                try {
                    stream = await navigator.mediaDevices.getUserMedia({
                        video: { facingMode: { ideal: 'environment' } },
                        audio: false,
                    });
                    video.srcObject = stream;
                } catch (err) {
                    showError('Camera access was denied. You can still upload an image.');
                }
            }

            function stopCamera() {
                if (stream) {
                    stream.getTracks().forEach((t) => t.stop());
                    stream = null;
                }
                video.srcObject = null;
            }

            function closeCamera() {
                stopCamera();
                overlay.classList.remove('is-open');
                overlay.setAttribute('aria-hidden', 'true');
            }

            function collectFormFields() {
                return Array.from(form.querySelectorAll('[data-ocr-field]')).map((el) => ({
                    name: el.dataset.ocrName,
                    label: el.dataset.ocrLabel,
                    type: el.dataset.ocrType,
                    value: '',
                }));
            }

            function applyFields(formFields) {
                if (!Array.isArray(formFields)) return;
                formFields.forEach((field) => {
                    if (!field || !field.name) return;
                    const el = form.querySelector('[name="' + CSS.escape(field.name) + '"]');
                    if (!el) return;
                    const value = field.value == null ? '' : String(field.value);
                    if (el.type === 'checkbox') {
                        el.checked = ['1', 'true', 'yes', 'on'].includes(value.toLowerCase()) || value === el.value;
                    } else {
                        el.value = value;
                    }
                });
            }

            async function processBlob(blob, filename) {
                closeCamera();
                setLoading(true);
                clearError();

                const body = new FormData();
                body.append('image', blob, filename || 'scan.jpg');
                body.append('formFields', JSON.stringify(collectFormFields()));
                body.append('_token', csrf);

                const controller = new AbortController();
                const timer = setTimeout(() => controller.abort(), 15000);

                try {
                    const response = await fetch(ocrUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body,
                        signal: controller.signal,
                        credentials: 'same-origin',
                    });

                    const data = await response.json().catch(() => ({}));

                    if (!response.ok || !data.success) {
                        showError(data.error || 'Failed to process the image for text recognition. Ensure the image is clear and try again.');
                        return;
                    }

                    if (data.nodataavailable) {
                        showError('Failed to process the image for text recognition. Ensure the image is clear and try again.');
                    }

                    applyFields(data.formFields || []);
                } catch (err) {
                    if (err && err.name === 'AbortError') {
                        showError('Failed to process the image for text recognition. Ensure the image is clear and try again.');
                    } else {
                        showError('An error occurred while processing the image.');
                    }
                } finally {
                    clearTimeout(timer);
                    setLoading(false);
                }
            }

            function captureFrame() {
                if (!video.videoWidth) {
                    showError('Camera is not ready yet. Wait a moment or upload an image.');
                    return;
                }
                const canvas = document.createElement('canvas');
                canvas.width = video.videoWidth;
                canvas.height = video.videoHeight;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(video, 0, 0);
                canvas.toBlob((blob) => {
                    if (!blob) {
                        showError('Could not capture image. Try uploading instead.');
                        return;
                    }
                    processBlob(blob, 'webcam_capture.png');
                }, 'image/png');
            }

            document.getElementById('scan-open-btn')?.addEventListener('click', openCamera);
            document.getElementById('scan-cancel-btn')?.addEventListener('click', closeCamera);
            document.getElementById('scan-capture-btn')?.addEventListener('click', captureFrame);
            document.getElementById('scan-upload-trigger')?.addEventListener('click', () => fileInput.click());
            fileInput?.addEventListener('change', () => {
                const file = fileInput.files && fileInput.files[0];
                if (!file) return;
                processBlob(file, file.name || 'upload.jpg');
                fileInput.value = '';
            });
        })();
        </script>
    @endunless
</body>
</html>
