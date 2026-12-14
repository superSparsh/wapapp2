<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Services;

use App\Domains\Audience\Support\UnsubscribeToken;
use App\Domains\Billing\Services\WalletService;
use App\Domains\Campaigns\Services\CampaignTemplateParamsResolver;
use App\Domains\Chatbot\Services\ChatbotFlowEngine;
use App\Domains\Inbox\Jobs\SendOutboundMessageJob;
use App\Domains\Inbox\Support\InboxConversationWrites;
use App\Domains\Templates\Services\TemplatePreviewService;
use App\Domains\Templates\Services\TemplateRegistryService;
use App\Domains\Templates\Support\CamsTemplateIdentity;
use App\Domains\Templates\Support\TemplateDisplayLanguageCatalog;
use App\Domains\Templates\Support\TemplateVariableSyntax;
use App\Domains\WhatsApp\Services\AlibabaCamsClient;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Template;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

class InboxOutboundService
{
    public function __construct(
        private readonly MessagingWindowService $windowService,
        private readonly InboxMediaService $mediaService,
        private readonly AlibabaCamsClient $camsClient,
        private readonly WalletService $walletService,
    ) {}

    public function sendText(
        Conversation $conversation,
        string $body,
        bool $enforceWindow = true,
        bool $allowStopped = false,
    ): Message {
        if ($enforceWindow) {
            $this->windowService->assertWithinServiceWindow($conversation);
        }

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: trim($body),
            messageType: MessageType::Text,
            allowStopped: $allowStopped,
        );
    }

    public function sendMedia(
        Conversation $conversation,
        UploadedFile $file,
        string $mediaType,
        ?string $caption = null,
        bool $sendImmediately = false,
    ): Message {
        $this->windowService->assertWithinServiceWindow($conversation);

        $stored = $this->mediaService->store($file);
        $messageType = $this->resolveMediaMessageType($mediaType);

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: $caption,
            messageType: $messageType,
            metadata: [
                'media_url' => $stored['url'],
                'media_url_local' => $stored['url'],
                'media_path' => $stored['path'],
                'file_name' => $stored['original_name'],
                'file_type' => $stored['mime'],
            ],
            sendImmediately: $sendImmediately,
        );
    }

    /**
     * Send media from a remote URL (drip / chatbot media nodes).
     */
    public function sendMediaFromUrl(
        Conversation $conversation,
        string $mediaUrl,
        string $mediaType = 'image',
        ?string $caption = null,
        ?string $fileName = null,
        bool $enforceWindow = false,
        ?string $mediaPath = null,
    ): Message {
        if ($enforceWindow) {
            $this->windowService->assertWithinServiceWindow($conversation);
        }

        $mediaUrl = trim($mediaUrl);
        $mediaPath = $mediaPath !== null ? trim($mediaPath) : '';
        abort_if($mediaUrl === '' && $mediaPath === '', 422, 'Media URL is required.');

        if ($mediaPath === '' && $mediaUrl !== '' && preg_match('#(?:^|/)storage/(.+)$#', $mediaUrl, $matches) === 1) {
            $mediaPath = ltrim((string) $matches[1], '/');
        }

        // Relative /storage/... URLs fail provider download - prefer absolute APP_URL.
        if ($mediaUrl !== '' && preg_match('#^https?://#i', $mediaUrl) !== 1) {
            $mediaUrl = str_starts_with($mediaUrl, '/')
                ? url($mediaUrl)
                : url('/storage/'.ltrim($mediaUrl, '/'));
        }

        $messageType = $this->resolveMediaMessageType($mediaType);

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: $caption,
            messageType: $messageType,
            metadata: [
                'media_url' => $mediaUrl !== '' ? $mediaUrl : null,
                'media_path' => $mediaPath !== '' ? $mediaPath : null,
                'file_name' => $fileName ?? basename(parse_url($mediaUrl !== '' ? $mediaUrl : $mediaPath, PHP_URL_PATH) ?: 'media'),
            ],
        );
    }

    public function sendSticker(
        Conversation $conversation,
        UploadedFile $file,
        bool $sendImmediately = false,
    ): Message {
        $this->windowService->assertWithinServiceWindow($conversation);

        $stored = $this->mediaService->store($file);

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: null,
            messageType: MessageType::Sticker,
            metadata: [
                'media_url' => $stored['url'],
                'media_url_local' => $stored['url'],
                'media_path' => $stored['path'],
                'file_name' => $stored['original_name'],
                'file_type' => $stored['mime'],
            ],
            sendImmediately: $sendImmediately,
        );
    }

    /**
     * @param  array<string, mixed>  $interactiveContent
     */
    /**
     * @param  array<string, mixed>  $extraMetadata
     */
    public function sendInteractive(
        Conversation $conversation,
        array $interactiveContent,
        ?string $previewBody = null,
        bool $enforceWindow = false,
        array $extraMetadata = [],
    ): Message {
        if ($enforceWindow) {
            $this->windowService->assertWithinServiceWindow($conversation);
        }

        $body = $previewBody ?? (string) ($interactiveContent['body']['text'] ?? '[Interactive message]');

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: $body,
            messageType: MessageType::Interactive,
            metadata: array_merge([
                'interactive' => $interactiveContent,
                'interactive_type' => (string) ($interactiveContent['type'] ?? 'interactive'),
            ], $extraMetadata),
        );
    }

    /**
     * @param  array<string, mixed>  $templateParams
     * @param  array<string, mixed>  $extraMetadata
     */
    public function sendTemplate(
        Conversation $conversation,
        string $templateCode,
        array $templateParams = [],
        ?string $language = null,
        bool $sendImmediately = false,
        array $extraMetadata = [],
    ): Message {
        $templateCode = trim($templateCode);
        abort_if($templateCode === '', 422, 'Template code is required.');

        $conversation->loadMissing('whatsappLine');
        $template = app(TemplateRegistryService::class)->findForSend(
            $templateCode,
            $conversation->whatsappLine,
        );

        $providerCode = $template?->whatsappCode();
        if ($providerCode === null && CamsTemplateIdentity::isProviderCode($templateCode)) {
            $providerCode = $templateCode;
        }

        abort_if(
            $providerCode === null,
            422,
            'This template is not approved on WhatsApp yet. Refresh templates and select an approved TemplateCode.',
        );

        $templateParams = $this->flattenTemplateParams($templateParams);
        $templateParams = $this->mergeAutoTemplateParams($conversation, $template, $templateParams);
        $resolvedLanguage = $template instanceof Template && TemplateDisplayLanguageCatalog::hasDisplayLanguage($template)
            ? TemplateDisplayLanguageCatalog::PROVIDER_LANGUAGE
            : CamsTemplateIdentity::language(
                $language ?? $template?->language ?? config('whatsapp.alibaba.default_language', 'en_GB'),
            );

        $display = $this->resolveTemplateDisplay(
            $providerCode,
            $templateParams,
            $conversation->whatsappLine,
        );

        $message = $this->createOutboundMessage(
            conversation: $conversation,
            body: $display['body'],
            messageType: MessageType::Template,
            metadata: array_merge([
                'template_code' => $providerCode,
                'template_name' => $display['name'] ?? $template?->name,
                'template_params' => $templateParams,
                'template_buttons' => $display['buttons'],
                'language' => $resolvedLanguage,
                'template_category' => strtoupper((string) ($template?->category ?? 'MARKETING')),
                'template_id' => $template?->id,
                'billable' => true,
                'wallet_source' => 'inbox',
            ], $extraMetadata),
            sendImmediately: $sendImmediately,
        );

        $this->maybeContinueChatbotAfterTemplate($conversation, $message);

        return $message;
    }

    /**
     * No-button "Send On Interaction" flows: continue Next Node after template is queued.
     */
    private function maybeContinueChatbotAfterTemplate(Conversation $conversation, Message $message): void
    {
        try {
            app(ChatbotFlowEngine::class)->startFromOutboundTemplate($conversation, $message);
        } catch (\Throwable $e) {
            Log::warning('Chatbot outbound template continue failed', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function sendLocation(Conversation $conversation, float $latitude, float $longitude): Message
    {
        $this->windowService->assertWithinServiceWindow($conversation);

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: sprintf('%s, %s', $latitude, $longitude),
            messageType: MessageType::Location,
            metadata: [
                'latitude' => $latitude,
                'longitude' => $longitude,
            ],
        );
    }

    /**
     * @param  array{
     *     name: string,
     *     phone: string,
     *     first_name?: string|null,
     *     last_name?: string|null,
     *     phone_type?: string|null,
     *     email?: string|null,
     *     company?: string|null
     * }  $contact
     */
    public function sendContact(Conversation $conversation, array $contact): Message
    {
        $this->windowService->assertWithinServiceWindow($conversation);

        $formattedName = trim((string) ($contact['name'] ?? ''));
        abort_if($formattedName === '', 422, 'Contact name is required.');

        $phone = trim((string) ($contact['phone'] ?? ''));
        abort_if($phone === '', 422, 'Contact phone is required.');

        $phoneType = strtoupper(trim((string) ($contact['phone_type'] ?? 'CELL')));
        if (! in_array($phoneType, ['CELL', 'WORK', 'HOME', 'MAIN', 'IPHONE'], true)) {
            $phoneType = 'CELL';
        }

        $waId = PhoneNormalizer::normalize($phone) ?? (preg_replace('/\D+/', '', $phone) ?: null);
        abort_if($waId === null || $waId === '', 422, 'Contact phone must contain digits.');

        $firstName = filled($contact['first_name'] ?? null) ? trim((string) $contact['first_name']) : null;
        $lastName = filled($contact['last_name'] ?? null) ? trim((string) $contact['last_name']) : null;

        // CAMS/Meta require ≥1 optional name field alongside formatted_name.
        if ($firstName === null && $lastName === null) {
            $parts = preg_split('/\s+/', $formattedName, 2) ?: [];
            $firstName = (string) ($parts[0] ?? $formattedName);
            $lastName = isset($parts[1]) && trim((string) $parts[1]) !== ''
                ? trim((string) $parts[1])
                : null;
        }

        if ($firstName === null || $firstName === '') {
            $firstName = $formattedName;
        }

        $namePayload = array_filter([
            'formatted_name' => $formattedName,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ], fn ($value) => $value !== null && $value !== '');

        $phonePayload = [
            'phone' => $waId,
            'type' => $phoneType,
            'wa_id' => $waId,
        ];

        // Store full card in metadata for UI; CAMS payload builder sends name+phones only.
        $contactPayload = [
            'name' => $namePayload,
            'phones' => [$phonePayload],
        ];

        if (filled($contact['email'] ?? null)) {
            $contactPayload['emails'] = [[
                'email' => trim((string) $contact['email']),
                'type' => 'WORK',
            ]];
        }

        if (filled($contact['company'] ?? null)) {
            $contactPayload['org'] = [
                'company' => trim((string) $contact['company']),
            ];
        }

        return $this->createOutboundMessage(
            conversation: $conversation,
            body: $formattedName,
            messageType: MessageType::Contact,
            metadata: [
                'contacts' => [$contactPayload],
            ],
            sendImmediately: true,
        );
    }

    /**
     * Send real-time typing indicator to WhatsApp user via Alibaba CAMS.
     * Falls back to legacy "..." text ping when the typing_indicator API is unavailable.
     */
    public function sendTypingIndicator(Conversation $conversation): bool
    {
        $conversation->loadMissing('whatsappLine');
        $line = $conversation->whatsappLine;

        if ($line === null || ! $this->camsClient->isConfigured() || blank($line->alibaba_cust_space_id)) {
            return false;
        }

        $to = PhoneNormalizer::normalize($conversation->contact_phone) ?? preg_replace('/\D+/', '', (string) $conversation->contact_phone) ?? '';
        $from = PhoneNormalizer::normalize($line->phone) ?? preg_replace('/\D+/', '', (string) $line->phone) ?? '';

        $params = [
            'From' => $from,
            'To' => $to,
            'Type' => 'message',
            'MessageType' => 'typing_indicator',
            'CustSpaceId' => $line->alibaba_cust_space_id,
            'Content' => json_encode(['text' => '...'], JSON_UNESCAPED_UNICODE),
        ];

        try {
            $response = $this->camsClient->sendChatappMessage($params);

            if ($response->successful()) {
                return true;
            }

            Log::info('CAMS typing_indicator rejected; falling back to legacy text ping', [
                'conversation_id' => $conversation->id,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to send WhatsApp typing_indicator via CAMS: '.$e->getMessage(), [
                'conversation_id' => $conversation->id,
            ]);
        }

        // Legacy ChatbotFlowService::sendAlibabaTypingIndicator - literal "..." text.
        try {
            $fallback = [
                'From' => $from,
                'To' => $to,
                'Type' => 'message',
                'MessageType' => 'text',
                'CustSpaceId' => $line->alibaba_cust_space_id,
                'Content' => json_encode(['text' => '...'], JSON_UNESCAPED_UNICODE),
            ];
            $response = $this->camsClient->sendChatappMessage($fallback);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('Failed to send legacy typing text via CAMS: '.$e->getMessage(), [
                'conversation_id' => $conversation->id,
            ]);

            return false;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTemplates(WhatsappLine $line): array
    {
        if (! $this->camsClient->isConfigured() || blank($line->alibaba_cust_space_id)) {
            return [];
        }

        $response = $this->camsClient->listTemplates([
            'CustSpaceId' => $line->alibaba_cust_space_id,
        ]);

        if (! $response->successful()) {
            return [];
        }

        $templates = Arr::get($response->json(), 'ListTemplate', Arr::get($response->json(), 'Data.ListTemplate', []));

        if (! is_array($templates)) {
            return [];
        }

        return collect($templates)
            ->filter(fn ($template) => is_array($template))
            ->map(fn (array $template): array => [
                'code' => (string) ($template['TemplateCode'] ?? $template['templateCode'] ?? ''),
                'name' => (string) ($template['TemplateName'] ?? $template['templateName'] ?? $template['TemplateCode'] ?? ''),
                'language' => (string) ($template['Language'] ?? $template['language'] ?? config('whatsapp.alibaba.default_language', 'en_GB')),
                'category' => (string) ($template['Category'] ?? $template['category'] ?? ''),
                'audit_status' => (string) ($template['AuditStatus'] ?? $template['auditStatus'] ?? ''),
                'reason' => (string) ($template['Reason'] ?? $template['reason'] ?? ''),
                'body' => (string) ($template['Body'] ?? $template['body'] ?? ''),
            ])
            ->filter(fn (array $template) => $template['code'] !== '')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    private function createOutboundMessage(
        Conversation $conversation,
        ?string $body,
        MessageType $messageType,
        ?array $metadata = null,
        bool $sendImmediately = false,
        bool $allowStopped = false,
    ): Message {
        if (! $allowStopped) {
            $this->assertContactAllowsMessaging($conversation);
        }

        // Legacy parity: low wallet blocks free-form, but templates / opt-in / payment still go out.
        // Partner API templates are an exception - block when wallet is empty/negative.
        $walletSource = strtolower((string) (($metadata ?? [])['wallet_source'] ?? ''));
        $isApiSend = $walletSource === 'api' || (bool) (($metadata ?? [])['api_send'] ?? false);

        if ($isApiSend) {
            $this->assertApiWalletAllowsSend();
        } elseif ($messageType !== MessageType::Template && $messageType !== MessageType::System) {
            $this->assertWalletAllowsSend();
            $metadata = array_merge([
                'billable' => true,
                'wallet_source' => 'inbox',
                'pricing_category' => 'SERVICE',
            ], $metadata ?? []);
        }

        if ($messageType === MessageType::Text) {
            abort_if(blank($body), 422, 'Message body is required.');
        }

        $message = InboxConversationWrites::transaction(function () use ($conversation, $body, $messageType, $metadata): Message {
            $now = now();
            InboxConversationWrites::lock($conversation);

            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'body' => $body,
                'direction' => MessageDirection::Outbound,
                'message_type' => $messageType,
                'status' => MessageStatus::Queued,
                'metadata' => $metadata,
            ]);

            $conversation->forceFill([
                'last_message_at' => $now,
                'replied_at' => $now,
            ])->save();

            return $message->refresh();
        });

        try {
            app(InboxBroadcastService::class)->messageCreated($conversation->refresh(), $message);
        } catch (\Throwable $e) {
            Log::warning('Inbox outbound broadcast failed', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($sendImmediately) {
            SendOutboundMessageJob::dispatchSync($message->id);

            return $message->refresh();
        }

        SendOutboundMessageJob::dispatch($message->id)
            ->onQueue((string) config('whatsapp.outbound_queue', 'default'));

        return $message->refresh();
    }

    /**
     * @param  array<string, mixed>  $templateParams
     * @return array{body: string, name: ?string, buttons: list<array{text: string, type: string}>}
     */
    private function resolveTemplateDisplay(string $templateCode, array $templateParams, ?WhatsappLine $line): array
    {
        $template = app(TemplateRegistryService::class)->findForSend($templateCode, $line);

        if (! $template instanceof Template) {
            return [
                'body' => $templateCode,
                'name' => null,
                'buttons' => [],
            ];
        }

        $preview = app(TemplatePreviewService::class)->forTemplate($template, $templateParams, false);

        $body = trim((string) ($preview['body'] ?? ''));
        if ($body === '') {
            $body = trim((string) ($template->body_preview ?: $template->name ?: $templateCode));
        }

        $buttons = [];
        foreach (is_array($preview['buttons'] ?? null) ? $preview['buttons'] : [] as $button) {
            if (! is_array($button)) {
                continue;
            }

            $text = trim((string) ($button['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $buttons[] = [
                'text' => $text,
                'type' => (string) ($button['type'] ?? 'url'),
            ];
        }

        return [
            'body' => $body,
            'name' => trim((string) $template->name) !== '' ? (string) $template->name : null,
            'buttons' => $buttons,
        ];
    }

    private function resolveMediaMessageType(string $mediaType): MessageType
    {
        return match (strtolower($mediaType)) {
            'video' => MessageType::Video,
            'audio' => MessageType::Audio,
            'document' => MessageType::Document,
            default => MessageType::Image,
        };
    }

    /**
     * Fill missing CAMS placeholders (especially button URL `unsub`) from contact context.
     * Explicit inbox form values still win when non-empty.
     *
     * @param  array<string, string>  $templateParams
     * @return array<string, string>
     */
    private function mergeAutoTemplateParams(
        Conversation $conversation,
        ?Template $template,
        array $templateParams,
    ): array {
        $conversation->loadMissing('contact');
        $contact = $conversation->contact;
        $phone = trim((string) ($conversation->contact_phone ?? $contact?->phone ?? ''));
        $fullName = trim((string) ($contact?->name ?? $conversation->contact_name ?? ''));
        $parts = preg_split('/\s+/', $fullName, 2) ?: [];

        $defaults = array_filter([
            'full_name' => $fullName !== '' ? $fullName : null,
            'name' => $fullName !== '' ? $fullName : null,
            'first_name' => trim((string) ($parts[0] ?? '')) ?: null,
            'last_name' => trim((string) ($parts[1] ?? '')) ?: null,
            'phone' => $phone !== '' ? $phone : null,
            'unsub' => UnsubscribeToken::forContact($contact),
        ], static fn ($value) => $value !== null && $value !== '');

        $needed = $template !== null
            ? $this->placeholderNamesFromTemplate($template)
            : array_keys($templateParams);

        // Campaigns always merge hidden system vars (unsub). Inbox UI hides them, so
        // always inject even when local payload is sparse / CAMS-synced without buttons.
        foreach (CampaignTemplateParamsResolver::HIDDEN_GRID_VARS as $hidden) {
            if (! in_array($hidden, $needed, true)) {
                $needed[] = $hidden;
            }
        }

        $merged = $templateParams;
        foreach ($needed as $name) {
            $current = trim((string) ($merged[$name] ?? ''));
            if ($current !== '') {
                continue;
            }
            if (array_key_exists($name, $defaults)) {
                $merged[$name] = $defaults[$name];
            }
        }

        return $merged;
    }

    /**
     * @return list<string>
     */
    private function placeholderNamesFromTemplate(Template $template): array
    {
        $payload = $template->wizardPayload();
        $chunks = [
            (string) ($payload['header']['text'] ?? ''),
            (string) ($payload['header']['media_url'] ?? ''),
            (string) ($payload['body']['text'] ?? $template->body_preview ?? ''),
            (string) ($payload['footer']['text'] ?? ''),
        ];

        foreach (is_array($payload['buttons'] ?? null) ? $payload['buttons'] : [] as $button) {
            if (! is_array($button)) {
                continue;
            }
            $chunks[] = (string) ($button['url'] ?? '');
            $chunks[] = (string) ($button['text'] ?? '');
        }

        return TemplateVariableSyntax::extractVariableNames(implode("\n", $chunks));
    }

    /**
     * CAMS TemplateParams must be a flat string map (not nested body/header objects).
     *
     * @param  array<string, mixed>  $templateParams
     * @return array<string, string>
     */
    private function flattenTemplateParams(array $templateParams): array
    {
        $flat = [];

        foreach ($templateParams as $key => $value) {
            if (is_array($value)) {
                $isAssoc = Arr::isAssoc($value);
                if ($isAssoc && in_array((string) $key, ['body', 'header', 'footer', 'buttons'], true)) {
                    foreach ($value as $innerKey => $innerValue) {
                        if (is_scalar($innerValue) || $innerValue === null) {
                            $flat[(string) $innerKey] = trim((string) $innerValue);
                        }
                    }

                    continue;
                }

                continue;
            }

            if (is_scalar($value) || $value === null) {
                $flat[(string) $key] = trim((string) $value);
            }
        }

        return $flat;
    }

    private function assertContactAllowsMessaging(Conversation $conversation): void
    {
        abort_if(
            $this->conversationHasStoppedContact($conversation),
            422,
            'This contact marked STOP and is unsubscribed. Messaging is disabled until they reply START.',
        );
    }

    private function conversationHasStoppedContact(Conversation $conversation): bool
    {
        return Contact::isPhoneStoppedMessaging($conversation->contact_phone);
    }

    private function assertWalletAllowsSend(): void
    {
        $minBalance = (float) config('inbox.wallet_min_balance', 50);
        $balance = $this->walletService->balance();

        abort_if(
            $balance <= $minBalance,
            422,
            sprintf(
                'Insufficient wallet balance (₹%s). Please recharge to at least ₹%s to send messages.',
                number_format($balance, 2),
                number_format($minBalance, 2),
            ),
        );
    }

    private function assertApiWalletAllowsSend(): void
    {
        $balance = $this->walletService->lockedBalance();

        abort_if(
            $balance <= 0,
            422,
            sprintf(
                'Insufficient wallet balance (₹%s). Recharge the wallet before sending API messages.',
                number_format($balance, 2),
            ),
        );
    }
}
