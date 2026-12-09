<?php

declare(strict_types=1);

namespace App\Domains\Api\Support;

use App\Domains\Inbox\Support\InboxPresenter;
use App\Enums\MessageDirection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;

/**
 * Clean partner-facing shapes for the number-locked Inbox API.
 */
final class PartnerInboxPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function line(WhatsappLine $line): array
    {
        $phone = PhoneNormalizer::normalize((string) $line->phone) ?? (string) $line->phone;

        return [
            'uid' => $line->uuid,
            'phone' => $phone,
            'display_name' => $line->display_name,
            'is_default' => (bool) $line->is_default,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function conversation(Conversation $conversation, ?WhatsappLine $line = null): array
    {
        $linePhone = $line?->phone
            ?? $conversation->line_phone
            ?? $conversation->whatsappLine?->phone;

        $latest = $conversation->relationLoaded('latestMessage')
            ? $conversation->latestMessage
            : null;

        return [
            'id' => (int) $conversation->id,
            'uuid' => (string) $conversation->uuid,
            'contact_name' => $conversation->contact_name,
            'contact_phone' => PhoneNormalizer::normalize((string) $conversation->contact_phone)
                ?? (string) $conversation->contact_phone,
            'whatsapp_number' => $linePhone
                ? (PhoneNormalizer::normalize((string) $linePhone) ?? (string) $linePhone)
                : null,
            'unread_count' => (int) $conversation->unread_count,
            'last_message_at' => optional($conversation->last_message_at)?->toIso8601String(),
            'last_message_preview' => $latest !== null
                ? InboxPresenter::preview(
                    $latest->body,
                    120,
                    $latest->message_type?->value ?? (is_string($latest->message_type) ? $latest->message_type : null),
                )
                : null,
            'status' => $conversation->status?->value ?? (string) $conversation->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function message(Message $message, Conversation $conversation): array
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $direction = $message->direction instanceof MessageDirection
            ? $message->direction
            : MessageDirection::tryFrom((string) $message->direction);
        $isInbound = $direction === MessageDirection::Inbound;

        $interactiveType = isset($metadata['interactive_reply_type'])
            ? (string) $metadata['interactive_reply_type']
            : null;
        $interactiveReplyId = isset($metadata['interactive_reply_id'])
            ? (string) $metadata['interactive_reply_id']
            : (isset($metadata['reply_id']) ? (string) $metadata['reply_id'] : null);

        $mediaUrl = InboxPresenter::displayMediaUrl($metadata);

        return [
            'id' => (int) $message->id,
            'uuid' => (string) ($message->uuid ?? $message->id),
            'external_message_id' => $message->external_message_id
                ? (string) $message->external_message_id
                : null,
            'conversation_id' => (int) $conversation->id,
            'conversation_uuid' => (string) $conversation->uuid,
            'direction' => $isInbound ? 'inbound' : 'outbound',
            'message_type' => $message->message_type?->value
                ?? (is_string($message->message_type) ? $message->message_type : 'text'),
            'body' => (string) ($message->body ?? ''),
            'status' => $message->status?->value ?? (string) $message->status,
            'from' => $isInbound
                ? (PhoneNormalizer::normalize((string) $conversation->contact_phone) ?? (string) $conversation->contact_phone)
                : (PhoneNormalizer::normalize((string) ($conversation->line_phone ?? '')) ?? (string) ($conversation->line_phone ?? '')),
            'to' => $isInbound
                ? (PhoneNormalizer::normalize((string) ($conversation->line_phone ?? '')) ?? (string) ($conversation->line_phone ?? ''))
                : (PhoneNormalizer::normalize((string) $conversation->contact_phone) ?? (string) $conversation->contact_phone),
            'media_url' => $mediaUrl !== '' ? $mediaUrl : null,
            'file_name' => isset($metadata['file_name']) ? (string) $metadata['file_name'] : null,
            'is_interactive_reply' => $interactiveType !== null && $interactiveType !== '',
            'interactive_reply_type' => $interactiveType,
            'interactive_reply_id' => $interactiveReplyId,
            'created_at' => optional($message->created_at)?->toIso8601String(),
            'sent_at' => optional($message->sent_at)?->toIso8601String(),
            'delivered_at' => optional($message->delivered_at)?->toIso8601String(),
            'read_at' => optional($message->read_at)?->toIso8601String(),
        ];
    }
}
