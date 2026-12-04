<?php

declare(strict_types=1);

namespace App\Domains\Webhooks\Services;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookSubscriptionStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Models\WhatsappLine;
use App\Support\ListingSort;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class WebhookSubscriptionService
{
    public function __construct(
        private readonly WebhookDeliveryService $deliveryService,
        private readonly NewLeadWebhookPayloadBuilder $payloadBuilder,
    ) {}
    /**
     * Paginated subscriptions with delivery counts.
     */
    public function index(
        ?string $search = null,
        int $perPage = 15,
        string $sort = 'created_at',
        string $direction = 'desc',
    ): LengthAwarePaginator {
        $query = WebhookSubscription::query()
            ->with('whatsappLine:id,phone,display_name,is_default')
            ->when($search, function ($q) use ($search): void {
                $q->where(function ($inner) use ($search): void {
                    $inner->where('description', 'LIKE', "%{$search}%")
                        ->orWhere('url', 'LIKE', "%{$search}%");
                });
            })
            ->withCount([
                'deliveries',
                'deliveries as sent_count' => fn ($q) => $q->where('status', WebhookDeliveryStatus::Sent),
                'deliveries as failed_count' => fn ($q) => $q->where('status', WebhookDeliveryStatus::Failed),
            ]);

        ListingSort::apply($query, $sort, $direction, [
            'created_at' => 'created_at',
            'description' => 'description',
            'status' => 'status',
            'last_triggered_at' => 'last_triggered_at',
        ], 'created_at');

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Create a subscription with auto-generated secret key.
     */
    public function store(array $data): WebhookSubscription
    {
        $data['secret_key'] = Str::random(32);

        return WebhookSubscription::query()->create($data);
    }

    /**
     * Update a subscription.
     */
    public function update(WebhookSubscription $subscription, array $data): WebhookSubscription
    {
        $subscription->update($data);

        return $subscription->fresh();
    }

    /**
     * Delete a subscription (cascade deletes deliveries via FK).
     */
    public function destroy(WebhookSubscription $subscription): void
    {
        $subscription->delete();
    }

    /**
     * Toggle Active <-> Inactive.
     */
    public function toggleStatus(WebhookSubscription $subscription): WebhookSubscription
    {
        $newStatus = $subscription->status === WebhookSubscriptionStatus::Active
            ? WebhookSubscriptionStatus::Inactive
            : WebhookSubscriptionStatus::Active;

        $subscription->update(['status' => $newStatus]);

        return $subscription->fresh();
    }

    /**
     * Regenerate the secret key and return it.
     */
    public function regenerateSecret(WebhookSubscription $subscription): string
    {
        $newKey = Str::random(32);
        $subscription->update(['secret_key' => $newKey]);

        return $newKey;
    }

    /**
     * Send a test payload to the subscription URL and record the delivery.
     */
    public function testDelivery(WebhookSubscription $subscription, ?string $leadPhone = null): WebhookDelivery
    {
        $line = $subscription->whatsappLine
            ?? ($subscription->whatsapp_line_id
                ? WhatsappLine::query()->find($subscription->whatsapp_line_id)
                : null);

        return $this->deliveryService->dispatch(
            $subscription,
            'new_lead',
            $this->buildTestPayload($line, $leadPhone),
        );
    }

    /**
     * Probe an arbitrary URL with a sample new_lead payload (no subscription required).
     *
     * @return array{success: bool, message: string, status?: int}
     */
    public function testUrl(string $url, ?WhatsappLine $line = null, ?string $leadPhone = null): array
    {
        return $this->deliveryService->probeUrl(
            $url,
            'new_lead',
            $this->buildTestPayload($line, $leadPhone),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTestPayload(?WhatsappLine $line = null, ?string $leadPhone = null): array
    {
        return $this->payloadBuilder->sample($line, $leadPhone);
    }
}
