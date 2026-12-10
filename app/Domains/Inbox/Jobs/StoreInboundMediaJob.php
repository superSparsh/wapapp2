<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Jobs;

use App\Domains\Inbox\Exceptions\InboundMediaDownloadException;
use App\Domains\Inbox\Services\InboxBroadcastService;
use App\Domains\Inbox\Services\InboxMediaService;
use App\Models\Message;
use App\Models\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class StoreInboundMediaJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    /** Prevent duplicate jobs for the same message while one is pending. */
    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $tenantId,
        public readonly int $messageId,
    ) {}

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->messageId;
    }

    public function handle(InboxMediaService $mediaService): void
    {
        $tenant = tenancy()->central(fn () => Tenant::query()->find($this->tenantId));
        if ($tenant === null) {
            return;
        }

        $alreadyOnTenant = tenancy()->initialized
            && (string) tenant('id') === (string) $this->tenantId;

        if (! $alreadyOnTenant) {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            tenancy()->initialize($tenant);
        }

        try {
            $message = Message::query()->find($this->messageId);
            if ($message === null) {
                return;
            }

            $metadata = is_array($message->metadata) ? $message->metadata : [];
            if ($mediaService->hasPermanentPersistFailure($metadata)) {
                return;
            }

            if (! $mediaService->persistInboundMessageMedia($message)) {
                return;
            }

            try {
                app(InboxBroadcastService::class)->messageStatusUpdated($message->refresh());
            } catch (Throwable) {
                // Best-effort realtime media URL update.
            }
        } catch (InboundMediaDownloadException $e) {
            Log::warning('StoreInboundMediaJob failed', [
                'tenant_id' => $this->tenantId,
                'message_id' => $this->messageId,
                'error' => $e->getMessage(),
                'permanent' => $e->isPermanent(),
            ]);

            // Permanent HTTP failures are recorded inside persistInboundMessageMedia.
            // Do not retry - rethrowing would burn the remaining tries for nothing.
            if ($e->isPermanent()) {
                return;
            }

            throw $e;
        } catch (Throwable $e) {
            Log::warning('StoreInboundMediaJob failed', [
                'tenant_id' => $this->tenantId,
                'message_id' => $this->messageId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } finally {
            if (! $alreadyOnTenant && tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}
