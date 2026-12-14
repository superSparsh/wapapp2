<?php

namespace Tests\Feature\Templates;

use App\Domains\Admin\Support\AdminSession;
use App\Domains\Templates\Enums\TemplateStatus;
use App\Domains\Templates\Support\TemplateDisplayLanguageCatalog;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TemplateDisplayLanguageTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

        config([
            'automation-ai.preview_tenant_ids' => [$this->testTenant->id],
            'automation-ai.require_admin_impersonation' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function impersonationSession(): array
    {
        return [
            AdminSession::IMPERSONATION => [
                'admin_id' => 1,
                'tenant_id' => $this->testTenant->id,
                'tenant_name' => 'Tek',
                'admin_name' => 'Admin',
                'admin_email' => 'admin@test.test',
            ],
        ];
    }

    public function test_regular_customer_keeps_english_language_options(): void
    {
        $this->actingAsTenantUser()
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->get(route('templates.builder.body', $template))
            ->assertOk()
            ->assertSee('English (UK)', false)
            ->assertSee('English (US)', false)
            ->assertDontSee('Hindi', false)
            ->assertDontSee('Afrikaans', false);

        $this->actingAsTenantUser()
            ->get(route('templates.index'))
            ->assertOk()
            ->assertDontSee('>Language<', false);
    }

    public function test_preview_customer_without_impersonation_keeps_english_language_options(): void
    {
        $this->actingAsTenantUser()
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->get(route('templates.builder.body', $template))
            ->assertOk()
            ->assertDontSee('value="hi"', false)
            ->assertSee('English (US)', false);
    }

    public function test_impersonated_preview_customer_sees_display_languages(): void
    {
        $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $response = $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->get(route('templates.builder.body', $template))
            ->assertOk()
            ->assertSee('Afrikaans', false)
            ->assertSee('English (UK)', false)
            ->assertSee('English (US)', false)
            ->assertSee('Hindi', false)
            ->assertSee('Spanish (SPA)', false)
            ->assertSee('Traditional Chinese (Taiwan, China)', false)
            ->assertSee('Zulu', false)
            ->assertSee('Kyrgyz (Kyrgyzstan)', false);

        foreach (TemplateDisplayLanguageCatalog::options() as $code => $label) {
            $response->assertSee('value="'.$code.'"', false);
            $response->assertSee($label, false);
        }
    }

    public function test_selected_display_language_is_stored_and_provider_language_stays_english_uk(): void
    {
        $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->post(route('templates.builder.body.save', $template), [
                'name' => 'hindi_welcome',
                'category' => 'MARKETING',
                'language' => 'hi',
                'template_type' => 'regular',
                'body_text' => 'Namaste',
            ])
            ->assertRedirect(route('templates.builder.header', $template));

        $template->refresh();

        $this->assertSame('en_GB', $template->language);
        $this->assertSame('hi', $template->wizardPayload()['meta']['display_language'] ?? null);
        $this->assertSame('en_GB', $template->wizardPayload()['meta']['language'] ?? null);
        $this->assertSame('en_GB', TemplateDisplayLanguageCatalog::providerLanguage($template));
        $this->assertSame('Hindi', TemplateDisplayLanguageCatalog::labelForTemplate($template));

        $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->get(route('templates.builder.body', $template))
            ->assertOk()
            ->assertSee('value="hi"', false)
            ->assertSee('selected', false);

        $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->get(route('templates.index'))
            ->assertOk()
            ->assertSee('Language', false)
            ->assertSee('Hindi', false)
            ->assertSee('hindi_welcome', false);
    }

    public function test_existing_templates_without_display_language_show_english_uk(): void
    {
        Template::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'name' => 'existing_welcome',
            'language' => 'en_GB',
            'status' => TemplateStatus::Draft,
            'payload' => array_merge(Template::defaultPayload(), [
                'meta' => [
                    'name' => 'existing_welcome',
                    'category' => 'MARKETING',
                    'language' => 'en_GB',
                    'template_type' => 'regular',
                    'setup_completed' => true,
                ],
            ]),
        ]);

        $this->actingAsTenantUser()
            ->withSession($this->impersonationSession())
            ->get(route('templates.index'))
            ->assertOk()
            ->assertSee('existing_welcome', false)
            ->assertSee('English (UK)', false);

        $template = Template::query()->where('name', 'existing_welcome')->firstOrFail();
        $this->assertNull($template->wizardPayload()['meta']['display_language'] ?? null);
        $this->assertSame('English (UK)', TemplateDisplayLanguageCatalog::labelForTemplate($template));
        $this->assertSame('en_GB', $template->fresh()->language);
    }

    public function test_regular_customer_cannot_save_a_display_language(): void
    {
        $this->actingAsTenantUser()
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->post(route('templates.builder.body.save', $template), [
                'name' => 'plain_welcome',
                'category' => 'MARKETING',
                'language' => 'hi',
                'template_type' => 'regular',
                'body_text' => 'Hello',
            ])
            ->assertSessionHasErrors(['language']);
    }

    public function test_regular_customer_can_still_save_english_us(): void
    {
        $this->actingAsTenantUser()
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->post(route('templates.builder.body.save', $template), [
                'name' => 'us_welcome',
                'category' => 'MARKETING',
                'language' => 'en_US',
                'template_type' => 'regular',
                'body_text' => 'Hello',
            ])
            ->assertRedirect(route('templates.builder.header', $template));

        $template->refresh();
        $this->assertSame('en_US', $template->language);
        $this->assertArrayNotHasKey('display_language', $template->wizardPayload()['meta'] ?? []);
    }
}
