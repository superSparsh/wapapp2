<?php

declare(strict_types=1);

namespace App\Domains\MobileApi\Support;

use App\Domains\Inbox\Jobs\StoreInboundMediaJob;
use App\Domains\Inbox\Services\InboxMediaService;
use App\Domains\Inbox\Support\InboxInteractivePreview;
use App\Domains\Inbox\Support\InboxPresenter;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Log;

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
        $latestAt = ($latest?->created_at ?? $conversation->last_message_at)?->toIso8601String();
        $msgType = $latest?->message_type?->value ?? 'text';
        $latestPreview = self::conversationPreview($latest);

        return [
            // 2.0 / docs fields
            'id' => $conversation->id,
            'uuid' => $conversation->uuid,
            'customer_phone' => $customerPhone,
            'customer_name' => $customerName,
            'whatsapp_number' => $linePhone,
            'last_message' => $latestPreview,
            'last_message_time' => ($conversation->last_message_at ?? $latest?->created_at)?->toIso8601String(),
            'latest_msg' => $latestPreview,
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
        $fileName = isset($metadata['file_name']) ? (string) $metadata['file_name'] : null;
        $fileSize = isset($metadata['file_size']) ? (int) $metadata['file_size'] : null;
        $mime = isset($metadata['mime'])
            ? (string) $metadata['mime']
            : (isset($metadata['mime_type']) ? (string) $metadata['mime_type'] : null);
        if (($mime === null || $mime === '') && isset($metadata['file_type'])) {
            $mime = (string) $metadata['file_type'];
        }

        // Backfill older inbound media from raw webhook payload, then store a lifetime local copy.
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
                if (($fileName === null || $fileName === '') && is_array($raw['document'] ?? null)) {
                    foreach (['fileName', 'filename', 'file_name', 'name'] as $key) {
                        $nestedName = $raw['document'][$key] ?? null;
                        if (is_string($nestedName) && trim($nestedName) !== '') {
                            $fileName = trim($nestedName);
                            $metadata['file_name'] = $fileName;
                            break;
                        }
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
                if ((! isset($metadata['file_type']) || trim((string) $metadata['file_type']) === '')
                    && is_array($raw['document'] ?? null)) {
                    foreach (['mimeType', 'fileType', 'mime_type', 'file_type'] as $key) {
                        $nestedType = $raw['document'][$key] ?? null;
                        if (is_string($nestedType) && trim($nestedType) !== '') {
                            $metadata['file_type'] = trim($nestedType);
                            break;
                        }
                    }
                }
            }
        }

        if (self::ensureInboundMediaStoredLocally($message, $metadata)) {
            $message->refresh();
            $metadata = is_array($message->metadata) ? $message->metadata : $metadata;
            if ($fileName === null || $fileName === '') {
                $fileName = isset($metadata['file_name']) ? (string) $metadata['file_name'] : null;
            }
        }

        $mediaUrl = InboxPresenter::displayMediaUrl($metadata);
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
            return self::withAccessToken(
                self::withDownloadFilename(url('/api/v1/mobile/inbox/media/'.$path), $metadata)
            );
        }

        $raw = trim((string) $displayUrl);
        if ($raw === '') {
            return null;
        }

        if (preg_match('#/inbox/media/(.+)$#', $raw, $matches) === 1) {
            return self::withAccessToken(
                self::withDownloadFilename(
                    url('/api/v1/mobile/inbox/media/'.ltrim($matches[1], '/')),
                    $metadata,
                )
            );
        }

        if ($mediaService->isInboxMediaPath(ltrim($raw, '/'))) {
            return self::withAccessToken(
                self::withDownloadFilename(
                    url('/api/v1/mobile/inbox/media/'.ltrim($raw, '/')),
                    $metadata,
                )
            );
        }

        // Never hand expiring CDN/OSS URLs to the app - require a local lifetime copy.
        if (preg_match('#^https?://#i', $raw) === 1) {
            return null;
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function withDownloadFilename(string $url, array $metadata): string
    {
        $fileName = trim((string) ($metadata['file_name'] ?? ''));
        if ($fileName === '' || str_contains($url, 'filename=')) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'filename='.rawurlencode(basename($fileName));
    }

    /**
     * Native audio/image widgets often cannot attach Authorization headers.
     * Embed the current JWT so GET /media/... works with ?access_token= (AuthenticateJwt).
     */
    private static function withAccessToken(string $url): string
    {
        $token = request()->bearerToken();
        if (! is_string($token) || $token === '') {
            $queryToken = request()->query('access_token');
            $token = is_string($queryToken) && $queryToken !== '' ? $queryToken : null;
        }

        if ($token === null || $token === '') {
            return $url;
        }

        if (str_contains($url, 'access_token=')) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'access_token='.rawurlencode($token);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function ensureInboundMediaStoredLocally(Message $message, array &$metadata): bool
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

        $path = trim((string) ($metadata['media_path'] ?? ''));
        if ($path !== '' && $mediaService->isInboxMediaPath($path)) {
            try {
                $disk = \Illuminate\Support\Facades\Storage::disk((string) config('whatsapp.media.disk', 'public'));
                if ($disk->exists($path)) {
                    return false;
                }
            } catch (\Throwable) {
                // Fall through and re-download.
            }
        }

        $original = is_array($message->metadata) ? $message->metadata : [];
        $merged = array_merge($original, $metadata);
        if ($merged !== $original) {
            $message->forceFill(['metadata' => $merged])->save();
            $metadata = $merged;
        }

        try {
            return $mediaService->persistInboundMessageMedia($message);
        } catch (\App\Domains\Inbox\Exceptions\InboundMediaDownloadException $e) {
            Log::warning('Mobile inbox local media store failed', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
                'permanent' => $e->isPermanent(),
            ]);

            if (! $e->isPermanent()) {
                $tenantId = trim((string) (tenant('id') ?? ''));
                if ($tenantId !== '') {
                    // afterResponse: sync queue must not 500 the chat open if CDN download fails.
                    StoreInboundMediaJob::dispatch($tenantId, (int) $message->id)->afterResponse();
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('Mobile inbox local media store failed; queueing retry', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);

            $tenantId = trim((string) (tenant('id') ?? ''));
            if ($tenantId !== '') {
                // afterResponse: sync queue must not 500 the chat open if CDN download fails.
                StoreInboundMediaJob::dispatch($tenantId, (int) $message->id)->afterResponse();
            }

            return false;
        }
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

    /**
     * Inbox list preview under the contact name.
     * Media messages often have an empty body - show Photo/Video/etc instead.
     */
    private static function conversationPreview(?Message $latest): string
    {
        if ($latest === null) {
            return '';
        }

        $body = trim((string) ($latest->body ?? ''));
        $type = strtolower((string) ($latest->message_type?->value ?? 'text'));
        $metadata = is_array($latest->metadata) ? $latest->metadata : [];
        $fileName = trim((string) ($metadata['file_name'] ?? ''));

        $looksLikePath = $body !== '' && (
            str_contains($body, '/inbox/')
            || str_contains($body, '/storage/')
            || str_starts_with($body, 'inbox/')
            || preg_match('/\.(jpe?g|png|gif|webp|mp4|mov|mkv|mp3|ogg|wav|m4a|pdf|docx?|xlsx?|pptx?|zip)$/i', $body) === 1
        );

        if ($body !== '' && ! $looksLikePath) {
            return $body;
        }

        return match ($type) {
            'image', 'sticker' => 'Photo',
            'video' => 'Video',
            'audio', 'voice', 'ptt' => 'Audio',
            'document' => $fileName !== '' ? $fileName : 'Document',
            'location' => 'Location',
            'contact', 'contacts' => 'Contact',
            'template' => $body !== '' && ! $looksLikePath ? $body : 'Template',
            'interactive' => $body !== '' && ! $looksLikePath ? $body : 'Interactive message',
            default => $fileName !== '' ? $fileName : ($looksLikePath ? 'Attachment' : $body),
        };
    }
}
