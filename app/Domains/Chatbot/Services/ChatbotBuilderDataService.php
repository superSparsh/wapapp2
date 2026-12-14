<?php

declare(strict_types=1);

namespace App\Domains\Chatbot\Services;

use App\Domains\Templates\Enums\TemplateStatus;
use App\Domains\Templates\Support\TemplateDisplayLanguageCatalog;
use App\Models\AiBot;
use App\Models\ChatbotFlow;
use App\Models\InteractiveMessage;
use App\Models\Template;

class ChatbotBuilderDataService
{
    /**
     * @return array{templates: array<int, array<string, mixed>>, interactiveMessages: array<int, array<string, mixed>>, automationBot: array<string, mixed>, aiBots: array<int, array<string, mixed>>}
     */
    public function payload(ChatbotFlow $flow): array
    {
        return [
            'templates' => $this->legacyTemplates(),
            'interactiveMessages' => $this->legacyInteractiveMessages(),
            'automationBot' => $this->legacyAutomationBot($flow),
            'aiBots' => $this->aiBots(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function legacyTemplates(): array
    {
        return Template::query()
            ->where('status', TemplateStatus::Approved)
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Template $template): bool => filled($template->whatsappCode()))
            ->map(fn (Template $template): array => $this->mapTemplate($template))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function mapTemplate(Template $template): array
    {
        $payload = $template->wizardPayload();
        $body = (string) ($payload['body']['text'] ?? $template->body_preview ?? '');
        $buttons = array_values($payload['buttons'] ?? []);
        $carousel = $payload['carousel'] ?? [];
        $isCarousel = ! empty($carousel['enabled']) && ! empty($carousel['cards']);
        $providerCode = (string) ($template->whatsappCode() ?: '');

        $buttonType = 0;
        $buttonTextFlow = null;

        foreach ($buttons as $button) {
            $type = strtolower((string) ($button['type'] ?? $button['button_type'] ?? ''));

            if (in_array($type, ['quick_reply', 'quick-reply', 'quickreply'], true)) {
                $buttonType = 2;
            }

            if (in_array($type, ['flow', 'whatsapp_flow'], true)) {
                $buttonTextFlow = (string) ($button['text'] ?? $button['title'] ?? '');
                $buttonType = 4;
            }
        }

        if ($buttonType === 0 && $buttons !== []) {
            $buttonType = 1;
        }

        $mapped = [
            'id' => $template->id,
            'uuid' => $template->uuid,
            'template_name' => $template->name,
            'template_code' => $providerCode,
            'code' => $providerCode,
            'category' => $template->category,
            'language' => TemplateDisplayLanguageCatalog::hasDisplayLanguage($template)
                ? TemplateDisplayLanguageCatalog::PROVIDER_LANGUAGE
                : $template->language,
            'template_type' => $payload['meta']['template_type'] ?? 'regular',
            'actual_body' => $body,
            'body' => $body,
            'button_type' => $buttonType,
            'is_carousel_template' => $isCarousel ? 1 : 0,
            'button_text_flow' => $buttonTextFlow,
            'status' => 'Approved',
        ];

        $quickReplyIndex = 1;

        foreach ($buttons as $button) {
            $type = strtolower((string) ($button['type'] ?? $button['button_type'] ?? ''));

            if (! in_array($type, ['quick_reply', 'quick-reply', 'quickreply'], true)) {
                continue;
            }

            if ($quickReplyIndex > 10) {
                break;
            }

            $mapped['auto_reply_text_'.$quickReplyIndex] = (string) ($button['text'] ?? $button['title'] ?? '');
            $quickReplyIndex++;
        }

        return $mapped;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function legacyInteractiveMessages(): array
    {
        $builder = app(\App\Domains\Templates\Support\InteractiveMessagePayloadBuilder::class);

        return InteractiveMessage::query()
            ->orderByDesc('id')
            ->get()
            ->map(function (InteractiveMessage $message) use ($builder): array {
                $content = $builder->toLibraryContent($message);

                return [
                    'id' => $message->id,
                    'uuid' => $message->uuid,
                    'name' => $message->name,
                    'type' => $message->type,
                    'content' => $content,
                    'body' => (string) ($content['bodyText'] ?? ''),
                    'footer' => (string) ($content['footerText'] ?? ''),
                    'buttons' => $content['buttons'] ?? [],
                    'header' => $message->normalizedContent()['header'] ?? ['type' => 'none'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyAutomationBot(ChatbotFlow $flow): array
    {
        return [
            'id' => $flow->id,
            'uuid' => $flow->uuid,
            'name' => $flow->name,
            'status' => $flow->status->value,
            'exported_data' => $flow->exported_data,
            'guided_tour' => 0,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function aiBots(): array
    {
        return AiBot::query()
            ->withCount('businessInfoEntries')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (AiBot $bot): array => [
                'id' => $bot->id,
                'name' => $bot->name,
                'provider' => $bot->provider->value ?? (string) $bot->provider,
                'chat_model' => $bot->chat_model,
                'is_default' => (bool) $bot->is_default,
                'status' => $bot->status,
                'business_info_count' => $bot->business_info_entries_count,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{cards: array<int, array<string, mixed>>}
     */
    public function templateCards(Template $template): array
    {
        $payload = $template->wizardPayload();
        $cards = is_array($payload['carousel']['cards'] ?? null)
            ? array_values($payload['carousel']['cards'])
            : [];

        return [
            'cards' => collect($cards)
                ->filter(fn ($card): bool => is_array($card))
                ->values()
                ->map(function (array $card, int $index): array {
                    $buttons = is_array($card['buttons'] ?? null) ? array_values($card['buttons']) : [];
                    $mediaUrl = (string) ($card['media_url'] ?? $card['image_url'] ?? $card['header_media'] ?? $card['url'] ?? '');
                    $body = (string) ($card['body'] ?? $card['body_text'] ?? '');

                    $mappedButtons = collect($buttons)
                        ->filter(fn ($button): bool => is_array($button))
                        ->values()
                        ->map(function (array $button, int $buttonIndex): array {
                            $text = (string) ($button['text'] ?? $button['title'] ?? '');
                            $type = strtoupper((string) ($button['type'] ?? 'QUICK_REPLY'));

                            return [
                                'id' => (string) ($button['id'] ?? 'btn_'.$buttonIndex),
                                'title' => $text,
                                // Legacy React drawer reads `text`; keep both.
                                'text' => $text,
                                'type' => $type,
                                'url' => (string) ($button['url'] ?? ''),
                            ];
                        })->all();

                    return [
                        'id' => $card['id'] ?? ('card_'.$index),
                        'title' => (string) ($card['title'] ?? $card['header'] ?? 'IMAGE'),
                        'header' => strtoupper((string) ($card['header'] ?? $card['header_type'] ?? 'IMAGE')),
                        'body' => $body,
                        // Legacy preview fields
                        'body_text' => $body,
                        'image_url' => $mediaUrl,
                        'media_url' => $mediaUrl,
                        'header_media' => $mediaUrl,
                        'buttons' => $mappedButtons,
                    ];
                })->all(),
        ];
    }
}
