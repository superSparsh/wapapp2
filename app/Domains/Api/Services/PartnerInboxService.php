<?php

declare(strict_types=1);

namespace App\Domains\Api\Services;

use App\Domains\Api\Support\PartnerInboxPresenter;
use App\Domains\Inbox\Jobs\SendOutboundMessageJob;
use App\Domains\Inbox\Services\InboxConversationService;
use App\Domains\Inbox\Services\InboxMessageService;
use App\Domains\Inbox\Services\InboxOutboundService;
use App\Domains\Inbox\Services\InboxQueryService;
use App\Domains\Inbox\Services\MessagingWindowService;
use App\Enums\MessageStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Number-locked partner Inbox API: list/read chats and send replies.
 * Reuses the inbox outbound pipeline so SERVICE / Utility wallet charges stay correct.
 */
class PartnerInboxService
{
    public function __construct(
        private readonly InboxConversationService $conversationService,
        private readonly InboxOutboundService $outboundService,
        private readonly InboxMessageService $messageService,
        private readonly InboxQueryService $queryService,
        private readonly MessagingWindowService $windowService,
        private readonly DirectMessageService $directMessageService,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function phones(): array
    {
        return WhatsappLine::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->map(fn (WhatsappLine $line): array => PartnerInboxPresenter::line($line))
            ->values()
            ->all();
    }

    /**
     * @return array{
     *     whatsapp_number: string,
     *     unread_conversations: int,
     *     conversations: list<array<string, mixed>>,
     *     next_cursor: ?string,
     *     has_more: bool,
     *     total: int
     * }
     */
    public function conversations(
        string $whatsappNumber,
        ?string $search = null,
        bool $unreadOnly = false,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        $line = $this->resolveLine($whatsappNumber);
        $page = $this->queryService->paginateThreads(
            line: $line,
            search: $search,
            unreadOnly: $unreadOnly,
            cursor: $cursor,
            limit: min(100, max(1, $limit)),
        );

        $uuids = collect($page['items'])->pluck('uuid')->filter()->all();
        $rows = Conversation::query()
            ->where('whatsapp_line_id', $line->id)
            ->whereIn('uuid', $uuids)
            ->with('latestMessage')
            ->get()
            ->keyBy('uuid');

        $conversations = [];
        foreach ($page['items'] as $item) {
            $uuid = (string) ($item['uuid'] ?? '');
            $conversation = $rows->get($uuid);
            if ($conversation instanceof Conversation) {
                $conversations[] = PartnerInboxPresenter::conversation($conversation, $line);
            }
        }

        return [
            'whatsapp_number' => PhoneNormalizer::normalize((string) $line->phone) ?? (string) $line->phone,
            'unread_conversations' => $this->queryService->totalUnreadCount($line),
            'conversations' => $conversations,
            'next_cursor' => $page['next_cursor'] ?? null,
            'has_more' => (bool) ($page['has_more'] ?? false),
            'total' => (int) ($page['total'] ?? count($conversations)),
        ];
    }

    /**
     * @return array{
     *     whatsapp_number: string,
     *     conversation: array<string, mixed>,
     *     window: array<string, mixed>,
     *     messages: list<array<string, mixed>>
     * }
     */
    public function messages(
        string $whatsappNumber,
        ?string $to = null,
        ?string $conversationId = null,
        bool $markRead = true,
        int $limit = 200,
    ): array {
        $line = $this->resolveLine($whatsappNumber);
        $conversation = $this->resolveConversation($line, $to, $conversationId);

        if ($markRead) {
            $this->messageService->markRead($conversation);
            $conversation->refresh();
        }

        $messages = Message::query()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->limit(min(500, max(1, $limit)))
            ->get()
            ->sortBy('id')
            ->values();

        return [
            'whatsapp_number' => PhoneNormalizer::normalize((string) $line->phone) ?? (string) $line->phone,
            'conversation' => PartnerInboxPresenter::conversation($conversation->loadMissing('latestMessage'), $line),
            'window' => $this->windowService->status($conversation),
            'messages' => $messages
                ->map(fn (Message $message): array => PartnerInboxPresenter::message($message, $conversation))
                ->all(),
        ];
    }

    /**
     * @return array{
     *     whatsapp_number: string,
     *     unread_conversations: int
     * }
     */
    public function unreadCount(string $whatsappNumber): array
    {
        $line = $this->resolveLine($whatsappNumber);

        return [
            'whatsapp_number' => PhoneNormalizer::normalize((string) $line->phone) ?? (string) $line->phone,
            'unread_conversations' => $this->queryService->totalUnreadCount($line),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function windowStatus(
        string $whatsappNumber,
        ?string $to = null,
        ?string $conversationId = null,
    ): array {
        $line = $this->resolveLine($whatsappNumber);
        $conversation = $this->resolveConversation($line, $to, $conversationId);

        return [
            'whatsapp_number' => PhoneNormalizer::normalize((string) $line->phone) ?? (string) $line->phone,
            'conversation' => PartnerInboxPresenter::conversation($conversation, $line),
            'window' => $this->windowService->status($conversation),
        ];
    }

    /**
     * Free-form session reply (24h window). Uses inbox SERVICE wallet path.
     *
     * @return array<string, mixed>
     */
    public function sendText(
        string $whatsappNumber,
        string $to,
        string $body,
        ?string $contactName = null,
    ): array {
        $line = $this->resolveLine($whatsappNumber);
        $toNormalized = $this->normalizeRequiredPhone($to, 'to');
        $conversation = $this->conversationService->findOrCreateConversation(
            $line,
            $toNormalized,
            $contactName,
        );

        $message = $this->outboundService->sendText($conversation, $body);
        SendOutboundMessageJob::dispatchSync($message->id);
        $message->refresh();

        $this->assertSendSucceeded($message);

        return $this->sendResponse($line, $conversation, $message);
    }

    /**
     * Media reply inside the 24h window. Uses inbox SERVICE wallet path.
     *
     * @return array<string, mixed>
     */
    public function sendMedia(
        string $whatsappNumber,
        string $to,
        UploadedFile $file,
        string $mediaType = 'image',
        ?string $caption = null,
        ?string $contactName = null,
    ): array {
        $line = $this->resolveLine($whatsappNumber);
        $toNormalized = $this->normalizeRequiredPhone($to, 'to');
        $conversation = $this->conversationService->findOrCreateConversation(
            $line,
            $toNormalized,
            $contactName,
        );

        $message = $this->outboundService->sendMedia(
            conversation: $conversation,
            file: $file,
            mediaType: $mediaType,
            caption: $caption,
            sendImmediately: true,
        );
        $message->refresh();
        $this->assertSendSucceeded($message);

        return $this->sendResponse($line, $conversation, $message);
    }

    /**
     * Send an approved template (Utility / Marketing). Charges via Direct Message wallet path.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function sendTemplate(array $input): array
    {
        $from = trim((string) ($input['from'] ?? $input['whatsapp_number'] ?? ''));
        if ($from === '') {
            throw ValidationException::withMessages([
                'from' => 'from (WhatsApp number) is required.',
            ]);
        }

        // Validate the line belongs to this tenant before delegating.
        $this->resolveLine($from);

        return $this->directMessageService->send(array_merge($input, [
            'from' => $from,
        ]));
    }

    public function resolveLine(string $whatsappNumber): WhatsappLine
    {
        $whatsappNumber = trim($whatsappNumber);
        if ($whatsappNumber === '') {
            throw ValidationException::withMessages([
                'whatsapp_number' => 'whatsapp_number (or from) is required.',
            ]);
        }

        $variants = PhoneNormalizer::lookupVariants($whatsappNumber);
        if ($variants === []) {
            throw ValidationException::withMessages([
                'whatsapp_number' => 'Enter a valid WhatsApp number with country code (without +).',
            ]);
        }

        $line = WhatsappLine::query()
            ->whereIn('phone', $variants)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if (! $line instanceof WhatsappLine) {
            throw ValidationException::withMessages([
                'whatsapp_number' => 'WhatsApp number is not registered on this account.',
            ]);
        }

        return $line;
    }

    private function resolveConversation(
        WhatsappLine $line,
        ?string $to,
        ?string $conversationId,
    ): Conversation {
        if (filled($conversationId)) {
            $conversation = Conversation::query()
                ->where('whatsapp_line_id', $line->id)
                ->where(function ($query) use ($conversationId): void {
                    $query->where('uuid', (string) $conversationId);
                    if (ctype_digit((string) $conversationId)) {
                        $query->orWhere('id', (int) $conversationId);
                    }
                })
                ->first();

            if ($conversation instanceof Conversation) {
                return $conversation;
            }

            throw ValidationException::withMessages([
                'conversation_id' => 'Conversation not found for this WhatsApp number.',
            ]);
        }

        $to = trim((string) $to);
        if ($to === '') {
            throw ValidationException::withMessages([
                'to' => 'to (customer phone) or conversation_id is required.',
            ]);
        }

        $normalized = $this->normalizeRequiredPhone($to, 'to');
        $variants = PhoneNormalizer::lookupVariants($normalized);

        $conversation = Conversation::query()
            ->where('whatsapp_line_id', $line->id)
            ->whereIn('contact_phone', $variants !== [] ? $variants : [$normalized])
            ->orderByDesc('id')
            ->first();

        if (! $conversation instanceof Conversation) {
            throw ValidationException::withMessages([
                'to' => 'No conversation found for this customer on the selected WhatsApp number.',
            ]);
        }

        return $conversation;
    }

    /**
     * @return array<string, mixed>
     */
    private function sendResponse(WhatsappLine $line, Conversation $conversation, Message $message): array
    {
        return [
            'success' => true,
            'message' => 'Message sent successfully.',
            'message_id' => (string) $message->uuid,
            'status' => $message->status instanceof MessageStatus
                ? $message->status->value
                : (string) $message->status,
            'external_message_id' => $message->external_message_id
                ? (string) $message->external_message_id
                : null,
            'whatsapp_number' => PhoneNormalizer::normalize((string) $line->phone) ?? (string) $line->phone,
            'to' => PhoneNormalizer::normalize((string) $conversation->contact_phone)
                ?? (string) $conversation->contact_phone,
            'conversation_id' => (string) $conversation->uuid,
            'data' => PartnerInboxPresenter::message($message, $conversation),
        ];
    }

    private function assertSendSucceeded(Message $message): void
    {
        if ($message->status === MessageStatus::Failed) {
            throw ValidationException::withMessages([
                'to' => trim((string) ($message->failed_reason ?? 'WhatsApp provider rejected the message.')),
            ]);
        }

        if (! in_array($message->status, [
            MessageStatus::Sent,
            MessageStatus::Delivered,
            MessageStatus::Read,
        ], true)) {
            throw ValidationException::withMessages([
                'to' => 'Message could not be confirmed as sent. Please try again.',
            ]);
        }
    }

    private function normalizeRequiredPhone(string $phone, string $field): string
    {
        $normalized = PhoneNormalizer::normalize($phone) ?? preg_replace('/\D+/', '', $phone) ?? '';
        if ($normalized === '') {
            throw ValidationException::withMessages([
                $field => 'Enter a valid phone number with country code (without +).',
            ]);
        }

        return $normalized;
    }
}
