<?php

namespace Tests\Feature\Automation;

use App\Domains\Admin\Support\AdminSession;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class CreateWithAiPreviewUiTest extends TestCase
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

    public function test_regular_customer_does_not_see_create_with_ai_modal_or_hidden_type(): void
    {
        $this->actingAsTenantUser()
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertDontSee('Create with AI', false)
            ->assertDontSee('Try an example', false);

        $this->actingAsTenantUser()
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->get(route('templates.builder.body', $template))
            ->assertOk()
            ->assertSee('id="template_type"', false)
            ->assertSee('Auto Response', false);
    }

    public function test_admin_impersonating_preview_tenant_sees_larger_modal_examples_and_hidden_type(): void
    {
        $this->actingAsTenantUser()
            ->withSession([
                AdminSession::IMPERSONATION => [
                    'admin_id' => 1,
                    'tenant_id' => $this->testTenant->id,
                    'tenant_name' => 'Tek',
                    'admin_name' => 'Admin',
                    'admin_email' => 'admin@test.test',
                ],
            ])
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Create with AI', false)
            ->assertSee('Try an example', false)
            ->assertSee('max-w-3xl', false)
            ->assertSee('Dental clinic welcome bot', false);

        $this->actingAsTenantUser()
            ->withSession([
                AdminSession::IMPERSONATION => [
                    'admin_id' => 1,
                    'tenant_id' => $this->testTenant->id,
                    'tenant_name' => 'Tek',
                    'admin_name' => 'Admin',
                    'admin_email' => 'admin@test.test',
                ],
            ])
            ->get(route('templates.builder.create'))
            ->assertRedirect();

        $template = Template::query()->firstOrFail();

        $this->actingAsTenantUser()
            ->withSession([
                AdminSession::IMPERSONATION => [
                    'admin_id' => 1,
                    'tenant_id' => $this->testTenant->id,
                    'tenant_name' => 'Tek',
                    'admin_name' => 'Admin',
                    'admin_email' => 'admin@test.test',
                ],
            ])
            ->get(route('templates.builder.body', $template))
            ->assertOk()
            ->assertSee('type="hidden" id="template_type"', false)
            ->assertDontSee('Auto Response', false);
    }
}
