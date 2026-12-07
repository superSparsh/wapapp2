<?php

declare(strict_types=1);

namespace App\Domains\FormBuilder\Services;

use App\Domains\AiBot\Services\AiProviderKeyService;
use App\Domains\AiBot\Services\KnowledgeBaseProxyService;
use App\Domains\FormBuilder\Support\FormFieldNormalizer;
use App\Enums\AiProvider;
use App\Models\AiSetting;
use App\Models\SignupForm;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Legacy Form Builder Scan parity: image → Python Tesseract OCR → AI field map.
 * Uses the tenant's active AI provider key (OpenAI / Gemini / Tittu / Azure).
 */
final class FormImageOcrService
{
    public function __construct(
        private readonly AiProviderKeyService $providerKeyService,
        private readonly KnowledgeBaseProxyService $knowledgeBaseProxy,
    ) {}

    /**
     * @return array{success: bool, formFields?: list<array<string, mixed>>, nodataavailable?: bool, error?: string}
     */
    public function process(SignupForm $form, UploadedFile $image): array
    {
        $pythonUrl = trim((string) config('form-builder.ocr.python_url', ''));
        if ($pythonUrl === '') {
            return [
                'success' => false,
                'error' => 'Form Scan is not configured. Set FORM_OCR_PYTHON_URL on the server.',
            ];
        }

        $providerConfig = $this->resolveAiConfig();
        if ($providerConfig === null || blank($providerConfig['api_key'] ?? null)) {
            return [
                'success' => false,
                'error' => 'No AI provider key is set. Add OpenAI, Gemini, or Tittu under AI Settings, then try Scan again.',
            ];
        }

        $this->assertValidImage($image);

        $fields = $this->fillableFields(
            FormFieldNormalizer::normalizeList(
                is_array($form->fields) ? $form->fields : []
            )
        );

        if ($fields === []) {
            return [
                'success' => false,
                'error' => 'This form has no fillable fields to map from a scan.',
            ];
        }

        $ocrResult = $this->sendToPythonApi($pythonUrl, $image);
        if (! ($ocrResult['success'] ?? false)) {
            return [
                'success' => false,
                'error' => (string) ($ocrResult['error'] ?? 'OCR service failed.'),
            ];
        }

        $ocrText = $ocrResult['ocrText'] ?? '';
        if (! is_string($ocrText)) {
            $ocrText = is_scalar($ocrText) ? (string) $ocrText : '';
        }

        $noDataAvailable = trim(preg_replace('/\s+/', '', $ocrText) ?? '') === '';

        $mapped = $this->mapFieldsWithAi($providerConfig, $ocrText, $fields);
        if (! ($mapped['success'] ?? false)) {
            return [
                'success' => false,
                'nodataavailable' => $noDataAvailable,
                'error' => (string) ($mapped['error'] ?? 'Failed to map OCR text to form fields.'),
            ];
        }

        return [
            'success' => true,
            'nodataavailable' => $noDataAvailable,
            'formFields' => $mapped['formFields'],
        ];
    }

    /**
     * Active tenant AI key (OpenAI / Gemini / Tittu / Azure), with legacy openai_api_key fallback.
     *
     * @return array{provider: string, api_key: string, chat_model: string}|null
     */
    private function resolveAiConfig(): ?array
    {
        $cfg = $this->knowledgeBaseProxy->resolveProviderConfig(null);
        $apiKey = trim((string) ($cfg['api_key'] ?? ''));

        if ($apiKey !== '') {
            return [
                'provider' => (string) ($cfg['provider'] ?? AiProvider::OpenAI->value),
                'api_key' => $apiKey,
                'chat_model' => $this->resolveChatModel(
                    (string) ($cfg['provider'] ?? AiProvider::OpenAI->value),
                    (string) ($cfg['chat_model'] ?? '')
                ),
            ];
        }

        // Legacy tenants that only stored openai_api_key in AiSetting.
        $legacyKey = trim((string) AiSetting::get('openai_api_key', ''));
        if ($legacyKey === '') {
            return null;
        }

        return [
            'provider' => AiProvider::OpenAI->value,
            'api_key' => $legacyKey,
            'chat_model' => $this->resolveChatModel(AiProvider::OpenAI->value, ''),
        ];
    }

    private function resolveChatModel(string $provider, string $fromKey): string
    {
        $override = trim((string) config('form-builder.ocr.chat_model', ''));
        if ($override !== '') {
            return $override;
        }

        $fromKey = trim($fromKey);
        if ($fromKey !== '' && strtolower($fromKey) !== 'auto') {
            return $fromKey;
        }

        return match (strtolower($provider)) {
            AiProvider::Gemini->value => 'gemini-1.5-flash',
            AiProvider::Tittu->value => 'auto',
            AiProvider::Azure->value => 'gpt-4o-mini',
            default => 'gpt-4o-mini',
        };
    }

    private function assertValidImage(UploadedFile $image): void
    {
        $maxKb = max(1, (int) config('form-builder.ocr.max_kb', 20480));

        $validator = validator(
            ['image' => $image],
            [
                'image' => [
                    'required',
                    'file',
                    'image',
                    'mimes:jpeg,jpg,png,gif',
                    'max:'.$maxKb,
                ],
            ],
            [
                'image.max' => 'Image must be under '.round($maxKb / 1024, 1).' MB.',
            ]
        );

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
    }

    /**
     * @param  list<array<string, mixed>>  $normalizedFields
     * @return list<array{name: string, label: string, type: string, value: string}>
     */
    private function fillableFields(array $normalizedFields): array
    {
        $out = [];

        foreach ($normalizedFields as $index => $field) {
            $type = (string) ($field['type'] ?? 'input');
            if (! FormFieldNormalizer::isSubmittable($type)) {
                continue;
            }

            $name = FormFieldNormalizer::inputName($type, $index);
            $label = (string) ($field['label'] ?? $name);

            $out[] = [
                'name' => $name,
                'label' => $label,
                'type' => $type,
                'value' => '',
            ];
        }

        return $out;
    }

    /**
     * @return array{success: bool, ocrText?: string, error?: string}
     */
    private function sendToPythonApi(string $pythonUrl, UploadedFile $image): array
    {
        $timeout = max(1, (int) config('form-builder.ocr.timeout', 15));
        $connectTimeout = max(1, (int) config('form-builder.ocr.connect_timeout', 5));

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->attach(
                    'image',
                    fopen($image->getRealPath(), 'r'),
                    $image->getClientOriginalName() ?: 'scan.jpg'
                )
                ->post($pythonUrl);

            if (! $response->successful()) {
                Log::warning('Form OCR Python API HTTP error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [
                    'success' => false,
                    'error' => 'OCR service returned HTTP '.$response->status().'.',
                ];
            }

            $body = $response->json();
            if (! is_array($body)) {
                return [
                    'success' => false,
                    'error' => 'OCR service returned an invalid response.',
                ];
            }

            if (isset($body['error']) && ! isset($body['ocr_text'])) {
                return [
                    'success' => false,
                    'error' => is_string($body['error']) ? $body['error'] : 'OCR service failed.',
                ];
            }

            if (! array_key_exists('ocr_text', $body)) {
                return [
                    'success' => false,
                    'error' => 'OCR text not found in the response from Python API.',
                ];
            }

            $ocrText = $body['ocr_text'];
            if (is_array($ocrText)) {
                $ocrText = json_encode($ocrText) ?: '';
            }

            return [
                'success' => true,
                'ocrText' => is_string($ocrText) ? $ocrText : (string) $ocrText,
            ];
        } catch (\Throwable $e) {
            Log::warning('Form OCR Python API request failed', [
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => 'Could not reach OCR service. Try again in a moment.',
            ];
        }
    }

    /**
     * @param  array{provider: string, api_key: string, chat_model: string}  $providerConfig
     * @param  list<array{name: string, label: string, type: string, value: string}>  $formFields
     * @return array{success: bool, formFields?: list<array{name: string, label: string, type: string, value: string}>, error?: string}
     */
    private function mapFieldsWithAi(array $providerConfig, string $ocrText, array $formFields): array
    {
        $providerName = strtolower(trim($providerConfig['provider']));
        $providerEnum = AiProvider::tryFrom($providerName) ?? AiProvider::OpenAI;
        $driver = $this->providerKeyService->resolveProvider($providerEnum);

        $system = 'You are a helpful assistant that maps extracted data to form fields. '
            .'Your task is to process the provided OCR data and fill the corresponding form fields with the appropriate values. '
            .'Return a single JSON object whose keys are the form field "name" values and whose values are the extracted strings. '
            .'No markdown, no explanations. If a field cannot be mapped, use an empty string.';

        $user = 'OCR data: '.json_encode($ocrText, JSON_UNESCAPED_UNICODE)
            .' Form fields: '.json_encode($formFields, JSON_UNESCAPED_UNICODE);

        try {
            $result = $driver->chat(
                [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                [
                    'api_key' => $providerConfig['api_key'],
                    'model' => $providerConfig['chat_model'],
                    'temperature' => 0.1,
                    'max_tokens' => 1024,
                ]
            );

            $responseText = (string) ($result['text'] ?? '');
            $mapped = $this->parseResponse($responseText);

            foreach ($formFields as &$field) {
                $name = $field['name'];
                if (array_key_exists($name, $mapped)) {
                    $field['value'] = trim((string) $mapped[$name]);
                }
            }
            unset($field);

            return [
                'success' => true,
                'formFields' => $formFields,
            ];
        } catch (\Throwable $e) {
            Log::warning('Form OCR AI mapping failed', [
                'provider' => $providerEnum->value,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => 'Failed to communicate with '.$providerEnum->label().': '.$e->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, string>
     */
    public function parseResponse(string $responseText): array
    {
        $trimmed = trim($responseText);
        if ($trimmed === '') {
            return [];
        }

        // Prefer strict JSON when the model returns it.
        $jsonCandidate = $trimmed;
        if (preg_match('/\{.*\}/s', $trimmed, $m) === 1) {
            $jsonCandidate = $m[0];
        }

        $decoded = json_decode($jsonCandidate, true);
        if (is_array($decoded)) {
            $data = [];
            foreach ($decoded as $key => $value) {
                if (! is_string($key)) {
                    continue;
                }
                if (is_scalar($value) || $value === null) {
                    $data[$key] = trim((string) $value);
                }
            }

            return $data;
        }

        // Legacy fallback: strip wrappers and split "key: value" pairs.
        $legacy = str_replace(["\n", "\r", '`', '{', '}', 'json'], '', $trimmed);
        $data = [];
        foreach (explode(',', $legacy) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $key = trim($parts[0], " \t\"'");
            $value = trim($parts[1], " \t\"'");
            if ($key !== '') {
                $data[$key] = $value;
            }
        }

        return $data;
    }
}
