<?php

declare(strict_types=1);

namespace App\Domains\MobileApi\Http\Controllers;

use App\Domains\Inbox\Services\InboxAccessService;
use App\Domains\Inbox\Services\InboxAssignmentService;
use App\Domains\Inbox\Services\InboxContactService;
use App\Domains\Inbox\Services\InboxConversationService;
use App\Domains\Inbox\Services\InboxExportService;
use App\Domains\Inbox\Services\InboxMediaService;
use App\Domains\Inbox\Services\InboxMessageService;
use App\Domains\Inbox\Services\InboxOutboundService;
use App\Domains\Inbox\Services\InboxQueryService;
use App\Domains\Inbox\Services\InboxResponseTypeService;
use App\Domains\Inbox\Services\InboxService;
use App\Domains\Inbox\Services\MessagingWindowService;
use App\Domains\MobileApi\Services\MobileLineResolver;
use App\Domains\MobileApi\Support\MobileInboxPresenter;
use App\Domains\Templates\Services\TemplateMediaService;
use App\Domains\Templates\Services\TemplateRegistryService;
use App\Support\PhoneNormalizer;
use App\Enums\ConversationResponseType;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TeamMember;
use App\Models\Template;
use App\Models\User;
use App\Models\WhatsappLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MobileInboxController extends Controller
{
    public function __construct(
        private readonly MobileLineResolver $lines,
        private readonly InboxService $inboxService,
        private readonly InboxQueryService $queryService,
        private readonly InboxMessageService $messageService,
        private readonly InboxOutboundService $outboundService,
        private readonly InboxConversationService $conversationService,
        private readonly InboxContactService $contactService,
        private readonly InboxAccessService $accessService,
        private readonly InboxAssignmentService $assignmentService,
        private readonly InboxResponseTypeService $responseTypeService,
        private readonly InboxExportService $exportService,
        private readonly TemplateRegistryService $templates,
        private readonly MessagingWindowService $windowService,
        private readonly InboxMediaService $mediaService,
        private readonly TemplateMediaService $templateMediaService,
    ) {}

    /**
     * GET /mobile/inbox/media/{path}
     * JWT-auth media stream (web /inbox/media requires session cookies).
     * Optional ?filename= keeps the original document name in Content-Disposition.
     */
    public function showMedia(string $path, Request $request): SymfonyResponse
    {
        $filename = $request->query('filename');

        return $this->mediaService->stream(
            $path,
            is_string($filename) ? $filename : null,
        );
    }

    /**
     * GET /mobile/inbox/templates/media/{path}
     * JWT-auth template header media (web /templates/media needs session).
     */
    public function showTemplateMedia(string $path): StreamedResponse
    {
        return $this->templateMediaService->stream($path);
    }

    public function getAssignedNumbers(): JsonResponse
    {
        $lines = WhatsappLine::query()
            ->orderByDesc('is_default')
            ->orderBy('id');

        $assigned = $this->accessService->assignedLineIds();
        if ($assigned !== []) {
            $lines->whereIn('id', $assigned);
        }

        $numbers = $lines->get()
            ->map(fn (WhatsappLine $line): array => MobileInboxPresenter::assignedNumber($line))
            ->values()
            ->all();

        $defaultPhone = $numbers[0]['phone'] ?? null;
        $walletAmount = \App\Domains\MobileApi\Support\MobileWallet::amountString();

        // Legacy nested a JsonResponse inside data, so Flutter reads data['original'].
        $payload = [
            'message' => 'sucess',
            'userassigned' => $defaultPhone,
            'numbers' => $numbers,
            'wallet_amount' => $walletAmount,
            'line_context_locked' => false,
            'inbox_phone_masking_enabled' => false,
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'original' => $payload,
            ],
        ]);
    }

    public function assignNumber(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'user_id' => ['nullable', 'integer'],
            'team_member_id' => ['nullable', 'integer'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);

        return response()->json([
            'success' => true,
            'message' => 'Number assigned successfully',
            'data' => [
                'assignment_id' => $line->id,
                'whatsapp_number' => (string) $line->phone,
                'user_id' => $validated['user_id'] ?? null,
                'assigned_at' => now()->toIso8601String(),
                'line' => MobileInboxPresenter::line($line),
            ],
        ]);
    }

    public function getConversations(Request $request): JsonResponse
    {
        // Legacy leftDataForOpen shape: data is a Map with nested `data` list.
        // Flutter parses `response['data']` as Map — a top-level List crashes the app.
        $maxPerPage = max(1, (int) config('inbox.max_threads_per_page', 500));
        $defaultPerPage = max(1, (int) config('inbox.threads_per_page', 250));
        $limit = min($maxPerPage, max(1, $request->integer('per_page') ?: $defaultPerPage));
        $rows = $this->conversationQuery($request)->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $items = $rows
            ->map(fn (Conversation $c): array => MobileInboxPresenter::conversation($c))
            ->values()
            ->all();

        $last = $rows->last();

        return response()->json([
            'success' => true,
            'data' => [
                'data' => $items,
                'next_cursor' => $hasMore && $last !== null
                    ? ($last->last_message_at?->toIso8601String() ?? (string) $last->id)
                    : null,
                'has_more' => $hasMore,
                'inbox_phone_masking_enabled' => false,
            ],
        ]);
    }

    public function getConversationsPaginated(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->paginatedConversationPayload($request, unreadOnly: false),
        ]);
    }

    public function getUnreadConversations(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->paginatedConversationPayload($request, unreadOnly: true),
        ]);
    }

    public function searchConversations(Request $request): JsonResponse
    {
        return $this->getConversations($request);
    }

    public function getSubReplyConversations(Request $request, int $sub_reply_id): JsonResponse
    {
        $conversation = Conversation::query()->find($sub_reply_id);
        abort_if($conversation === null, 404, 'Conversation not found.');
        $this->accessService->assertCanAccessConversation($conversation);

        $messages = Message::query()
            ->where('conversation_id', $conversation->id)
            ->orderBy('id')
            ->limit(500)
            ->get();

        $legacyMessages = MobileInboxPresenter::legacyChatMessages($messages, $conversation);
        $this->messageService->markRead($conversation);

        $latestInbound = $messages->last(
            fn (Message $message): bool => ($message->direction?->value ?? '') === 'inbound'
        );
        $isTimeElapsed = true;
        $timeElapsedHours = null;
        if ($latestInbound?->created_at !== null) {
            $deadline = $latestInbound->created_at->copy()->addHours(24);
            $isTimeElapsed = now()->greaterThanOrEqualTo($deadline);
            $timeElapsedHours = (int) $latestInbound->created_at->diffInHours(now());
        }

        $walletAmount = \App\Domains\MobileApi\Support\MobileWallet::amountString();

        return response()->json([
            'success' => true,
            'message' => 'Conversation data retrieved successfully',
            'data' => [
                // Legacy mobile open-chat payload
                'conversations' => $legacyMessages,
                'msgs' => $legacyMessages,
                'messages' => $legacyMessages,
                'is_time_elapsed' => $isTimeElapsed,
                'time_elapsed_hours' => $timeElapsedHours,
                'wallet_balance' => $walletAmount,
                'wallet_amount' => $walletAmount,
                'response_type' => $conversation->response_type?->value ?? 'human_response',
                'has_assigned_users' => false,
                'conversation' => MobileInboxPresenter::conversation($conversation->loadMissing('latestMessage')),
            ],
        ]);
    }

    public function getConversation(Request $request): JsonResponse
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));
        $conversation = $this->lines->findConversation(
            $line,
            $request->input('customer_phone') ?: $request->input('to_number'),
            $request->integer('conversation_id') ?: $request->integer('id') ?: null,
        );

        $this->messageService->markRead($conversation);

        $messages = Message::query()
            ->where('conversation_id', $conversation->id)
            ->orderBy('id')
            ->limit(500)
            ->get();

        $legacyMessages = MobileInboxPresenter::legacyChatMessages($messages, $conversation);
        $meta = MobileInboxPresenter::conversation($conversation->loadMissing('latestMessage'));

        return response()->json([
            'success' => true,
            'data' => array_merge($meta, [
                // Docs + legacy aliases the mobile thread view reads
                'messages' => $legacyMessages,
                'msgs' => $legacyMessages,
                'conversations' => $legacyMessages,
                'customer_info' => [
                    'name' => $meta['customer_name'],
                    'phone' => $meta['customer_phone'],
                    'email' => null,
                ],
            ]),
        ]);
    }

    public function getMultipleConversations(Request $request): JsonResponse
    {
        $ids = collect($request->input('ids', $request->input('conversation_ids', [])))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->take(50)
            ->all();

        $rows = Conversation::query()
            ->whereIn('id', $ids)
            ->with('latestMessage')
            ->get()
            ->filter(fn (Conversation $c) => $this->accessService->canAccessConversation($c))
            ->map(fn (Conversation $c) => MobileInboxPresenter::conversation($c))
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function exportConversation(Request $request): StreamedResponse|JsonResponse
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));
        $conversation = $this->lines->findConversation(
            $line,
            $request->input('customer_phone') ?: $request->input('to_number'),
            $request->integer('conversation_id') ?: null,
        );

        $from = $request->filled('from') ? $request->date('from') : null;
        $to = $request->filled('to') ? $request->date('to') : null;

        return $this->exportService->exportConversation(
            $conversation,
            (string) $request->input('content', InboxExportService::CONTENT_BOTH),
            $from,
            $to,
        );
    }

    /**
     * Bulk export chats by date range (web "Export by date" parity, no AI).
     * GET /mobile/inbox/export-all?whatsapp_number=&from=&to=&content=
     */
    public function exportAll(Request $request): StreamedResponse|JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'content' => ['nullable', 'string', 'in:messages,flow_responses,both'],
            'skip_phones' => ['nullable'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'unread_only' => ['nullable'],
            'unreadOnly' => ['nullable'],
            'q' => ['nullable', 'string', 'max:191'],
            'search' => ['nullable', 'string', 'max:191'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $from = $request->date('from');
        $to = $request->date('to');
        $lookbackDays = isset($validated['days'])
            ? (int) $validated['days']
            : max(1, (int) $from->diffInDays($to) + 1);

        $skipRaw = $request->input('skip_phones');
        $excludePhones = [];
        if (is_array($skipRaw)) {
            $excludePhones = array_values(array_filter(array_map('strval', $skipRaw)));
        } elseif (is_string($skipRaw) && trim($skipRaw) !== '') {
            $excludePhones = preg_split('/[\s,;]+/', trim($skipRaw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return $this->exportService->exportFilteredThreads(
            line: $line,
            search: $request->input('search') ?: $request->input('q'),
            unreadOnly: $request->boolean('unread_only') || $request->boolean('unreadOnly'),
            lookbackDays: $lookbackDays,
            from: $from,
            to: $to,
            excludePhones: $excludePhones,
            content: (string) ($validated['content'] ?? InboxExportService::CONTENT_MESSAGES),
            queryService: $this->queryService,
        );
    }

    /**
     * Mark all unread conversations as read for the active WhatsApp line.
     * POST /mobile/inbox/mark-all-read  body: whatsapp_number, optional days
     */
    public function markAllRead(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $lookbackDays = isset($validated['days'])
            ? (int) $validated['days']
            : (int) config('inbox.default_lookback_days', 7);

        $updated = $this->messageService->markAllReadForLine(
            line: $line,
            queryService: $this->queryService,
            lookbackDays: $lookbackDays,
        );

        return response()->json([
            'success' => true,
            'message' => $updated > 0
                ? "Marked {$updated} conversation(s) as read"
                : 'No unread conversations to mark',
            'data' => [
                'updated' => $updated,
            ],
        ]);
    }

    public function updateConversationStatus(Request $request): JsonResponse
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));
        $conversation = $this->lines->findConversation(
            $line,
            $request->input('customer_phone') ?: $request->input('to_number'),
            $request->integer('conversation_id') ?: null,
        );

        $this->messageService->markRead($conversation);

        if ($request->filled('response_type')) {
            $type = str_contains(strtolower((string) $request->input('response_type')), 'ai')
                ? ConversationResponseType::Ai
                : ConversationResponseType::Human;
            $this->responseTypeService->setForConversation($conversation, $type);
        }

        return response()->json([
            'success' => true,
            'message' => 'Conversation updated',
            'data' => MobileInboxPresenter::conversation($conversation->fresh()),
        ]);
    }

    public function sendMessage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'message' => ['required', 'string', 'max:4096'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $message = $this->outboundService->sendText($conversation, $validated['message']);
        \App\Domains\Inbox\Jobs\SendOutboundMessageJob::dispatchSync($message->id);
        $message->refresh();

        return $this->sendResult($message);
    }

    public function sendMedia(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'file' => ['required', 'file', 'max:16384'],
            'media_type' => ['nullable', 'string', 'in:image,video,audio,document'],
            'caption' => ['nullable', 'string', 'max:1024'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $message = $this->outboundService->sendMedia(
            conversation: $conversation,
            file: $request->file('file'),
            mediaType: $validated['media_type'] ?? 'image',
            caption: $validated['caption'] ?? null,
            sendImmediately: true,
        );
        $message->refresh();

        return $this->sendResult($message);
    }

    public function sendLocation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'latitude' => ['required', 'numeric'],
            'longitude' => ['required', 'numeric'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $message = $this->outboundService->sendLocation(
            $conversation,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        );

        return $this->sendResult($message->refresh());
    }

    public function sendContact(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:191'],
            'phone' => ['required', 'string', 'max:32'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $message = $this->outboundService->sendContact($conversation, [
            'name' => $validated['name'],
            'phone' => $validated['phone'],
        ]);

        return $this->sendResult($message->refresh());
    }

    public function sendSticker(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'file' => ['required', 'file', 'max:512'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $message = $this->outboundService->sendSticker(
            conversation: $conversation,
            file: $request->file('file'),
            sendImmediately: true,
        );

        return $this->sendResult($message->refresh());
    }

    public function sendInteractive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'interactive' => ['required', 'array'],
            'preview_body' => ['nullable', 'string', 'max:1024'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $message = $this->outboundService->sendInteractive(
            $conversation,
            $validated['interactive'],
            $validated['preview_body'] ?? null,
            enforceWindow: true,
        );
        \App\Domains\Inbox\Jobs\SendOutboundMessageJob::dispatchSync($message->id);

        return $this->sendResult($message->refresh());
    }

    public function sendFlow(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'flow_id' => ['required', 'string', 'max:191'],
            'flow_cta' => ['nullable', 'string', 'max:64'],
            'body' => ['nullable', 'string', 'max:1024'],
            'header' => ['nullable', 'string', 'max:255'],
            'footer' => ['nullable', 'string', 'max:255'],
        ]);

        $interactive = [
            'type' => 'flow',
            'header' => filled($validated['header'] ?? null) ? ['type' => 'text', 'text' => $validated['header']] : null,
            'body' => ['text' => $validated['body'] ?? 'Please continue'],
            'footer' => filled($validated['footer'] ?? null) ? ['text' => $validated['footer']] : null,
            'action' => [
                'name' => 'flow',
                'parameters' => [
                    'flow_message_version' => '3',
                    'flow_id' => $validated['flow_id'],
                    'flow_cta' => $validated['flow_cta'] ?? 'Open',
                ],
            ],
        ];

        $request->merge(['interactive' => array_filter($interactive)]);

        return $this->sendInteractive($request);
    }

    public function sendAddress(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'body' => ['nullable', 'string', 'max:1024'],
        ]);

        $request->merge([
            'interactive' => [
                'type' => 'address_message',
                'body' => ['text' => $validated['body'] ?? 'Please share your address'],
            ],
        ]);

        return $this->sendInteractive($request);
    }

    public function sendLocationRequest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'body' => ['nullable', 'string', 'max:1024'],
        ]);

        $request->merge([
            'interactive' => [
                'type' => 'location_request_message',
                'body' => ['text' => $validated['body'] ?? 'Please share your location'],
                'action' => ['name' => 'send_location'],
            ],
        ]);

        return $this->sendInteractive($request);
    }

    public function sendCatalog(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'body' => ['nullable', 'string', 'max:1024'],
            'catalog_id' => ['nullable', 'string', 'max:191'],
            'product_retailer_id' => ['nullable', 'string', 'max:191'],
        ]);

        $interactive = [
            'type' => 'product',
            'body' => ['text' => $validated['body'] ?? 'Browse our catalog'],
            'action' => array_filter([
                'catalog_id' => $validated['catalog_id'] ?? null,
                'product_retailer_id' => $validated['product_retailer_id'] ?? null,
            ]),
        ];

        $request->merge(['interactive' => $interactive]);

        return $this->sendInteractive($request);
    }

    public function getTemplates(Request $request): JsonResponse
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));
        // Same payload shape as web inbox (body / variables / buttons / media preview).
        $items = $this->templates->options($line, sendableOnly: true);

        return response()->json([
            'success' => true,
            'data' => collect($items)->map(function (array $row): array {
                $preview = is_array($row['preview'] ?? null) ? $row['preview'] : [];
                $buttons = [];
                foreach (($preview['buttons'] ?? []) as $button) {
                    if (is_string($button) && $button !== '') {
                        $buttons[] = $button;
                    } elseif (is_array($button)) {
                        $label = (string) ($button['text'] ?? $button['title'] ?? $button['label'] ?? '');
                        if ($label !== '') {
                            $buttons[] = $label;
                        }
                    }
                }

                $variables = [];
                foreach (($row['variables'] ?? []) as $variable) {
                    if (is_string($variable) && $variable !== '') {
                        $variables[] = $variable;
                    } elseif (is_array($variable)) {
                        $name = (string) ($variable['name'] ?? $variable['key'] ?? '');
                        if ($name !== '') {
                            $variables[] = ['name' => $name];
                        }
                    }
                }

                $mediaPath = is_string($preview['header_media_path'] ?? null)
                    ? trim((string) $preview['header_media_path'])
                    : '';
                $headerType = strtolower(trim((string) ($preview['header_type'] ?? 'none')));
                $resolvedMedia = $this->resolveMobileHeaderMedia(
                    $preview['header_image']
                        ?? $preview['header_video']
                        ?? $preview['header_document']
                        ?? $preview['header_audio']
                        ?? null,
                    $mediaPath,
                    $preview['header_media_url'] ?? null,
                );
                $headerImage = $headerType === 'image' ? $resolvedMedia : null;
                $headerVideo = $headerType === 'video' ? $resolvedMedia : null;
                $headerDocument = $headerType === 'document' ? $resolvedMedia : null;
                $headerAudio = $headerType === 'audio' ? $resolvedMedia : null;
                if (is_array($preview)) {
                    $preview['header_image'] = $headerImage;
                    $preview['header_video'] = $headerVideo;
                    $preview['header_document'] = $headerDocument;
                    $preview['header_audio'] = $headerAudio;
                }

                return [
                    'id' => $row['id'] ?? null,
                    'uid' => $row['uid'] ?? null,
                    'name' => $row['name'] ?? '',
                    'template_code' => $row['code'] ?? '',
                    'code' => $row['code'] ?? '',
                    'language' => $row['language'] ?? null,
                    'category' => $row['category'] ?? null,
                    'status' => 'APPROVED',
                    'body' => (string) ($preview['body'] ?? ''),
                    'footer' => (string) ($preview['footer'] ?? ''),
                    'variables' => $variables,
                    'buttons' => $buttons,
                    'header_type' => $preview['header_type'] ?? 'none',
                    'header_text' => $preview['header_text'] ?? '',
                    'header_image' => $headerImage,
                    'header_video' => $headerVideo,
                    'header_document' => $headerDocument,
                    'header_document_name' => $preview['header_document_name'] ?? null,
                    'header_audio' => $headerAudio,
                    'preview' => $preview,
                ];
            })->values()->all(),
        ]);
    }

    /**
     * Mobile cannot use cookie-gated /templates/media routes.
     * Prefer public https CDN URL, else JWT stream from media_path, else rewrite preview URL.
     */
    private function resolveMobileHeaderMedia(
        mixed $previewUrl,
        string $mediaPath,
        mixed $mediaUrl,
    ): ?string {
        // 1) Public https provider/CDN URL (typical for newly approved templates).
        if (is_string($mediaUrl)) {
            $cdn = trim($mediaUrl);
            if (
                $cdn !== ''
                && preg_match('#^https?://#i', $cdn) === 1
                && ! str_contains($cdn, '$(')
                && ! str_contains($cdn, '/templates/media/')
                && ! str_contains($cdn, '/mobile/inbox/templates/media/')
            ) {
                return $cdn;
            }
        }

        // 2) Local path → JWT mobile stream (works without public storage symlink).
        if ($mediaPath !== '') {
            return $this->withMobileAccessToken(
                url('/api/v1/mobile/inbox/templates/media/'.ltrim($mediaPath, '/'))
            );
        }

        // 3) Rewrite cookie-gated preview URLs.
        return $this->toMobileTemplateMediaUrl($previewUrl);
    }

    /**
     * Cookie-gated /templates/media/{path} does not work with mobile JWT.
     * Rewrite to JWT mobile template media stream.
     */
    private function toMobileTemplateMediaUrl(mixed $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $raw = trim($url);

        if (preg_match('#/templates/media/(.+)$#', $raw, $matches) === 1) {
            $path = ltrim(rawurldecode($matches[1]), '/');

            return $this->withMobileAccessToken(url('/api/v1/mobile/inbox/templates/media/'.$path));
        }

        // Public storage path for template headers → JWT stream (symlink may be missing).
        if (preg_match('#/storage/(templates/.+)$#', $raw, $matches) === 1) {
            return $this->withMobileAccessToken(
                url('/api/v1/mobile/inbox/templates/media/'.ltrim($matches[1], '/'))
            );
        }

        // Already a mobile JWT media URL
        if (str_contains($raw, '/mobile/inbox/templates/media/')) {
            return $this->withMobileAccessToken($raw);
        }

        if (! str_starts_with($raw, 'http://') && ! str_starts_with($raw, 'https://')) {
            $path = ltrim($raw, '/');
            if (str_starts_with($path, 'templates/')) {
                return $this->withMobileAccessToken(url('/api/v1/mobile/inbox/templates/media/'.$path));
            }
            if (str_starts_with($path, 'storage/templates/')) {
                return $this->withMobileAccessToken(
                    url('/api/v1/mobile/inbox/templates/media/'.substr($path, strlen('storage/')))
                );
            }
        }

        return $raw;
    }

    /**
     * Native media players often cannot send Authorization headers — embed JWT query token.
     */
    private function withMobileAccessToken(string $url): string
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
     * GET /mobile/inbox/window-status?whatsapp_number=&conversation_id=|&to_number=
     */
    public function windowStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'conversation_id' => ['nullable'],
            'to_number' => ['nullable', 'string', 'max:32'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = null;

        if (filled($validated['conversation_id'] ?? null)) {
            $conversationId = $validated['conversation_id'];
            $conversation = Conversation::query()
                ->where('whatsapp_line_id', $line->id)
                ->where(function ($query) use ($conversationId): void {
                    $query->where('id', $conversationId)
                        ->orWhere('uuid', (string) $conversationId);
                })
                ->first();
        }

        if ($conversation === null && filled($validated['to_number'] ?? null)) {
            $normalized = PhoneNormalizer::normalize((string) $validated['to_number'])
                ?? preg_replace('/\D+/', '', (string) $validated['to_number']);
            if (is_string($normalized) && $normalized !== '') {
                $conversation = Conversation::query()
                    ->where('whatsapp_line_id', $line->id)
                    ->where('contact_phone', $normalized)
                    ->first();
            }
        }

        abort_if($conversation === null, 404, 'Conversation not found.');

        return response()->json([
            'success' => true,
            'data' => $this->windowService->status($conversation),
        ]);
    }

    public function sendTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to_number' => ['required', 'string', 'max:32'],
            'template_code' => ['nullable', 'string', 'max:191'],
            'template_id' => ['nullable'],
            'template_variables' => ['nullable', 'array'],
            'language' => ['nullable', 'string', 'max:16'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $code = $validated['template_code'] ?? null;
        if ($code === null && filled($validated['template_id'] ?? null)) {
            $template = Template::query()->find($validated['template_id'])
                ?? Template::query()->where('uuid', $validated['template_id'])->first();
            $code = $template?->whatsappCode() ?? $template?->code;
        }
        abort_if($code === null || $code === '', 422, 'template_code or template_id is required.');

        $conversation = $this->lines->findOrCreateConversation(
            $this->conversationService,
            $line,
            $validated['to_number'],
        );

        $params = [];
        foreach (($validated['template_variables'] ?? []) as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $params[(string) $key] = $value;
            }
        }

        $message = $this->outboundService->sendTemplate(
            conversation: $conversation,
            templateCode: (string) $code,
            templateParams: $params,
            language: $validated['language'] ?? null,
            sendImmediately: true,
        );

        return $this->sendResult($message->refresh());
    }

    public function getContacts(Request $request): JsonResponse
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));
        $page = max(1, $request->integer('page') ?: 1);
        $perPage = min(100, max(1, $request->integer('per_page') ?: 25));

        $paginator = Conversation::query()
            ->where('whatsapp_line_id', $line->id)
            ->orderByDesc('last_message_at')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map(fn (Conversation $c): array => [
                'id' => $c->id,
                'name' => $c->contact_name,
                'phone' => $c->contact_phone,
                'whatsapp_number' => $line->phone,
            ])->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function addContact(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'phone' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:191'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->contactService->addContact($line, $validated['name'], $validated['phone']);

        return response()->json([
            'success' => true,
            'message' => 'Contact added',
            'data' => MobileInboxPresenter::conversation($conversation),
        ], 201);
    }

    public function uploadVcf(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'file' => ['required', 'file', 'max:2048'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $contents = (string) file_get_contents($request->file('file')->getRealPath());
        $cards = preg_split('/BEGIN:VCARD/i', $contents) ?: [];
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($cards as $card) {
            $card = trim($card);
            if ($card === '') {
                continue;
            }

            $name = null;
            $phone = null;

            if (preg_match('/^FN[;:](.+)$/mi', $card, $m) === 1) {
                $name = trim(str_replace('\\,', ',', $m[1]));
            } elseif (preg_match('/^N[;:]([^;]*);([^;]*)/mi', $card, $m) === 1) {
                $name = trim($m[2].' '.$m[1]);
            }

            if (preg_match('/^TEL[^:]*:(.+)$/mi', $card, $m) === 1) {
                $phone = trim($m[1]);
            }

            if ($name === null || $name === '' || $phone === null || $phone === '') {
                $skipped++;

                continue;
            }

            try {
                $this->contactService->addContact($line, $name, $phone);
                $imported++;
            } catch (\Throwable $e) {
                $skipped++;
                if (count($errors) < 10) {
                    $errors[] = $name.': '.$e->getMessage();
                }
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Imported {$imported} contact(s)",
            'data' => [
                'imported' => $imported,
                'skipped' => $skipped,
                'errors' => $errors,
            ],
        ]);
    }

    public function uploadOpenAIKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'api_key' => ['required', 'string', 'min:10', 'max:512'],
        ]);

        \App\Models\AiSetting::set('openai_api_key', $validated['api_key']);

        return response()->json(['success' => true, 'message' => 'OpenAI key saved']);
    }

    public function getOpenAIKey(): JsonResponse
    {
        $key = (string) \App\Models\AiSetting::get('openai_api_key', '');

        return response()->json([
            'success' => true,
            'data' => [
                'configured' => $key !== '',
                'masked' => $key !== '' ? str_repeat('*', max(0, strlen($key) - 4)).substr($key, -4) : null,
            ],
        ]);
    }

    public function uploadBusinessInformation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business_info' => ['required', 'string', 'max:20000'],
        ]);

        \App\Models\AiSetting::set('business_information', $validated['business_info']);

        return response()->json(['success' => true, 'message' => 'Business information saved']);
    }

    public function getBusinessInformation(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'business_info' => \App\Models\AiSetting::get('business_information', ''),
            ],
        ]);
    }

    public function toggleAIHumanResponse(Request $request): JsonResponse
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));
        $conversation = $this->lines->findConversation(
            $line,
            $request->input('customer_phone') ?: $request->input('to_number'),
            $request->integer('conversation_id') ?: null,
        );

        $type = str_contains(strtolower((string) $request->input('response_type', 'ai')), 'human')
            ? ConversationResponseType::Human
            : ConversationResponseType::Ai;

        $this->responseTypeService->setForConversation($conversation, $type);

        return response()->json([
            'success' => true,
            'data' => MobileInboxPresenter::conversation($conversation->fresh()),
        ]);
    }

    public function getUserRoles(): JsonResponse
    {
        $owner = User::query()->where('role', 'owner')->orWhere('role', \App\Enums\UserRole::Owner)->first();
        $members = TeamMember::query()->orderBy('id')->get(['id', 'uuid', 'first_name', 'last_name', 'email', 'role', 'status']);

        return response()->json([
            'success' => true,
            'data' => [
                'owner' => $owner ? [
                    'id' => $owner->id,
                    'name' => $owner->name,
                    'email' => $owner->email,
                    'role' => 'owner',
                ] : null,
                'team_members' => $members,
            ],
        ]);
    }

    public function updateInboxUser(Request $request, int $user_id): JsonResponse
    {
        $member = TeamMember::query()->find($user_id);
        abort_if($member === null, 404, 'User not found.');

        $validated = $request->validate([
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'assigned_whatsapp_line_ids' => ['nullable', 'array'],
        ]);

        $member->fill(array_filter([
            'first_name' => $validated['first_name'] ?? null,
            'last_name' => $validated['last_name'] ?? null,
        ], fn ($v) => $v !== null));

        if (array_key_exists('assigned_whatsapp_line_ids', $validated)) {
            $member->assigned_whatsapp_line_ids = $validated['assigned_whatsapp_line_ids'];
        }

        $member->save();

        return response()->json(['success' => true, 'data' => $member]);
    }

    public function deleteInboxUser(int $user_id): JsonResponse
    {
        $member = TeamMember::query()->find($user_id);
        abort_if($member === null, 404, 'User not found.');
        $member->delete();

        return response()->json(['success' => true, 'message' => 'User deleted']);
    }

    public function getNewMessageCount(Request $request): JsonResponse
    {
        $line = null;
        try {
            $line = $this->lines->resolve($request->input('whatsapp_number'));
        } catch (\Throwable) {
            //
        }

        $line ??= $this->queryService->resolveDefaultLine();
        $count = $line !== null
            ? $this->queryService->totalUnreadCount($line, (int) config('inbox.default_lookback_days', 7))
            : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'whatsapp_number' => $line?->phone,
                'unread_count' => $count,
                'msg_count' => $count,
                'count' => $count,
                'last_checked' => now()->toIso8601String(),
                'message' => 'Inbox count success',
            ],
        ]);
    }

    public function checkPlanStatus(): JsonResponse
    {
        $subscription = app(\App\Domains\Billing\Services\SubscriptionService::class)->subscriptionSummary();
        $planName = $subscription['plan_name'] ?? $subscription['plan']?->name;
        $expiresAt = $subscription['expires_at'] ?? null;
        $remainingDays = null;
        $validUntil = null;
        $expiresIso = null;
        if ($expiresAt instanceof \Carbon\CarbonInterface) {
            $expires = \Carbon\Carbon::instance($expiresAt);
            $remainingDays = max(0, (int) now()->startOfDay()->diffInDays($expires->copy()->startOfDay(), false));
            $validUntil = $expires->toDateString();
            $expiresIso = $expires->toIso8601String();
        }

        $walletAmount = \App\Domains\MobileApi\Support\MobileWallet::amountString();

        return response()->json([
            'success' => true,
            'data' => [
                'plan_name' => $planName,
                'status' => $subscription['subscription']?->status?->value
                    ?? ($subscription['subscription'] !== null || filled($planName) ? 'active' : 'inactive'),
                'remaining_days' => $remainingDays,
                'valid_until' => $validUntil,
                'expires_at' => $expiresIso,
                'wallet_amount' => $walletAmount,
                'wallet_balance' => $walletAmount,
                'message_limit' => $subscription['plan']?->messages_limit,
                'messages_used' => null,
                'features' => [
                    'ai_responses' => true,
                    'team_management' => true,
                    'templates' => true,
                    'media_messages' => true,
                ],
                'tenant_id' => tenant('id'),
                'plan_id' => tenant()?->plan_id ?? $subscription['plan']?->id,
                'active' => ($remainingDays === null) || $remainingDays >= 0,
            ],
        ]);
    }

    public function uploadFile(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:16384']]);
        $path = $request->file('file')->store('mobile-uploads/'.tenant('id'), 'public');

        return response()->json([
            'success' => true,
            'data' => [
                'path' => $path,
                'url' => asset('storage/'.$path),
            ],
        ]);
    }

    public function processQuery(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'process-query is not available on this API build.',
        ], 501);
    }

    public function getClientStorageInfo(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'used_bytes' => 0,
                'limit_bytes' => null,
            ],
        ]);
    }

    public function getApiUsage(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'requests_today' => 0,
            ],
        ]);
    }

    public function clearClientData(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Client data clear acknowledged (server-side no-op).',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function paginatedConversationPayload(Request $request, bool $unreadOnly): array
    {
        $page = max(1, $request->integer('page') ?: 1);
        $maxPerPage = max(1, (int) config('inbox.max_threads_per_page', 500));
        $defaultPerPage = max(1, (int) config('inbox.threads_per_page', 250));
        $perPage = min($maxPerPage, max(1, $request->integer('per_page') ?: $defaultPerPage));

        $paginator = $this->conversationQuery($request, $unreadOnly)
            ->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())
            ->map(fn (Conversation $c): array => MobileInboxPresenter::conversation($c))
            ->values()
            ->all();

        return [
            'data' => $items,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'has_more' => $paginator->hasMorePages(),
            'next_page_url' => $paginator->nextPageUrl(),
            'prev_page_url' => $paginator->previousPageUrl(),
        ];
    }

    /**
     * Filter options for mobile inbox (web toolbar parity).
     * GET /mobile/inbox/filter-options
     */
    public function filterOptions(): JsonResponse
    {
        $options = $this->inboxService->filterOptions();
        $options['lines'] = $this->inboxService->availableLines();
        $options['default_lookback_days'] = (int) config('inbox.default_lookback_days', 7);
        $options['lookback_labels'] = config('inbox.lookback_labels', []);

        return response()->json([
            'success' => true,
            'data' => $options,
        ]);
    }

    /**
     * Delete a conversation (messages + conversation). Contact is kept.
     * DELETE /mobile/inbox/conversations
     */
    public function deleteConversation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'conversation_id' => ['nullable', 'integer'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'to_number' => ['nullable', 'string', 'max:32'],
        ]);

        $line = $this->lines->resolve($validated['whatsapp_number']);
        $conversation = $this->lines->findConversation(
            $line,
            $validated['customer_phone'] ?? $validated['to_number'] ?? null,
            isset($validated['conversation_id']) ? (int) $validated['conversation_id'] : null,
        );

        $this->inboxService->deleteConversation($conversation);

        return response()->json([
            'success' => true,
            'message' => 'Conversation deleted',
        ]);
    }

    private function conversationQuery(Request $request, bool $unreadOnly = false): \Illuminate\Database\Eloquent\Builder
    {
        $line = $this->lines->resolve($request->input('whatsapp_number'));

        $assigned = $this->accessService->assignedLineIds();
        if ($assigned !== [] && ! in_array((int) $line->id, array_map('intval', $assigned), true)) {
            abort(403, 'This WhatsApp number is not assigned to your account.');
        }

        $scope = $request->string('scope')->trim()->toString() ?: null;
        if (! in_array($scope, [null, '', 'all', 'unread', 'mine'], true)) {
            $scope = null;
        }
        if ($scope === 'all' || $scope === '') {
            $scope = null;
        }

        $assignee = $request->string('assignee')->trim()->toString() ?: null;
        $assigneeFilter = $this->assignmentService->resolveAssigneeFilter($assignee);

        $effectiveUnread = $unreadOnly
            || $request->boolean('unread_only')
            || $request->boolean('unreadOnly')
            || $request->boolean('unread')
            || $scope === 'unread';

        // Unread chip uses unreadOnly; keep mine scope when combined.
        if ($effectiveUnread && $scope === 'unread') {
            $scope = null;
        }

        return $this->queryService->threadQuery(
            line: $line,
            search: $request->input('search') ?: $request->input('q'),
            unreadOnly: $effectiveUnread,
            lookbackDays: $request->integer('days')
                ?: ($request->integer('months') ? $request->integer('months') * 30 : null),
            scope: $scope,
            assigneeFilter: $assigneeFilter,
        );
    }

    private function sendResult(\App\Models\Message $message): JsonResponse
    {
        if ($message->status === MessageStatus::Failed) {
            return response()->json([
                'success' => false,
                'message' => (string) ($message->failed_reason ?: 'Unable to send WhatsApp message.'),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => MobileInboxPresenter::message($message),
        ], 201);
    }
}
