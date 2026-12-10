<?php

declare(strict_types=1);

namespace Tests\Feature\Alerts;

use App\Domains\Alerts\Notifications\OperationalAlertMailNotification;
use App\Enums\OperationalAlertType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class CustomerEngagementAlertTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

        config([
            'operational-alerts.enabled' => true,
            'operational-alerts.customer_engagement.enabled' => true,
            'operational-alerts.customer_engagement.never_sent_days' => 7,
            'operational-alerts.customer_engagement.quiet_days' => 15,
            'operational-alerts.customer_engagement.inactive_days' => 30,
            'operational-alerts.customer_engagement.followup_days' => 7,
            'operational-alerts.customer_engagement.schedule_url' => 'https://calendly.com/tekpro-connect/25min',
            'operational-alerts.customer_engagement.excluded_emails' => [],
        ]);

        $this->testLine->forceFill([
            'waba_id' => 'WABA-ENGAGE-1',
            'alibaba_cust_space_id' => 'SPACE-ENGAGE-1',
        ])->save();

        $this->testTenant->forceFill([
            'created_at' => now()->subDays(20),
        ])->save();
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_sends_never_sent_engagement_email_after_wait_window(): void
    {
        Notification::fake();

        $this->artisan('alerts:customer-engagement', [
            '--tenants' => [$this->testTenant->id],
        ])->assertSuccessful();

        Notification::assertSentOnDemand(
            OperationalAlertMailNotification::class,
            function (OperationalAlertMailNotification $notification): bool {
                return $notification->type === OperationalAlertType::CustomerEngagement
                    && $notification->view === 'emails.alerts.customer-engagement'
                    && ($notification->viewData['segment'] ?? null) === 'never_sent'
                    && ($notification->viewData['schedule_url'] ?? null) === 'https://calendly.com/tekpro-connect/25min';
            },
        );

        $fresh = Tenant::query()->findOrFail($this->testTenant->id);
        $this->assertNotEmpty(data_get($fresh->settings, 'customer_engagement.last_sent_at'));
        $this->assertSame('never_sent', data_get($fresh->settings, 'customer_engagement.last_segment'));
    }

    public function test_skips_when_whatsapp_line_is_not_connected(): void
    {
        Notification::fake();

        $this->testLine->forceFill([
            'waba_id' => null,
            'alibaba_cust_space_id' => null,
        ])->save();

        $this->artisan('alerts:customer-engagement', [
            '--tenants' => [$this->testTenant->id],
        ])->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_skips_recent_outbound_activity(): void
    {
        Notification::fake();

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);
        Message::factory()->outbound()->create([
            'conversation_id' => $conversation->id,
            'created_at' => now()->subDays(3),
        ]);

        $this->artisan('alerts:customer-engagement', [
            '--tenants' => [$this->testTenant->id],
        ])->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_sends_quiet_segment_after_15_days_and_respects_weekly_throttle(): void
    {
        Notification::fake();

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);
        Message::factory()->outbound()->create([
            'conversation_id' => $conversation->id,
            'created_at' => now()->subDays(18),
            'updated_at' => now()->subDays(18),
        ]);

        $this->artisan('alerts:customer-engagement', [
            '--tenants' => [$this->testTenant->id],
        ])->assertSuccessful();

        Notification::assertSentOnDemand(
            OperationalAlertMailNotification::class,
            function (OperationalAlertMailNotification $notification): bool {
                return ($notification->viewData['segment'] ?? null) === 'quiet';
            },
        );

        Notification::fake();

        $this->artisan('alerts:customer-engagement', [
            '--tenants' => [$this->testTenant->id],
        ])->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_dry_run_does_not_send_or_mark_settings(): void
    {
        Notification::fake();

        $this->artisan('alerts:customer-engagement', [
            '--tenants' => [$this->testTenant->id],
            '--dry-run' => true,
        ])->assertSuccessful();

        Notification::assertNothingSent();

        $fresh = Tenant::query()->findOrFail($this->testTenant->id);
        $this->assertNull(data_get($fresh->settings, 'customer_engagement.last_sent_at'));
    }
}
