<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Support;

/**
 * Turns WhatsApp/BSP technical inbound labels into short layman-friendly inbox copy.
 */
final class InboxNoticeCopy
{
    public const USER_PREFERENCES = 'This contact updated their marketing message preferences on WhatsApp (they stopped or resumed promotional messages). No reply is needed.';

    public const UNSUPPORTED = 'This contact sent a message that WhatsApp does not share with businesses (for example a poll, view-once, edit, or disappearing message). The content is not available here.';

    public const UNKNOWN = 'WhatsApp sent an update that is not a regular chat message. The content is not available here.';

    public const USER_CHANGED_NUMBER = 'This contact changed their WhatsApp phone number.';

    public const USER_IDENTITY_CHANGED = 'This contact\'s WhatsApp identity was updated.';

    public const REQUEST_WELCOME = 'This contact opened the chat and is ready to message you.';

    public const REACTION_REMOVED = 'This contact removed their reaction.';

    public const GENERIC_SYSTEM = 'WhatsApp system update for this chat. This is not a message from the contact.';

    /**
     * Map stored/raw body (+ optional type) to display text. Leaves normal chat text unchanged.
     */
    public static function display(?string $body, ?string $messageType = null): string
    {
        $body = trim((string) $body);
        $type = strtolower(trim((string) $messageType));

        if ($type === 'system' && $body === '') {
            return self::GENERIC_SYSTEM;
        }

        if ($body === '') {
            return match ($type) {
                'unsupported', 'unknown' => self::UNSUPPORTED,
                'system' => self::GENERIC_SYSTEM,
                default => '',
            };
        }

        $mapped = self::mapLabel($body);
        if ($mapped !== null) {
            return $mapped;
        }

        if (in_array($type, ['unsupported', 'unknown'], true)) {
            return self::UNSUPPORTED;
        }

        // "[UNSUPPORTED message]", "[IMAGE message]", etc.
        if (preg_match('/^\[([A-Za-z0-9_ -]+) message\]$/i', $body, $matches) === 1) {
            $inner = strtoupper(trim($matches[1]));

            return match ($inner) {
                'UNSUPPORTED', 'UNKNOWN' => self::UNSUPPORTED,
                'SYSTEM' => self::GENERIC_SYSTEM,
                'USER_PREFERENCES', 'USER PREFERENCES', 'USERPREFERENCES' => self::USER_PREFERENCES,
                'REQUEST_WELCOME', 'REQUEST WELCOME' => self::REQUEST_WELCOME,
                'USER_CHANGED_NUMBER', 'USER CHANGED NUMBER' => self::USER_CHANGED_NUMBER,
                'USER_IDENTITY_CHANGED', 'USER IDENTITY CHANGED', 'USER_CHANGED_USER_ID' => self::USER_IDENTITY_CHANGED,
                'IMAGE' => 'Photo received.',
                'VIDEO' => 'Video received.',
                'AUDIO', 'VOICE', 'PTT' => 'Voice / audio message received.',
                'DOCUMENT' => 'Document received.',
                'STICKER' => 'Sticker received.',
                'LOCATION' => 'Location shared.',
                'CONTACT', 'CONTACTS' => 'Contact card shared.',
                'REACTION' => 'Reaction received.',
                'ORDER' => 'Order update received.',
                default => 'WhatsApp sent a special update ('.$matches[1].'). This is not a normal text message.',
            };
        }

        return $body;
    }

    /**
     * Prefer friendly copy when ingesting new inbound webhook rows.
     */
    public static function forInboundType(string $type, ?string $body = null): string
    {
        $typeKey = strtoupper(trim($type));
        $body = trim((string) $body);

        return match ($typeKey) {
            'UNSUPPORTED', 'UNKNOWN' => self::UNSUPPORTED,
            'SYSTEM' => self::display($body !== '' ? $body : null, 'system'),
            'REQUEST_WELCOME' => self::REQUEST_WELCOME,
            'USER_PREFERENCES', 'USERPREFERENCES' => self::USER_PREFERENCES,
            default => self::display($body !== '' ? $body : ('['.$typeKey.' message]'), strtolower($typeKey)),
        };
    }

    private static function mapLabel(string $body): ?string
    {
        $normalized = strtolower(trim($body));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $compact = str_replace(['_', '-'], ' ', $normalized);

        if (
            $compact === 'user preferences'
            || $compact === 'user preference'
            || $compact === 'userpreferences'
            || $compact === 'user requested to stop marketing messages'
            || $compact === 'user requested to resume marketing messages'
            || str_contains($normalized, 'user_preferences')
            || str_contains($compact, 'user preferences message')
        ) {
            return self::USER_PREFERENCES;
        }

        if (
            $compact === 'unsupported'
            || $compact === 'unsupported message'
            || $compact === 'unsupported message type'
            || $compact === 'message type unknown'
            || $compact === 'message type is not currently supported'
            || $compact === 'message type is currently not supported'
            || str_starts_with($compact, 'unsupported message')
        ) {
            return self::UNSUPPORTED;
        }

        if ($compact === 'unknown' || $compact === 'unknown message') {
            return self::UNKNOWN;
        }

        if (
            $compact === 'user changed number'
            || $compact === 'user_changed_number'
            || str_contains($compact, 'changed their phone number')
            || str_contains($compact, 'user changed number')
        ) {
            return self::USER_CHANGED_NUMBER;
        }

        if (
            $compact === 'user identity changed'
            || $compact === 'user_identity_changed'
            || $compact === 'user changed user id'
            || $compact === 'user_changed_user_id'
        ) {
            return self::USER_IDENTITY_CHANGED;
        }

        if ($compact === 'request welcome' || $compact === 'request_welcome') {
            return self::REQUEST_WELCOME;
        }

        if ($compact === 'reaction removed') {
            return self::REACTION_REMOVED;
        }

        return null;
    }
}
