<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\TenantStatus;
use App\Enums\TenantUserAccountType;
use App\Models\TenantUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TenantAccessBlockTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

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
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_suspended_tenant_cannot_login(): void
    {
        $this->testTenant->forceFill([
            'status' => TenantStatus::Suspended,
            'suspended_at' => now(),
        ])->save();

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => $this->testUser->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'email' => 'Your account has been suspended. Please contact support.',
            ]);

        $this->assertGuest('web');
    }

    public function test_expired_tenant_cannot_login(): void
    {
        $this->testTenant->forceFill([
            'settings' => ['valid_until' => now()->subDay()->toDateString()],
        ])->save();

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => $this->testUser->email,
                'password' => 'password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'email' => 'Your account has expired. Please renew your plan or contact support.',
            ]);

        $this->assertGuest('web');
    }

    public function test_active_tenant_with_future_validity_can_login(): void
    {
        $this->testTenant->forceFill([
            'status' => TenantStatus::Active,
            'settings' => ['valid_until' => now()->addDays(10)->toDateString()],
        ])->save();

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => $this->testUser->email,
                'password' => 'password',
            ])
            ->assertRedirect();

        $this->assertAuthenticatedAs($this->testUser, 'web');
    }

    public function test_signed_in_user_is_logged_out_when_tenant_is_suspended(): void
    {
        $this->actingAsTenantUser();

        $this->testTenant->forceFill([
            'status' => TenantStatus::Suspended,
            'suspended_at' => now(),
        ])->save();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'email' => 'Your account has been suspended. Please contact support.',
            ]);

        $this->assertGuest('web');
    }
}
