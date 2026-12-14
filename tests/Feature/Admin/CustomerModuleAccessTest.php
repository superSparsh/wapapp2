<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domains\Admin\Services\CustomerModuleAccessService;
use App\Enums\TenantUserAccountType;
use App\Models\Admin;
use App\Models\TenantUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class CustomerModuleAccessTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTenant();

        TenantUserAccess::query()->updateOrCreate(
            ['email' => strtolower($this->testUser->email)],
            [
                'tenant_id' => $this->testTenant->id,
                'account_type' => TenantUserAccountType::Owner,
                'is_active' => true,
                'phone' => $this->testUser->phone,
            ],
        );

        $this->admin = Admin::query()->create([
            'name' => 'Super Admin',
            'email' => 'admin-modules@wapapp.test',
            'password' => 'password',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_admin_can_open_customer_modules_page(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.customer-modules.index'))
            ->assertOk()
            ->assertSee('Customer modules')
            ->assertSee('Chat bot')
            ->assertSee('Hide from these active customers')
            ->assertSee('Visible to everyone');
    }

    public function test_modules_are_visible_to_customers_by_default(): void
    {
        $service = app(CustomerModuleAccessService::class);

        $this->assertTrue($service->visibleForTenant('inbox', $this->testTenant->id));
        $this->assertTrue($service->visibleForTenant('chatbot', $this->testTenant->id));

        $this->actingAsTenantUser()
            ->get(route('inbox.index'))
            ->assertOk();

        $this->actingAsTenantUser()
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Inbox');
    }

    public function test_admin_can_turn_a_module_off_for_everyone(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->put(route('admin.customer-modules.update', 'chatbot'), [
                'enabled' => '0',
                'note' => 'Broken builder',
            ])
            ->assertRedirect();

        $service = app(CustomerModuleAccessService::class);
        $this->assertFalse($service->visibleForTenant('chatbot', $this->testTenant->id));
        $this->assertSame('Broken builder', $service->moduleState('chatbot')['note']);

        $this->actingAsTenantUser()
            ->get(route('chatbot.index'))
            ->assertForbidden()
            ->assertSee('Chat bot is not available');

        $this->actingAsTenantUser()
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Chat bot');
    }

    public function test_admin_can_hide_a_module_from_one_active_customer_only(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->put(route('admin.customer-modules.update', 'inbox'), [
                'enabled' => '1',
                'hidden_tenant_ids' => [$this->testTenant->id],
            ])
            ->assertRedirect();

        $service = app(CustomerModuleAccessService::class);
        $this->assertFalse($service->visibleForTenant('inbox', $this->testTenant->id));
        $this->assertTrue($service->visibleForTenant('inbox', 'some-other-tenant'));

        $this->actingAsTenantUser()
            ->get(route('inbox.index'))
            ->assertForbidden()
            ->assertSee('Inbox is not available');

        $this->actingAsTenantUser()
            ->getJson(route('inbox.api.unread-count'))
            ->assertForbidden()
            ->assertJson(['message' => 'Inbox is currently unavailable.']);
    }

    public function test_restore_default_shows_the_module_to_everyone_again(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->put(route('admin.customer-modules.update', 'campaigns'), [
                'enabled' => '0',
            ])
            ->assertRedirect();

        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.customer-modules.reset', 'campaigns'))
            ->assertRedirect();

        $this->assertTrue(app(CustomerModuleAccessService::class)->visibleForTenant('campaigns', $this->testTenant->id));
    }
}
