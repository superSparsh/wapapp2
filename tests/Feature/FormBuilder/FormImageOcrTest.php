<?php

declare(strict_types=1);

namespace Tests\Feature\FormBuilder;

use App\Enums\AiProvider;
use App\Models\AiProviderKey;
use App\Models\AiSetting;
use App\Models\SignupForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class FormImageOcrTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    /**
     * @return array{tenant: string, slug: string}
     */
    private function publicFormParams(string $slug): array
    {
        return [
            'tenant' => $this->testTenant->id,
            'slug' => $slug,
        ];
    }

    public function test_public_form_shows_scan_button(): void
    {
        $form = SignupForm::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $this->get(route('public.form.show', $this->publicFormParams($form->slug)))
            ->assertOk()
            ->assertSee('Scan', false)
            ->assertSee(route('public.form.ocr', $this->publicFormParams($form->slug)), false);
    }

    public function test_ocr_endpoint_requires_image(): void
    {
        config(['form-builder.ocr.python_url' => 'http://ocr.test/process-ocr-updated/']);
        AiProviderKey::factory()->create([
            'provider' => AiProvider::Gemini,
            'api_key' => 'gemini-test-key',
            'chat_model' => 'gemini-1.5-flash',
            'is_active' => true,
            'is_validated' => true,
        ]);

        $form = SignupForm::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'fields' => [
                ['type' => 'phone', 'label' => 'WhatsApp Number', 'required' => true],
                ['type' => 'first_name', 'label' => 'First Name', 'required' => true],
            ],
        ]);

        $this->postJson(route('public.form.ocr', $this->publicFormParams($form->slug)), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
    }

    public function test_ocr_endpoint_fails_when_python_url_missing(): void
    {
        config(['form-builder.ocr.python_url' => '']);
        AiProviderKey::factory()->create([
            'provider' => AiProvider::Gemini,
            'api_key' => 'gemini-test-key',
            'is_active' => true,
        ]);

        $form = SignupForm::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $file = UploadedFile::fake()->image('card.jpg', 640, 480);

        $this->post(route('public.form.ocr', $this->publicFormParams($form->slug)), [
            'image' => $file,
        ], [
            'Accept' => 'application/json',
        ])
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonFragment(['error' => 'Form Scan is not configured. Set FORM_OCR_PYTHON_URL on the server.']);
    }

    public function test_ocr_endpoint_fails_when_no_ai_key(): void
    {
        config(['form-builder.ocr.python_url' => 'http://ocr.test/process-ocr-updated/']);

        $form = SignupForm::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $file = UploadedFile::fake()->image('card.jpg', 640, 480);

        $this->post(route('public.form.ocr', $this->publicFormParams($form->slug)), [
            'image' => $file,
        ], [
            'Accept' => 'application/json',
        ])
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonFragment([
                'error' => 'No AI provider key is set. Add OpenAI, Gemini, or Tittu under AI Settings, then try Scan again.',
            ]);
    }

    public function test_ocr_endpoint_maps_fields_with_gemini_provider(): void
    {
        config([
            'form-builder.ocr.python_url' => 'http://ocr.test/process-ocr-updated/',
            'form-builder.ocr.chat_model' => '',
        ]);

        AiProviderKey::factory()->create([
            'provider' => AiProvider::Gemini,
            'api_key' => 'gemini-test-key',
            'chat_model' => 'gemini-1.5-flash',
            'is_active' => true,
            'is_validated' => true,
        ]);

        Http::fake([
            'ocr.test/*' => Http::response([
                'ocr_text' => "Priya Sharma\n+91 98765 43210\npriya@acme.com\nAcme Pvt Ltd",
            ], 200),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'phone' => '919876543210',
                                        'first_name' => 'Priya',
                                        'last_name' => 'Sharma',
                                        'input_5' => 'priya@acme.com',
                                        'input_6' => 'Acme Pvt Ltd',
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 10,
                    'candidatesTokenCount' => 20,
                ],
            ], 200),
        ]);

        $form = SignupForm::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'fields' => [
                ['type' => 'header', 'label' => 'Header', 'text' => 'Hello'],
                ['type' => 'phone', 'label' => 'WhatsApp Number', 'required' => true],
                ['type' => 'first_name', 'label' => 'First Name', 'required' => true],
                ['type' => 'last_name', 'label' => 'Last Name', 'required' => true],
                ['type' => 'paragraph', 'label' => 'Note', 'text' => 'Scan demo'],
                ['type' => 'input', 'label' => 'Email', 'name' => 'email'],
                ['type' => 'input', 'label' => 'Company', 'name' => 'company'],
            ],
        ]);

        $file = UploadedFile::fake()->image('card.jpg', 640, 480);

        $response = $this->post(route('public.form.ocr', $this->publicFormParams($form->slug)), [
            'image' => $file,
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('nodataavailable', false);

        $fields = collect($response->json('formFields'));
        $this->assertSame('919876543210', $fields->firstWhere('name', 'phone')['value'] ?? null);
        $this->assertSame('Priya', $fields->firstWhere('name', 'first_name')['value'] ?? null);
        $this->assertSame('Sharma', $fields->firstWhere('name', 'last_name')['value'] ?? null);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'ocr.test/process-ocr-updated'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_ocr_endpoint_falls_back_to_legacy_openai_setting(): void
    {
        config([
            'form-builder.ocr.python_url' => 'http://ocr.test/process-ocr-updated/',
            'form-builder.ocr.chat_model' => '',
        ]);
        AiSetting::set('openai_api_key', 'sk-legacy-test-key');

        Http::fake([
            'ocr.test/*' => Http::response(['ocr_text' => 'Asha +919999999999'], 200),
            'api.openai.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'phone' => '919999999999',
                                'first_name' => 'Asha',
                            ]),
                        ],
                    ],
                ],
                'usage' => [
                    'prompt_tokens' => 5,
                    'completion_tokens' => 5,
                    'total_tokens' => 10,
                ],
            ], 200),
        ]);

        $form = SignupForm::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'fields' => [
                ['type' => 'phone', 'label' => 'WhatsApp Number', 'required' => true],
                ['type' => 'first_name', 'label' => 'First Name', 'required' => true],
            ],
        ]);

        $file = UploadedFile::fake()->image('card.jpg', 640, 480);

        $this->post(route('public.form.ocr', $this->publicFormParams($form->slug)), [
            'image' => $file,
        ], [
            'Accept' => 'application/json',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.openai.com'));
    }
}
