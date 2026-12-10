<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Domains\Operations\Services\WhatsAppHealthDigestService;
use App\Domains\Templates\Enums\TemplateStatus;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class WhatsAppHealthDigestRejectedTemplatesTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_rejected_this_week_by_customer_excludes_older_rejections(): void
    {
        Template::factory()->create([
            'name' => 'old_rejected',
            'status' => TemplateStatus::Rejected,
            'rejection_reason' => 'Old reason',
            'updated_at' => now()->subDays(20),
            'created_at' => now()->subDays(30),
        ]);

        Template::factory()->create([
            'name' => 'new_rejected_a',
            'status' => TemplateStatus::Rejected,
            'rejection_reason' => 'Bad wording',
            'updated_at' => now()->subDays(2),
            'created_at' => now()->subDays(3),
        ]);

        Template::factory()->create([
            'name' => 'new_rejected_b',
            'status' => TemplateStatus::Rejected,
            'rejection_reason' => 'Policy',
            'updated_at' => now()->subDay(),
            'created_at' => now()->subDays(2),
        ]);

        Template::factory()->create([
            'name' => 'still_pending',
            'status' => TemplateStatus::PendingReview,
            'updated_at' => now()->subDay(),
        ]);

        $summary = app(WhatsAppHealthDigestService::class)->buildSummary();

        $this->assertSame(2, (int) data_get($summary, 'email.rejected_this_week'));
        $this->assertSame(3, (int) data_get($summary, 'overview.templates.rejected'));

        $byCustomer = data_get($summary, 'email.rejected_by_customer', []);
        $this->assertNotEmpty($byCustomer);
        $this->assertSame(2, (int) ($byCustomer[0]['rejected'] ?? 0));
        $this->assertStringContainsString('new_rejected', (string) ($byCustomer[0]['templates'] ?? ''));
        $this->assertStringNotContainsString('old_rejected', (string) ($byCustomer[0]['templates'] ?? ''));
    }
}
