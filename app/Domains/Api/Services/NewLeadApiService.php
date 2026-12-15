<?php

declare(strict_types=1);

namespace App\Domains\Api\Services;

use App\Domains\Webhooks\Services\NewLeadWebhookPayloadBuilder;
use App\Enums\MessageDirection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class NewLeadApiService
{
    public function __construct(
        private readonly NewLeadWebhookPayloadBuilder $payloadBuilder,
    ) {}

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     business_phone?: string|null,
     *     phone?: string|null,
     *     search?: string|null,
     *     per_page?: int,
     *     page?: int
     * }  $filters
     * @return array{paginator: LengthAwarePaginator<int, Message>, from_date: ?string, to_date: ?string}
     */
    public function list(array $filters): array
    {
        $from = $this->boundary($filters['from_date'] ?? null, false);
        $to = $this->boundary($filters['to_date'] ?? null, true);

        $query = Message::query()
            ->where('direction', MessageDirection::Inbound)
            ->whereRaw(
                'messages.id = (
                    select min(lead_messages.id)
                    from messages as lead_messages
                    where lead_messages.conversation_id = messages.conversation_id
                      and lead_messages.direction = ?
                )',
                [MessageDirection::Inbound->value],
            )
            ->whereHas('conversation')
            ->with(['conversation.contact', 'conversation.whatsappLine']);

        if ($from instanceof Carbon) {
            $query->where('created_at', '>=', $from);
        }

        if ($to instanceof Carbon) {
            $query->where('created_at', '<=', $to);
        }

        $businessPhone = trim((string) ($filters['business_phone'] ?? ''));
        if ($businessPhone !== '') {
            $query->whereHas('conversation', function (Builder $conversation) use ($businessPhone): void {
                $conversation->where(function (Builder $match) use ($businessPhone): void {
                    $this->constrainPhone($match, 'line_phone', $businessPhone);
                    $match->orWhereHas('whatsappLine', function (Builder $line) use ($businessPhone): void {
                        $this->constrainPhone($line, 'phone', $businessPhone);
                    });
                });
            });
        }

        $phone = trim((string) ($filters['phone'] ?? ''));
        if ($phone !== '') {
            $query->whereHas('conversation', function (Builder $conversation) use ($phone): void {
                $this->constrainPhone($conversation, 'contact_phone', $phone);
            });
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function (Builder $inner) use ($like): void {
                $inner->where('body', 'like', $like)
                    ->orWhereHas('conversation', function (Builder $conversation) use ($like): void {
                        $conversation->where('contact_name', 'like', $like)
                            ->orWhere('contact_phone', 'like', $like)
                            ->orWhereHas('contact', function (Builder $contact) use ($like): void {
                                $contact->where('name', 'like', $like)
                                    ->orWhere('email', 'like', $like);
                            });
                    });
            });
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'paginator' => $paginator,
            'from_date' => $from?->toIso8601String(),
            'to_date' => $to?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Message $message): array
    {
        $conversation = $message->conversation;
        $contact = $conversation?->contact;
        $line = $conversation?->whatsappLine;

        $from = (string) ($conversation?->contact_phone ?? $contact?->phone ?? '');
        $to = (string) ($conversation?->line_phone ?? $line?->phone ?? '');
        $name = trim((string) ($contact?->name ?? ''));
        if ($name === '') {
            $name = trim((string) ($conversation?->contact_name ?? ''));
        }
        if ($name === '') {
            $name = 'Unknown';
        }

        $parsedFrom = $this->payloadBuilder->parsePhone($from);
        $lineFields = $line instanceof WhatsappLine
            ? $this->payloadBuilder->businessLinePayload($line, $to !== '' ? $to : (string) $line->phone)
            : $this->fallbackLineFields($to);

        $createdAt = $message->created_at;
        $timestamp = $createdAt?->timestamp ?? now()->timestamp;

        return array_merge([
            'id' => (string) ($message->external_message_id ?: $message->id),
            'message_id' => (int) $message->id,
            'message_uid' => (string) ($message->uuid ?? ''),
            'conversation_id' => $conversation?->id !== null ? (int) $conversation->id : null,
            'conversation_uid' => $conversation?->uuid !== null ? (string) $conversation->uuid : null,
            'name' => $name,
            'phone' => $parsedFrom['phone'],
            'country_code' => $parsedFrom['country_code'],
            'phone_e164' => $parsedFrom['phone_e164'],
            'message' => (string) ($message->body ?? ''),
            'message_type' => $message->message_type?->value ?? (string) $message->message_type,
            'media_url' => $this->mediaUrl($message),
            'created_at' => $createdAt?->toIso8601String(),
            'original_timestamp' => $timestamp * 1000,
            'conversation_status' => $conversation?->status?->value ?? ($conversation?->status !== null ? (string) $conversation->status : null),
            'qualification_status' => $conversation?->qualification_status !== null ? (string) $conversation->qualification_status : null,
            'lead_score' => $conversation?->lead_score !== null ? (int) $conversation->lead_score : null,
            'unread_count' => $conversation?->unread_count !== null ? (int) $conversation->unread_count : null,
            'assigned_user_id' => $conversation?->assigned_user_id !== null ? (int) $conversation->assigned_user_id : null,
            'replied_at' => $conversation?->replied_at?->toIso8601String(),
            'contact_email' => filled($contact?->email) ? (string) $contact->email : null,
            'contact_source' => filled($contact?->source) ? (string) $contact->source : null,
            'custom_fields' => is_array($contact?->custom_fields) ? $contact->custom_fields : null,
        ], $lineFields);
    }

    public function boundary(mixed $value, bool $endOfDay): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        $timezone = (string) config('app.timezone', 'Asia/Kolkata');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = Carbon::createFromFormat('Y-m-d', $value, $timezone)->startOfDay();

            return $endOfDay ? $date->copy()->endOfDay() : $date;
        }

        return Carbon::parse($value, $timezone);
    }

    /**
     * @return array<string, mixed>
     */
    private function fallbackLineFields(string $to): array
    {
        $parsedTo = $this->payloadBuilder->parsePhone($to);

        return [
            'to' => $parsedTo['phone_e164'],
            'received_on' => $parsedTo['phone_e164'],
            'business_phone' => $parsedTo['phone'],
            'business_country_code' => $parsedTo['country_code'],
            'business_line_id' => null,
            'business_line_name' => null,
            'business_line' => [
                'id' => null,
                'phone' => $parsedTo['phone'],
                'country_code' => $parsedTo['country_code'],
                'phone_e164' => $parsedTo['phone_e164'],
                'verified_name' => null,
                'is_default' => false,
            ],
        ];
    }

    private function mediaUrl(Message $message): ?string
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];

        foreach (['media_url', 'url', 'link', 'file_url'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param  Builder<Conversation>|Builder<WhatsappLine>|Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function constrainPhone(Builder $query, string $column, string $phone): void
    {
        $variants = PhoneNormalizer::lookupVariants($phone);
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        $query->where(function (Builder $match) use ($column, $variants, $digits): void {
            if ($variants !== []) {
                $match->whereIn($column, $variants);
            }

            if (strlen($digits) >= 10) {
                $match->orWhere($column, 'like', '%'.$this->escapeLike(substr($digits, -10)));
            } elseif ($variants === []) {
                $match->whereRaw('1 = 0');
            }
        });
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
