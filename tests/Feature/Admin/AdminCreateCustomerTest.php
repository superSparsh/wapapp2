<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\TenantStatus;
use App\Enums\TenantUserAccountType;
use App\Enums\UserRole;
use App\Models\Admin;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantUserAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class AdminCreateCustomerTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private Admin $admin;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

        $this->admin = Admin::query()->create([
            'name' => 'Super Admin',
            'email' => 'admin-create@wapapp.test',
            'password' => 'password',
            'is_active' => true,
        ]);

        $this->plan = Plan::query()->create([
            'name' => 'Starter',
            'slug' => 'starter-admin-create-'.uniqid(),
            'price' => 499,
            'currency' => 'INR',
            'billing_cycle' => 'monthly',
            'validity_days' => 30,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_admin_can_open_create_customer_form(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.customers.create'))
            ->assertOk()
            ->assertSee('Create customer')
            ->assertSee($this->plan->name);
    }

    public function test_admin_can_create_customer_with_essentials(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->post(route('admin.customers.store'), [
                'company_name' => 'Tek Create Co',
                'owner_name' => 'Sparsh Thakur',
                'email' => 'new-owner@tekcreate.test',
                'phone' => '919811122233',
                'password' => 'Secret123',
                'plan' => $this->plan->uuid,
                'validity_days' => 60,
                'timezone' => 'Asia/Kolkata',
                'country_code' => 'IN',
            ]);

        $response->assertSessionHasNoErrors();
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $tenant = Tenant::query()->where('email', 'new-owner@tekcreate.test')->first();
        $this->assertNotNull($tenant);
        $response->assertRedirect(route('admin.customers.show', $tenant));

        $this->assertSame('Tek Create Co', $tenant->company_name);
        $this->assertSame(TenantStatus::Active, $tenant->status);
        $this->assertSame($this->plan->id, $tenant->plan_id);
        $this->assertSame(now()->addDays(60)->toDateString(), data_get($tenant->settings, 'valid_until'));
        $this->assertSame('admin_create', data_get($tenant->settings, 'source'));

        $access = TenantUserAccess::query()
            ->where('email', 'new-owner@tekcreate.test')
            ->where('tenant_id', $tenant->id)
            ->first();
        $this->assertNotNull($access);
        $this->assertSame(TenantUserAccountType::Owner, $access->account_type);

        tenancy()->initialize($tenant);
        try {
            $user = User::query()->where('email', 'new-owner@tekcreate.test')->first();
            $this->assertNotNull($user);
            $this->assertSame(UserRole::Owner, $user->role);
            $this->assertNotNull($user->email_verified_at);
        } finally {
            tenancy()->end();
        }
    }

    public function test_admin_create_customer_rejects_duplicate_email(): void
    {
        TenantUserAccess::query()->create([
            'email' => 'taken@tekcreate.test',
            'tenant_id' => $this->testTenant->id,
            'account_type' => TenantUserAccountType::Owner,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin, 'admin')
            ->from(route('admin.customers.create'))
            ->post(route('admin.customers.store'), [
                'company_name' => 'Dup Co',
                'owner_name' => 'Dup User',
                'email' => 'taken@tekcreate.test',
                'phone' => '919800011122',
                'password' => 'Secret123',
                'plan' => $this->plan->uuid,
            ])
            ->assertRedirect(route('admin.customers.create'))
            ->assertSessionHasErrors('email');
    }
}
