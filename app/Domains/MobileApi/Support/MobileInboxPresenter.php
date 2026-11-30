<?php

declare(strict_types=1);

namespace App\Domains\MobileApi\Support;

use App\Domains\Inbox\Services\InboxMediaService;
use App\Domains\Inbox\Support\InboxInteractivePreview;
use App\Domains\Inbox\Support\InboxPresenter;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;

final class MobileInboxPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function line(WhatsappLine $line): array
    {
        return [
            'id' => $line->id,
            'uuid' => $line->uuid,
            'phone' => (string) $line->phone,
            'whatsapp_number' => (string) $line->phone,
            'display_name' => $line->displayLabel(),
            'is_default' => (bool) $line->is_default,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function conversation(Conversation $conversation): array
    {
        $latest = $conversation->relationLoaded('latestMessage')
            ? $conversation->latestMessage
            : $conversation->latestMessage()->first();

        $isAi = $conversation->response_type?->isAi() ?? false;
        $customerPhone = (string) $conversation->contact_phone;
        $customerName = (string) ($conversation->contact_name ?: $conversation->contact_phone);
        $linePhone = (string) ($conversation->line_phone ?: '');
        $latestBody = $latest?->body;
        $latestAt = ($latest?->created_at ?? $conversation->last_message_at)?->toIso8601String();
        $msgType = $latest?->message_type?->value ?? 'text';

        return [
            // 2.0 / docs fields
            'id' => $conversation->id,
            'uuid' => $conversation->uuid,
            'customer_phone' => $customerPhone,
            'customer_name' => $customerName,
            'whatsapp_number' => $linePhone,
            'last_message' => $latestBody,
            'last_message_time' => ($conversation->last_message_at ?? $latest?->created_at)?->toIso8601String(),
            'latest_msg' => $latestBody,
            'latest_msg_type' => $msgType,
            'latest_msg_time' => $latestAt,
            'unread_count' => (int) $conversation->unread_count,
            'response_type' => $conversation->response_type?->value ?? 'human_response',
            'status' => $conversation->status?->value ?? 'open',
            'is_ai_enabled' => $isAi,
            // Legacy leftDataForOpen / SubReply field aliases (mobile app parsers)
            'sender_name' => $customerName,
            'msg_from' => $customerPhone,
            'msg_to' => $linePhone,
            'msg_created_at' => $latestAt,
            'msg_type' => $msgType,
            'msg_status' => $latest?->status?->value ?? null,
        ];
    }

    /**
     * Legacy mobile chat bubble fields (`frnd` = inbound, `my` = outbound).
     *
     * @return array<string, mixed>
     */
    public static function legacyChatMessage(Message $message, Conversation $conversation): array
    {
        $direction = $message->direction?->value ?? 'outbound';
        $isInbound = $direction === 'inbound';
        $type = $isInbound ? 'frnd' : 'my';
        $body = (string) ($message->body ?? '');
        $createdAt = $message->created_at?->toIso8601String();
        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $mediaUrl = InboxPresenter::displayMediaUrl($metadata);
        $fileName = isset($metadata['file_name']) ? (string) $metadata['file_name'] : null;
        $fileSize = isset($metadata['file_size']) ? (int) $metadata['file_size'] : null;
        $mime = isset($metadata['mime'])
            ? (string) $metadata['mime']
            : (isset($metadata['mime_type']) ? (string) $metadata['mime_type'] : null);

        // Backfill older inbound media from raw webhook payload (web parity).
        if (($mediaUrl === null || $mediaUrl === '') && is_array($metadata['raw_message'] ?? null)) {
            $raw = $metadata['raw_message'];
            foreach (['link', 'url', 'media_url'] as $key) {
                if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                    $mediaUrl = trim($raw[$key]);
                    break;
                }
            }
            if ($fileName === null || $fileName === '') {
                foreach (['fileName', 'filename', 'file_name'] as $key) {
                    if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                        $fileName = trim($raw[$key]);
                        break;
                    }
                }
            }
        }

        $mediaUrl = self::toMobileMediaUrl($mediaUrl, $metadata);

        $interactive = isset($metadata['interactive']) && is_array($metadata['interactive'])
            ? $metadata['interactive']
            : null;
        $interactivePreview = InboxInteractivePreview::build(
            $interactive,
            $body,
            $metadata,
        );

        $messageType = $message->message_type?->value ?? 'text';
        // Match web inbox: flow submits still render as interactive even if stored as text.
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

        if (
            is_array($interactivePreview['flow_reply'] ?? null)
            && ($interactivePreview['body'] ?? '') !== ''
        ) {
            $body = (string) $interactivePreview['body'];
        }

        $mediaType = $metadata['file_type']
            ?? $mime
            ?? (in_array($messageType, ['image', 'video', 'audio', 'document', 'sticker'], true)
                ? $messageType
                : null);

        return [
            'id' => (int) $message->id,
            'sub_reply_id' => (int) $conversation->id,
            'msg' => $body,
            'message' => $body,
            'body' => $body,
            'type' => $type,
            'direction' => $isInbound ? 'incoming' : 'outgoing',
            'msg_from' => $isInbound ? (string) $conversation->contact_phone : (string) ($conversation->line_phone ?? ''),
            'msg_to' => $isInbound ? (string) ($conversation->line_phone ?? '') : (string) $conversation->contact_phone,
            'message_type' => $messageType,
            'media_url' => $mediaUrl !== '' ? $mediaUrl : null,
            'media_type' => $mediaType,
            'file_name' => ($fileName !== null && $fileName !== '') ? $fileName : null,
            'file_size' => $fileSize,
            'mime' => $mime,
            'reaction_emoji' => isset($metadata['reaction_emoji']) ? (string) $metadata['reaction_emoji'] : null,
            'reacted_message_id' => isset($metadata['reacted_message_id']) ? (string) $metadata['reacted_message_id'] : null,
            'reaction_removed' => (bool) ($metadata['reaction_removed'] ?? false),
            'interactive' => $interactive,
            'interactive_preview' => $interactivePreview,
            'message_id' => $message->external_message_id ?: (string) $message->id,
            'status' => $message->status?->value ?? 'sent',
            'is_read' => $message->read_at !== null || ($message->status?->value === 'read'),
            'timestamp' => $createdAt,
            'created_at' => $createdAt,
            'updated_at' => $message->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Prefer JWT mobile media stream for tenant disk paths (web /inbox/media needs cookies).
     *
     * @param  array<string, mixed>  $metadata
     */
    private static function toMobileMediaUrl(?string $displayUrl, array $metadata): ?string
    {
        $mediaService = app(InboxMediaService::class);
        $path = trim(str_replace('\\', '/', (string) ($metadata['media_path'] ?? '')), '/');

        if ($path !== '' && $mediaService->isInboxMediaPath($path)) {
            return url('/api/v1/mobile/inbox/media/'.$path);
        }

        $raw = trim((string) $displayUrl);
        if ($raw === '') {
            return null;
        }

        if (preg_match('#/inbox/media/(.+)$#', $raw, $matches) === 1) {
            return url('/api/v1/mobile/inbox/media/'.ltrim($matches[1], '/'));
        }

        if ($mediaService->isInboxMediaPath(ltrim($raw, '/'))) {
            return url('/api/v1/mobile/inbox/media/'.ltrim($raw, '/'));
        }

        return $raw;
    }

    /**
     * @param  iterable<int, Message>  $messages
     * @return list<array<string, mixed>>
     */
    public static function legacyChatMessages(iterable $messages, Conversation $conversation): array
    {
        $out = [];
        foreach ($messages as $message) {
            if ($message instanceof Message) {
                $out[] = self::legacyChatMessage($message, $conversation);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function assignedNumber(WhatsappLine $line): array
    {
        $raw = (string) $line->phone;
        $phone = preg_replace('/\D+/', '', $raw) ?: $raw;
        $verifiedName = $line->display_name;
        $createdAt = $line->created_at?->toIso8601String() ?? now()->toIso8601String();
        $updatedAt = $line->updated_at?->toIso8601String() ?? $createdAt;

        return [
            'id' => $line->id,
            'customer_id' => 0,
            'uuid' => $line->uuid,
            'phone' => $phone,
            'value' => $phone,
            'whatsapp_number' => $phone,
            'verified_name' => $verifiedName,
            'display_name' => $line->displayLabel(),
            'label' => $line->displayLabel(),
            // Flutter AssignedNumbersData expects these Meta-style fields.
            'verification_status' => 'VERIFIED',
            'message_limiter' => (string) ($line->messaging_limit_tier ?? 'TIER_1K'),
            'name_status' => 'APPROVED',
            'new_name_status' => 'NONE',
            'quality_rating' => 'GREEN',
            'status' => 'CONNECTED',
            'status_callback_url' => null,
            'status_queue' => null,
            'up_callback_url' => null,
            'up_queue' => null,
            'is_default' => (bool) $line->is_default,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'assigned_at' => $createdAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function message(Message $message): array
    {
        return [
            'id' => $message->id,
            'message_id' => $message->external_message_id ?: (string) $message->id,
            'body' => $message->body,
            'direction' => $message->direction?->value ?? 'outbound',
            'message_type' => $message->message_type?->value ?? 'text',
            'status' => $message->status?->value ?? 'queued',
            'timestamp' => ($message->sent_at ?? $message->created_at)?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        return PhoneNormalizer::normalize($phone) ?? preg_replace('/\D+/', '', $phone);
    }
}
