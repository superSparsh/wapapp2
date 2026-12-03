<?php

declare(strict_types=1);

namespace App\Domains\Campaigns\Services;

use App\Domains\Billing\Services\WalletService;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Blocks campaign launch/schedule when wallet cannot cover audience-sized estimate.
 * Delivery charges that land later and tip balance negative remain a separate case.
 */
class CampaignWalletGuard
{
    public function __construct(
        private readonly CampaignCostCalculator $costCalculator,
        private readonly WalletService $walletService,
    ) {}

    /**
     * @return array{
     *     recipients: int,
     *     unit_cost: float,
     *     total_cost: float,
     *     currency: string,
     *     category: string,
     *     balance: float,
     *     sufficient: bool,
     *     shortfall: float,
     *     message: string|null
     * }
     */
    public function evaluate(Campaign $campaign): array
    {
        $campaign->loadMissing('template');

        $recipients = $this->billableRecipientCount($campaign);
        $result = $this->evaluateForRecipients($recipients, $campaign->template?->category);
        $result['category'] = strtoupper(trim((string) ($campaign->template?->category ?? 'DEFAULT'))) ?: 'DEFAULT';

        return $result;
    }

    /**
     * @return array{
     *     recipients: int,
     *     unit_cost: float,
     *     total_cost: float,
     *     currency: string,
     *     balance: float,
     *     sufficient: bool,
     *     shortfall: float,
     *     message: string|null
     * }
     */
    public function evaluateForRecipients(int $recipients, ?string $category): array
    {
        $recipients = max(0, $recipients);
        $estimate = $this->costCalculator->estimateFor($recipients, $category);
        $balance = round($this->walletService->balance(), 2);
        $totalCost = (float) $estimate['total_cost'];

        $sufficient = true;
        $shortfall = 0.0;
        if ($recipients > 0) {
            if ($balance <= 0) {
                $sufficient = false;
                $shortfall = max($totalCost, 0.01);
            } elseif ($totalCost > 0 && $balance < $totalCost) {
                $sufficient = false;
                $shortfall = round($totalCost - $balance, 2);
            }
        }

        $message = null;
        if (! $sufficient) {
            $message = sprintf(
                'Insufficient wallet balance for this campaign. Audience: %s contacts, estimated cost: ₹%s, wallet: ₹%s (short by ₹%s). Please recharge before sending or scheduling.',
                number_format($recipients),
                number_format($totalCost, 2),
                number_format($balance, 2),
                number_format($shortfall, 2),
            );
        }

        return [
            'recipients' => $recipients,
            'unit_cost' => (float) $estimate['unit_cost'],
            'total_cost' => $totalCost,
            'currency' => (string) $estimate['currency'],
            'balance' => $balance,
            'sufficient' => $sufficient,
            'shortfall' => $shortfall,
            'message' => $message,
        ];
    }

    public function assertCanLaunch(Campaign $campaign): void
    {
        $result = $this->evaluate($campaign);
        if ($result['sufficient']) {
            return;
        }

        throw new HttpException(422, (string) $result['message']);
    }

    private function billableRecipientCount(Campaign $campaign): int
    {
        $pending = (int) CampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', CampaignRecipientStatus::Pending)
            ->count();

        // Resume / mid-send: only remaining pending matter for the wallet check.
        if (in_array($campaign->status, [CampaignStatus::Sending, CampaignStatus::Paused], true) && $pending > 0) {
            return $pending;
        }

        $total = max(0, (int) $campaign->total_recipients);

        return max($total, $pending);
    }
}
