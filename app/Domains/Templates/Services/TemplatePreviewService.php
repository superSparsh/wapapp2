<?php

declare(strict_types=1);

namespace App\Domains\Templates\Services;

use App\Domains\Templates\Support\TemplateCategoryCatalog;
use App\Domains\Templates\Support\TemplateMessagePreview;
use App\Domains\Templates\Support\TemplateVariableSyntax;
use App\Models\Template;

class TemplatePreviewService
{
    public function __construct(
        private readonly TemplateRegistryService $registry,
        private readonly TemplateMediaService $mediaService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forCode(string $code): array
    {
        $template = $this->registry->findByCode($code);

        if (! $template instanceof Template) {
            return [
                'title' => $code,
                'body' => 'Template preview unavailable.',
                'footer' => '',
                'header_type' => 'none',
                'header_text' => '',
                'header_video' => null,
                'header_document' => null,
                'header_audio' => null,
                'header_document_name' => null,
                'body_samples' => [],
                'buttons' => [],
                'button_mode' => 'call_to_action',
                'is_opt_out' => false,
                'header_image' => null,
                'rejection_reason' => null,
                'raw_body' => 'Template preview unavailable.',
                'variables' => [],
            ];
        }

        return $this->forTemplate($template);
    }

    /**
     * @param  array<string, scalar|null>  $variableValues
     * @return array<string, mixed>
     */
    public function forTemplate(Template $template, array $variableValues = [], bool $keepPlaceholders = false): array
    {
        $payload = $template->wizardPayload();
        $buttonMode = (string) ($payload['button_mode'] ?? 'call_to_action');
        $isOptOut = (bool) ($payload['is_opt_out'] ?? false);

        $buttons = collect($payload['buttons'] ?? [])
            ->filter(fn ($button) => is_array($button) && filled($button['text'] ?? null))
            ->map(fn (array $button): array => [
                'text' => (string) $button['text'],
                'type' => (string) ($button['type'] ?? 'url'),
                'url' => (string) ($button['url'] ?? ''),
                'flow_id' => (string) ($button['flow_id'] ?? ''),
            ])
            ->values()
            ->all();

        // Resolve footer text - opt-out footer overrides if enabled
        $footerText = trim((string) ($payload['footer']['text'] ?? ''));
        if ($isOptOut && $footerText === '') {
            $footerText = 'Not interested? Tap Stop promotions';
        }

        $headerImage = null;
        $headerVideo = null;
        $headerDocument = null;
        $headerAudio = null;
        $headerDocumentName = null;
        $headerType = strtolower(trim((string) ($payload['header']['type'] ?? 'none')));
        $headerType = match ($headerType) {
            'img' => 'image',
            'doc' => 'document',
            default => $headerType,
        };
        $mediaPath = filled($payload['header']['media_path'] ?? null)
            ? ltrim((string) $payload['header']['media_path'], '/')
            : null;
        $mediaUrl = $this->resolveMediaUrl(
            isset($payload['header']['media_url']) ? (string) $payload['header']['media_url'] : null,
        );

        $dynamicHeaderMedia = filled($mediaUrl) && (
            str_contains((string) $mediaUrl, '$(')
            || preg_match('/\{\{[a-zA-Z0-9_]+\}\}/', (string) $mediaUrl) === 1
        );

        // Prefer a public https media_url (provider/CDN) when available — mobile JWT cannot
        // use cookie-gated /templates/media routes. Fall back to local previewUrl(media_path).
        // Dynamic $(variable) media URLs stay as placeholders (legacy parity).
        $resolveHeaderMedia = function () use ($dynamicHeaderMedia, $mediaPath, $mediaUrl): ?string {
            if ($dynamicHeaderMedia) {
                return null;
            }
            if (filled($mediaUrl) && preg_match('#^https?://#i', (string) $mediaUrl) === 1
                && ! str_contains((string) $mediaUrl, '/templates/media/')) {
                return (string) $mediaUrl;
            }
            if (filled($mediaPath)) {
                return $this->mediaService->previewUrl((string) $mediaPath);
            }
            if (filled($mediaUrl)) {
                return (string) $mediaUrl;
            }

            return null;
        };

        if ($headerType === 'image' && (filled($mediaPath) || filled($mediaUrl))) {
            $headerImage = $resolveHeaderMedia();
        }
        if ($headerType === 'video' && (filled($mediaPath) || filled($mediaUrl))) {
            $headerVideo = $resolveHeaderMedia();
        }
        if ($headerType === 'document' && (filled($mediaPath) || filled($mediaUrl))) {
            $headerDocument = $resolveHeaderMedia();
            $headerDocumentName = trim((string) (
                $payload['header']['doc_name']
                ?? $payload['header']['media_name']
                ?? ''
            ));
            if ($headerDocumentName === '' && filled($mediaPath)) {
                $headerDocumentName = basename((string) $mediaPath);
            }
        }
        if ($headerType === 'audio' && (filled($mediaPath) || filled($mediaUrl))) {
            $headerAudio = $resolveHeaderMedia();
        }

        // Authentication template preview data
        $auth = $payload['auth'] ?? [];
        if (($auth['enabled'] ?? false) || $template->category === 'AUTHENTICATION') {
            $buttonMode = 'authentication';
        }

        // LTO preview data
        $lto = $payload['lto'] ?? [];
        if (($lto['enabled'] ?? false) || $template->category === 'LIMITED_TIME_OFFER') {
            $buttonMode = 'lto';
        }

        // Carousel preview data (legacy is_carousel_template parity)
        $carousel = is_array($payload['carousel'] ?? null) ? $payload['carousel'] : [];
        $isCarousel = (bool) ($carousel['enabled'] ?? false)
            || TemplateCategoryCatalog::isCarousel((string) $template->category)
            || TemplateCategoryCatalog::isCarouselSelection((string) $template->category);

        $carouselCards = [];
        if ($isCarousel) {
            // Carousel templates don't use standard header/footer/buttons in WA.
            $headerType = 'none';
            $headerImage = null;
            $headerVideo = null;
            $headerDocument = null;
            $headerAudio = null;
            $headerDocumentName = null;
            $footerText = '';
            $buttons = [];

            $carouselCards = collect($carousel['cards'] ?? [])
                ->filter(fn ($card) => is_array($card))
                ->map(function (array $card): array {
                    $mediaPath = trim((string) ($card['media_path'] ?? ''));
                    $resolvedUrl = $this->resolveMediaUrl(
                        isset($card['media_url']) ? (string) $card['media_url'] : (
                            isset($card['header_media']) ? (string) $card['header_media'] : (
                                isset($card['url']) ? (string) $card['url'] : null
                            )
                        ),
                    );

                    // Prefer a public https URL (CDN / legacy host) when available — same as
                    // standard header media — then fall back to the auth-gated stream route.
                    $media = null;
                    if (filled($resolvedUrl) && preg_match('#^https?://#i', (string) $resolvedUrl) === 1
                        && ! str_contains((string) $resolvedUrl, '/templates/media/')) {
                        $media = (string) $resolvedUrl;
                    }
                    if ($media === null && $mediaPath !== '') {
                        $media = $this->mediaService->previewUrl($mediaPath);
                    }
                    if ($media === null && filled($resolvedUrl)) {
                        $media = (string) $resolvedUrl;
                    }

                    $cardButtons = collect($card['buttons'] ?? [])
                        ->filter(fn ($btn) => is_array($btn) && filled($btn['text'] ?? $btn['title'] ?? null))
                        ->map(fn (array $btn): array => [
                            'text' => (string) ($btn['text'] ?? $btn['title'] ?? ''),
                            'type' => (string) ($btn['type'] ?? 'QUICK_REPLY'),
                            'url' => (string) ($btn['url'] ?? ''),
                        ])
                        ->values()
                        ->all();

                    return [
                        'header' => strtoupper((string) ($card['header'] ?? $card['header_type'] ?? 'IMAGE')),
                        'media_path' => $mediaPath !== '' ? $mediaPath : null,
                        'media_url' => $media,
                        'body' => (string) ($card['body'] ?? $card['body_text'] ?? ''),
                        'buttons' => $cardButtons,
                    ];
                })
                ->values()
                ->all();
        }

        $rawBody = (string) ($payload['body']['text'] ?? '');
        if ($isCarousel) {
            $carouselIntro = trim((string) ($carousel['body'] ?? $carousel['intro'] ?? ''));
            if ($carouselIntro !== '') {
                $rawBody = $carouselIntro;
            }
        }
        if ($rawBody === '') {
            $rawBody = (string) ($template->body_preview ?: $template->name);
        }
        $rawHeaderText = (string) ($payload['header']['text'] ?? '');
        $samples = array_values($payload['body']['samples'] ?? []);
        $variables = $this->variablesForTemplate($template);
        $names = array_column($variables, 'name');

        $previewKind = 'standard';
        $ltoOffer = null;

        if (! $isCarousel && TemplateMessagePreview::isAuthentication($template, $payload)) {
            $previewKind = 'authentication';
            TemplateMessagePreview::applyAuthentication(
                $payload,
                $rawBody,
                $footerText,
                $buttons,
                $headerType,
            );
            $headerImage = null;
            $headerVideo = null;
            $headerDocument = null;
            $headerAudio = null;
            $headerDocumentName = null;
        } elseif (! $isCarousel && TemplateMessagePreview::isLto($template, $payload)) {
            $previewKind = 'lto';
            $ltoOffer = TemplateMessagePreview::ltoOfferFromPayload($payload, $buttons);
        }

        if ($keepPlaceholders) {
            $body = TemplateVariableSyntax::previewText($rawBody);
            $footer = TemplateVariableSyntax::previewText($footerText);
            $headerText = TemplateVariableSyntax::previewText($rawHeaderText);
        } else {
            // Auth builder preview keeps $(verificationCode) like legacy (no sample substitution).
            if ($previewKind === 'authentication') {
                $body = TemplateVariableSyntax::previewText($rawBody);
                $footer = TemplateVariableSyntax::previewText($footerText);
                $headerText = TemplateVariableSyntax::previewText($rawHeaderText);
            } else {
                $resolvedValues = array_merge(
                    TemplateVariableSyntax::mapSamplesToNames($names, $samples),
                    $this->normalizeVariableValues($variableValues, $variables),
                );
                $body = TemplateVariableSyntax::substitute($rawBody, $resolvedValues);
                $footer = TemplateVariableSyntax::substitute($footerText, $resolvedValues);
                $headerText = TemplateVariableSyntax::substitute($rawHeaderText, $resolvedValues);
            }
        }

        return [
            'title' => $template->name,
            'body' => $body,
            'raw_body' => TemplateVariableSyntax::previewText($rawBody),
            'footer' => $footer,
            'header_type' => $headerType,
            'header_text' => $headerText,
            'header_video' => $headerVideo,
            'header_document' => $headerDocument,
            'header_audio' => $headerAudio,
            'header_document_name' => $headerDocumentName,
            'body_samples' => $samples,
            'buttons' => $buttons,
            'button_mode' => $buttonMode,
            'is_opt_out' => $isOptOut,
            'header_image' => $headerImage,
            'header_media_path' => $mediaPath,
            'header_media_url' => $mediaUrl,
            'header_media_variable' => $dynamicHeaderMedia ? (string) $mediaUrl : null,
            'rejection_reason' => $template->rejection_reason,
            'is_carousel' => $isCarousel,
            'carousel_cards' => $carouselCards,
            'lto' => $lto,
            'auth' => $auth,
            'variables' => $variables,
            'category' => (string) $template->category,
            'preview_kind' => $previewKind,
            'lto_offer' => $ltoOffer,
        ];
    }

    /**
     * Whether the template body/header/footer contains $(variable) placeholders.
     */
    public function templateHasVariables(Template $template): bool
    {
        return count($this->variablesForTemplate($template)) > 0;
    }

    /**
     * Variables for campaign mapping: body/header/footer/button URL placeholders + linked pivot rows.
     *
     * Button URLs (e.g. unsubscribe `/unsubscribe-list/$(unsub)`) are included so CAMS
     * TemplateParams stay complete for inbox / campaigns / forms.
     *
     * @return list<array{id: int|null, name: string, type: string, type_label: string}>
     */
    public function variablesForTemplate(Template $template): array
    {
        $template->loadMissing('variables');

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

        foreach (is_array($payload['carousel']['cards'] ?? null) ? $payload['carousel']['cards'] : [] as $card) {
            if (! is_array($card)) {
                continue;
            }
            $chunks[] = (string) ($card['body'] ?? $card['text'] ?? '');
            foreach (is_array($card['buttons'] ?? null) ? $card['buttons'] : [] as $button) {
                if (! is_array($button)) {
                    continue;
                }
                $chunks[] = (string) ($button['url'] ?? '');
                $chunks[] = (string) ($button['text'] ?? '');
            }
        }

        $text = implode("\n", array_filter($chunks, static fn (string $chunk): bool => trim($chunk) !== ''));
        $namesFromText = TemplateVariableSyntax::extractVariableNames($text);
        $linked = $template->variables->keyBy('name');

        $orderedNames = collect($namesFromText)
            ->merge($linked->keys())
            ->filter(fn ($name) => is_string($name) && $name !== '')
            ->unique()
            ->values();

        return $orderedNames->map(function (string $name) use ($linked): array {
            $variable = $linked->get($name);

            return [
                'id' => $variable?->id,
                'name' => $name,
                'type' => $variable?->type?->value ?? 'dynamic',
                'type_label' => $variable?->type?->label() ?? 'Dynamic',
            ];
        })->all();
    }

    /**
     * Accept values keyed by variable name or (legacy) variable id.
     *
     * @param  array<string|int, mixed>  $variableValues
     * @param  list<array{id: int|null, name: string}>  $variables
     * @return array<string, string>
     */
    private function normalizeVariableValues(array $variableValues, array $variables): array
    {
        $byId = [];
        foreach ($variables as $variable) {
            if (($variable['id'] ?? null) !== null) {
                $byId[(string) $variable['id']] = $variable['name'];
            }
        }

        $normalized = [];
        foreach ($variableValues as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $name = $byId[(string) $key] ?? (is_string($key) ? $key : null);
            if (! is_string($name) || $name === '') {
                continue;
            }

            $normalized[$name] = (string) ($value ?? '');
        }

        return $normalized;
    }

    /**
     * Absolute URL for preview <img>/<video> src. Relative legacy paths
     * (/upload/images/...) need a host - prefer LEGACY_APP_URL, else APP_URL.
     */
    private function resolveMediaUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }

        $path = '/'.ltrim(str_replace('\\', '/', $url), '/');
        $legacyBase = rtrim((string) config('legacy-migration.app_url', ''), '/');
        if ($legacyBase !== '') {
            return $legacyBase.$path;
        }

        try {
            return url($path);
        } catch (\Throwable) {
            return $path;
        }
    }
}
