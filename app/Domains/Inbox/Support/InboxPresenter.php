<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class InboxPresenter
{
    public static function initials(?string $name, ?string $phone = null): string
    {
        $name = trim((string) $name);

        if ($name !== '') {
            $parts = preg_split('/\s+/', $name) ?: [];

            if (count($parts) >= 2) {
                return strtoupper(substr($parts[0], 0, 1).substr($parts[1], 0, 1));
            }

            return strtoupper(substr($name, 0, 2));
        }

        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return $digits !== '' ? strtoupper(substr($digits, -2)) : '??';
    }

    public static function relativeTime(?\DateTimeInterface $at): string
    {
        if ($at === null) {
            return '';
        }

        return Carbon::instance($at)->diffForHumans(short: true);
    }

    /**
     * Clock time inside a chat bubble (WhatsApp-style).
     */
    public static function clockTime(?\DateTimeInterface $at): string
    {
        if ($at === null) {
            return '';
        }

        return Carbon::instance($at)->timezone(config('app.timezone'))->format('g:i A');
    }

    /**
     * Day key for grouping messages (Y-m-d in app timezone).
     */
    public static function dateKey(?\DateTimeInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        return Carbon::instance($at)->timezone(config('app.timezone'))->toDateString();
    }

    /**
     * WhatsApp-style day chip: Today / Yesterday / weekday / full date.
     */
    public static function dateLabel(?\DateTimeInterface $at): string
    {
        if ($at === null) {
            return '';
        }

        $date = Carbon::instance($at)->timezone(config('app.timezone'))->startOfDay();
        $today = now()->timezone(config('app.timezone'))->startOfDay();

        if ($date->equalTo($today)) {
            return 'Today';
        }

        if ($date->equalTo($today->copy()->subDay())) {
            return 'Yesterday';
        }

        if ($date->greaterThan($today->copy()->subDays(6))) {
            return $date->format('l');
        }

        return $date->format('j F Y');
    }

    public static function preview(?string $body, int $limit = 80, ?string $messageType = null): string
    {
        $body = InboxNoticeCopy::display($body, $messageType);

        if ($body === '') {
            return '';
        }

        return Str::limit($body, $limit);
    }

    public static function displayBody(?string $body, ?string $messageType = null): string
    {
        return InboxNoticeCopy::display($body, $messageType);
    }

    public static function threadTitle(?string $name, ?string $phone): string
    {
        $name = trim((string) $name);

        if ($name !== '' && ! preg_match('/^unknown(\s+user)?$/i', $name)) {
            return $name;
        }

        $phone = trim((string) $phone);

        if ($phone !== '' && ! preg_match('/^unknown(\s+user)?$/i', $phone)) {
            return $phone;
        }

        return '';
    }

    public static function threadPhoneSubtitle(?string $name, ?string $phone): ?string
    {
        $name = trim((string) $name);
        $phone = trim((string) $phone);

        if ($phone === '' || $name === '' || $name === $phone) {
            return null;
        }

        return $phone;
    }

    /**
     * URL to show in the inbox UI.
     * Prefer local tenant disk copies (media_path / media_url_local) for both
     * outbound and inbound media via the auth-gated stream route.
     * Outbound also keeps an Alibaba OSS URL for WhatsApp delivery; inbound keeps
     * the original remote URL as media_url_remote for fallback/retry.
     * Legacy /storage/... URLs 403 under filesystem tenancy.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function displayMediaUrl(array $metadata): ?string
    {
        $mediaService = app(\App\Domains\Inbox\Services\InboxMediaService::class);

        $path = trim((string) ($metadata['media_path'] ?? ''));
        if ($path !== '') {
            $fromPath = $mediaService->displayUrl(null, $path);
            if ($fromPath !== null && $fromPath !== '') {
                return $fromPath;
            }
        }

        foreach (['media_url_local', 'media_url'] as $key) {
            $value = trim((string) ($metadata[$key] ?? ''));
            if ($value === '') {
                continue;
            }

            $resolved = $mediaService->displayUrl($value, null);
            if ($resolved === null || $resolved === '') {
                continue;
            }

            // Lifetime playback must use our auth-gated stream — bare CDN/OSS URLs expire / CORS-break <audio>.
            if (preg_match('#^https?://#i', $resolved) === 1 && ! str_contains($resolved, '/inbox/media/')) {
                continue;
            }

            return $resolved;
        }

        return null;
    }

    /**
     * Cursor uses the DB datetime string (not unix ts) so MySQL TIMESTAMP/timezone
     * comparisons stay exact — critical when thousands of campaign chats share a second.
     */
    public static function encodeCursor(?\DateTimeInterface $at, int $id): ?string
    {
        if ($at === null) {
            return null;
        }

        return Carbon::instance($at)->format('Y-m-d H:i:s').'|'.$id;
    }

    /**
     * @return array{0: ?Carbon, 1: ?int}
     */
    public static function decodeCursor(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }

        if (! str_contains($cursor, '|')) {
            return [null, null];
        }

        [$stamp, $id] = explode('|', $cursor, 2);

        if (! is_numeric($id)) {
            return [null, null];
        }

        $id = (int) $id;

        // Legacy unix-timestamp cursors (pre datetime-string format).
        if (is_numeric($stamp)) {
            return [Carbon::createFromTimestamp((int) $stamp), $id];
        }

        try {
            return [
                Carbon::createFromFormat('Y-m-d H:i:s', $stamp, config('app.timezone'))
                    ?: Carbon::parse($stamp, config('app.timezone')),
                $id,
            ];
        } catch (\Throwable) {
            return [null, null];
        }
    }
}
