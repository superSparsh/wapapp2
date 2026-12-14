<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Services;

use App\Domains\Inbox\Exceptions\InboundMediaDownloadException;
use App\Domains\Inbox\Jobs\SendOutboundMessageJob;
use App\Domains\Inbox\Jobs\StoreInboundMediaJob;
use App\Domains\Inbox\Support\InboxConversationWrites;
use App\Domains\Inbox\Support\InboxInteractivePreview;
use App\Domains\Inbox\Support\InboxPresenter;
use App\Domains\Notifications\Jobs\SendInboxFcmPushJob;
use App\Domains\Notifications\Services\FcmPushService;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappLine;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class InboxMessageService
{
    /**
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     has_more: bool,
     *     oldest_id: ?int
     * }
     */
    public function paginateMessages(
        Conversation $conversation,
        ?int $beforeId = null,
        ?int $lookbackDays = null,
        ?int $limit = null,
    ): array {
        $limit = max(1, min(
            (int) config('inbox.max_messages_per_load', 400),
            $limit ?? (int) config('inbox.messages_per_page', 50),
        ));

        $lookbackDays = $this->normalizeLookbackDays($lookbackDays);
        $since = now()->subDays($lookbackDays);

        $query = Message::query()
            ->select([
                'id',
                'uuid',
                'body',
                'direction',
                'status',
                'message_type',
                'metadata',
                'created_at',
                'sent_at',
                'delivered_at',
                'read_at',
                'failed_at',
                'failed_reason',
            ])
            ->where('conversation_id', $conversation->id)
            ->where('created_at', '>=', $since)
            ->when($beforeId !== null, fn ($builder) => $builder->where('id', '<', $beforeId))
            ->orderByDesc('id');

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $chronological = $rows->reverse()->values();

        $items = $chronological->map(fn (Message $message): array => $this->presentMessage($message))->all();

        return [
            'items' => $items,
            'has_more' => $hasMore,
            'oldest_id' => $chronological->first()?->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentMessage(Message $message): array
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $messageType = $message->message_type?->value ?? 'text';
        $interactive = isset($metadata['interactive']) && is_array($metadata['interactive'])
            ? $metadata['interactive']
            : null;

        $fileName = isset($metadata['file_name']) ? (string) $metadata['file_name'] : null;

        // Backfill remote URL / filename from raw webhook so we can download a lifetime local copy.
        if (is_array($metadata['raw_message'] ?? null)) {
            $raw = $metadata['raw_message'];
            $hasRemote = trim((string) ($metadata['media_url'] ?? $metadata['media_url_remote'] ?? '')) !== '';
            if (! $hasRemote) {
                foreach (['link', 'url', 'media_url'] as $key) {
                    if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                        $metadata['media_url'] = trim($raw[$key]);
                        break;
                    }
                }
                if (! isset($metadata['media_url'])) {
                    foreach (['video', 'image', 'audio', 'document', 'sticker'] as $nestedKey) {
                        if (! is_array($raw[$nestedKey] ?? null)) {
                            continue;
                        }
                        foreach (['link', 'url', 'media_url'] as $key) {
                            $nested = $raw[$nestedKey][$key] ?? null;
                            if (is_string($nested) && trim($nested) !== '') {
                                $metadata['media_url'] = trim($nested);
                                break 2;
                            }
                        }
                    }
                }
            }
            if ($fileName === null || $fileName === '') {
                foreach (['fileName', 'filename', 'file_name'] as $key) {
                    if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                        $fileName = trim($raw[$key]);
                        $metadata['file_name'] = $fileName;
                        break;
                    }
                }
            }
            if (! isset($metadata['file_type']) || trim((string) $metadata['file_type']) === '') {
                foreach (['mimeType', 'fileType', 'mime_type', 'file_type'] as $key) {
                    if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                        $metadata['file_type'] = trim($raw[$key]);
                        break;
                    }
                }
            }
        }

        if ($this->ensureInboundMediaStoredLocally($message, $metadata)) {
            $message->refresh();
            $metadata = is_array($message->metadata) ? $message->metadata : $metadata;
            if ($fileName === null || $fileName === '') {
                $fileName = isset($metadata['file_name']) ? (string) $metadata['file_name'] : null;
            }
        }

        $mediaUrl = InboxPresenter::displayMediaUrl($metadata);

        $interactivePreview = InboxInteractivePreview::build(
            $interactive,
            (string) ($message->body ?? ''),
            $metadata,
        );

        // Flow / interactive replies sometimes land as text/"Sent" - still render as interactive.
        if (
            $messageType !== 'interactive'
            && is_array($interactivePreview)
            && (
                ($interactivePreview['flow_reply'] ?? null) !== null
                || ($metadata['interactive_reply_type'] ?? '') !== ''
            )
        ) {
            $messageType = 'interactive';
        }

        $displayBody = (string) ($message->body ?? '');
        if (
            is_array($interactivePreview['flow_reply'] ?? null)
            && ($interactivePreview['body'] ?? '') !== ''
        ) {
            $displayBody = (string) $interactivePreview['body'];
        } else {
            $displayBody = InboxPresenter::displayBody(
                $displayBody,
                $message->message_type?->value ?? (is_string($message->message_type) ? $message->message_type : null),
            );
        }

        return [
            'id' => (int) $message->id,
            'uuid' => $message->uuid,
            'body' => $displayBody,
            'direction' => $message->direction->value,
            'status' => $message->status->value,
            'message_type' => $messageType,
            'time' => InboxPresenter::clockTime($message->created_at),
            'date_key' => InboxPresenter::dateKey($message->created_at),
            'date_label' => InboxPresenter::dateLabel($message->created_at),
            'created_at' => $message->created_at?->toIso8601String(),
            'is_outbound' => $message->direction === MessageDirection::Outbound,
            'media_url' => $mediaUrl !== '' ? $mediaUrl : null,
            'file_name' => $fileName !== '' ? $fileName : null,
            'latitude' => isset($metadata['latitude']) ? (float) $metadata['latitude'] : null,
            'longitude' => isset($metadata['longitude']) ? (float) $metadata['longitude'] : null,
            'contacts' => isset($metadata['contacts']) && is_array($metadata['contacts']) ? $metadata['contacts'] : null,
            'reaction_emoji' => isset($metadata['reaction_emoji']) ? (string) $metadata['reaction_emoji'] : null,
            'reacted_message_id' => isset($metadata['reacted_message_id']) ? (string) $metadata['reacted_message_id'] : null,
            'reaction_removed' => (bool) ($metadata['reaction_removed'] ?? false),
            'template_code' => isset($metadata['template_code']) ? (string) $metadata['template_code'] : null,
            'template_name' => isset($metadata['template_name']) ? (string) $metadata['template_name'] : null,
            'template_buttons' => isset($metadata['template_buttons']) && is_array($metadata['template_buttons'])
                ? $metadata['template_buttons']
                : [],
            'interactive' => $interactive,
            'interactive_preview' => $interactivePreview,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
            'failed_at' => $message->failed_at?->toIso8601String(),
            'failed_reason' => $message->failed_reason,
        ];
    }

    /**
     * Download inbound media onto the tenant disk so playback URLs never depend on expiring CDN links.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function ensureInboundMediaStoredLocally(Message $message, array &$metadata): bool
    {
        if ($message->direction !== MessageDirection::Inbound) {
            return false;
        }

        if (! in_array($message->message_type, [
            MessageType::Image,
            MessageType::Video,
            MessageType::Audio,
            MessageType::Document,
            MessageType::Sticker,
        ], true)) {
            return false;
        }

        $mediaService = app(InboxMediaService::class);
        if ($mediaService->hasPermanentPersistFailure($metadata)) {
            return false;
        }

        $disk = Storage::disk((string) config('whatsapp.media.disk', 'public'));
        $path = trim((string) ($metadata['media_path'] ?? ''));
        if ($path !== '' && $disk->exists($path)) {
            return false;
        }

        $original = is_array($message->metadata) ? $message->metadata : [];
        $merged = array_merge($original, $metadata);
        if ($merged !== $original) {
            $message->forceFill(['metadata' => $merged])->save();
            $metadata = $merged;
        }

        try {
            return $mediaService->persistInboundMessageMedia($message);
        } catch (InboundMediaDownloadException $e) {
            Log::warning('Inbox presentMessage local media store failed', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
                'permanent' => $e->isPermanent(),
            ]);

            if (! $e->isPermanent()) {
                $tenantId = trim((string) (tenant('id') ?? ''));
                if ($tenantId !== '') {
                    StoreInboundMediaJob::dispatch($tenantId, (int) $message->id)->afterResponse();
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('Inbox presentMessage local media store failed; queueing retry', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);

            $tenantId = trim((string) (tenant('id') ?? ''));
            if ($tenantId !== '') {
                StoreInboundMediaJob::dispatch($tenantId, (int) $message->id)->afterResponse();
            }

            return false;
        }
    }

    public function sendText(Conversation $conversation, string $body): Message
    {
        $body = trim($body);

        abort_if($body === '', 422, 'Message body is required.');

        $message = InboxConversationWrites::transaction(function () use ($conversation, $body): Message {
            $now = now();
            InboxConversationWrites::lock($conversation);

            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'body' => $body,
                'direction' => MessageDirection::Outbound,
                'message_type' => MessageType::Text,
                'status' => MessageStatus::Queued,
            ]);

            $conversation->forceFill([
                'last_message_at' => $now,
                'replied_at' => $now,
            ])->save();

            return $message->refresh();
        });

        SendOutboundMessageJob::dispatch($message->id);

        return $message;
    }

    public function markRead(Conversation $conversation): void
    {
        $shouldBroadcast = false;

        InboxConversationWrites::transaction(function () use ($conversation, &$shouldBroadcast): void {
            InboxConversationWrites::lock($conversation);

            Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', MessageDirection::Inbound)
                ->whereNot('status', MessageStatus::Read)
                ->update([
                    'status' => MessageStatus::Read,
                    'read_at' => now(),
                ]);

            if ($conversation->unread_count > 0) {
                $conversation->forceFill(['unread_count' => 0])->save();
                $shouldBroadcast = true;
            }
        });

        // Broadcast after the tenant transaction commits. shouldBroadcast() may call
        // tenancy()->central(), which would otherwise discard the unread clear.
        if ($shouldBroadcast) {
            app(InboxBroadcastService::class)->threadUpdated($conversation->refresh());
        }
    }

    /**
     * @param  array<int, int>  $conversationIds
     */
    public function markAllReadByIds(array $conversationIds): int
    {
        if ($conversationIds === []) {
            return 0;
        }

        return InboxConversationWrites::transaction(function () use ($conversationIds): int {
            $now = now();
            InboxConversationWrites::lockMany($conversationIds);

            Message::query()
                ->whereIn('conversation_id', $conversationIds)
                ->where('direction', MessageDirection::Inbound)
                ->whereNot('status', MessageStatus::Read)
                ->update([
                    'status' => MessageStatus::Read,
                    'read_at' => $now,
                ]);

            return Conversation::query()
                ->whereIn('id', $conversationIds)
                ->where('unread_count', '>', 0)
                ->update(['unread_count' => 0]);
        });
    }

    public function markAllReadForLine(
        WhatsappLine $line,
        InboxQueryService $queryService,
        ?int $lookbackDays = null,
        ?string $scope = null,
        ?array $assigneeFilter = null,
    ): int {
        return $this->markAllReadByIds(
            $queryService->unreadConversationIdsForBadge($line, $lookbackDays),
        );
    }

    public function recordInbound(
        Conversation $conversation,
        string $body,
        ?string $externalMessageId = null,
        MessageType $messageType = MessageType::Text,
    ): Message {
        $message = InboxConversationWrites::transaction(function () use ($conversation, $body, $externalMessageId, $messageType): Message {
            InboxConversationWrites::lock($conversation);

            if ($externalMessageId !== null && $externalMessageId !== '') {
                $existing = Message::query()
                    ->where('external_message_id', $externalMessageId)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $now = now();

            $created = Message::query()->create([
                'conversation_id' => $conversation->id,
                'body' => $body,
                'direction' => MessageDirection::Inbound,
                'message_type' => $messageType,
                'status' => MessageStatus::Delivered,
                'external_message_id' => $externalMessageId,
                'delivered_at' => $now,
            ]);

            Conversation::query()->whereKey($conversation->id)->increment('unread_count', 1, [
                'last_message_at' => $now,
            ]);
            $conversation->refresh();

            return $created;
        });

        try {
            app(InboxBroadcastService::class)->messageCreated($conversation->refresh(), $message);
        } catch (\Throwable $e) {
            Log::warning('Inbox inbound broadcast failed', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $push = app(FcmPushService::class);
            $tenantId = (string) (tenant('id') ?? '');
            if ($tenantId !== '' && $push->shouldSend()) {
                SendInboxFcmPushJob::dispatch(
                    $tenantId,
                    (int) $conversation->id,
                    (int) $message->id,
                )->afterCommit();
            } elseif ($tenantId !== '') {
                Log::notice('Inbox FCM not dispatched (disabled or credentials missing)', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Inbox inbound FCM dispatch failed', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $message;
    }

    private function normalizeLookbackDays(?int $lookbackDays): int
    {
        $lookbackDays ??= (int) config('inbox.default_lookback_days', 7);
        $allowed = config('inbox.allowed_lookback_days', [1, 3, 7, 90, 180, 365]);

        if (! in_array($lookbackDays, $allowed, true)) {
            return (int) config('inbox.default_lookback_days', 7);
        }

        return $lookbackDays;
    }
}
