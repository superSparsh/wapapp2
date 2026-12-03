<?php

declare(strict_types=1);

namespace Tests\Unit\Automation;

use App\Domains\Admin\Support\AdminSession;
use App\Domains\Automation\Support\AutomationAiCreateGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class AutomationAiCreateGateTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

        config([
            'automation-ai.preview_tenant_ids' => ['tekkonnectpro-it-services-1945'],
            'automation-ai.require_admin_impersonation' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_denied_without_admin_impersonation(): void
    {
        $this->assertFalse(AutomationAiCreateGate::allows('tekkonnectpro-it-services-1945'));
    }

    public function test_denied_for_other_tenant_even_when_impersonating(): void
    {
        session([
            AdminSession::IMPERSONATION => [
                'admin_id' => 1,
                'tenant_id' => 'someone-else',
                'tenant_name' => 'Other',
                'admin_name' => 'Admin',
                'admin_email' => 'admin@test.test',
            ],
        ]);

        $this->assertFalse(AutomationAiCreateGate::allows('tekkonnectpro-it-services-1945'));
    }

    public function test_allowed_only_when_admin_impersonates_preview_tenant(): void
    {
        session([
            AdminSession::IMPERSONATION => [
                'admin_id' => 1,
                'tenant_id' => 'tekkonnectpro-it-services-1945',
                'tenant_name' => 'Tek',
                'admin_name' => 'Admin',
                'admin_email' => 'admin@test.test',
            ],
        ]);

        $this->assertTrue(AutomationAiCreateGate::allows('tekkonnectpro-it-services-1945'));
        $this->assertFalse(AutomationAiCreateGate::allows($this->testTenant->id));
    }
}
