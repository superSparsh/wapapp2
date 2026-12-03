<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domains\Campaigns\Services\CampaignSendService;
use App\Domains\Campaigns\Services\CampaignWalletGuard;
use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\CountryPricing;
use App\Models\PlatformSetting;
use App\Models\Template;
use App\Models\WalletAccount;
use App\Models\WhatsappLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class CampaignWalletGuardTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

        PlatformSetting::query()->updateOrCreate(
            ['key' => 'wallet.conversion_price'],
            ['value' => '100'],
        );

        CountryPricing::query()->create([
            'country_code' => 'IN',
            'country_name' => 'India',
            'currency' => 'USD',
            'marketing_price' => 0.01,
            'utility_price' => 0.004,
            'authentication_price' => 0.004,
            'service_price' => 0.004,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_evaluate_marks_insufficient_when_wallet_below_audience_estimate(): void
    {
        WalletAccount::query()->firstOrCreate([], ['balance' => 1, 'currency' => 'INR']);

        $campaign = $this->makeCampaignWithRecipients(10, 'MARKETING');
        $result = app(CampaignWalletGuard::class)->evaluate($campaign);

        $this->assertFalse($result['sufficient']);
        $this->assertSame(10, $result['recipients']);
        $this->assertGreaterThan(1, $result['total_cost']);
        $this->assertNotNull($result['message']);
    }

    public function test_queue_campaign_blocks_when_wallet_insufficient(): void
    {
        WalletAccount::query()->firstOrCreate([], ['balance' => 0, 'currency' => 'INR']);

        $campaign = $this->makeCampaignWithRecipients(3, 'MARKETING');

        try {
            app(CampaignSendService::class)->queueCampaign($campaign);
            $this->fail('Expected HttpException for insufficient wallet.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            $this->assertStringContainsString('Insufficient wallet balance', $exception->getMessage());
        }

        $this->assertSame(CampaignStatus::Draft, $campaign->fresh()->status);
    }

    public function test_queue_campaign_allows_when_wallet_covers_estimate(): void
    {
        WalletAccount::query()->firstOrCreate([], ['balance' => 500, 'currency' => 'INR']);

        $campaign = $this->makeCampaignWithRecipients(3, 'MARKETING');
        $campaign->update(['total_recipients' => 3]);

        \Illuminate\Support\Facades\Queue::fake();

        app(CampaignSendService::class)->queueCampaign($campaign);

        $this->assertSame(CampaignStatus::Sending, $campaign->fresh()->status);
    }

    private function makeCampaignWithRecipients(int $count, string $category): Campaign
    {
        $line = WhatsappLine::factory()->connected()->create();
        $template = Template::factory()->create([
            'code' => 'wallet_guard_tpl_'.$count,
            'category' => $category,
        ]);
        $campaign = Campaign::factory()->create([
            'whatsapp_line_id' => $line->id,
            'template_id' => $template->id,
            'status' => CampaignStatus::Draft,
            'total_recipients' => $count,
        ]);

        CampaignRecipient::factory()->for($campaign)->pending()->count($count)->create();

        return $campaign->fresh(['template']);
    }
}
