@props(['active' => 'body', 'title' => 'Create Template', 'card' => true, 'template' => null, 'payload' => [], 'previewData' => null, 'setupComplete' => null, 'bodyFormId' => null, 'identityFormId' => null, 'builderSteps' => null, 'canUseCarousel' => false])

@php
  use App\Domains\Templates\Support\TemplateCategoryCatalog;
  use App\Domains\Templates\Support\TemplateDisplayLanguageCatalog;
  use App\Domains\Templates\Support\TemplateLanguageCatalog;

  $meta = $payload['meta'] ?? [];
  $isSetupComplete = $setupComplete ?? ($meta['setup_completed'] ?? false);
  $categoryLabels = TemplateCategoryCatalog::labels();
  $canEditIdentity = $template?->canEditIdentity() ?? ! $isSetupComplete;
  $identityForm = $identityFormId ?: $bodyFormId;
  // Name is editable on every builder step while identity is unlocked.
  $editableName = $canEditIdentity && filled($identityForm);
  // Category / language / type stay on the body step (full identity setup).
  $editableMeta = $editableName && $active === 'body';
  $displayName = old('name', $template?->name ?? $meta['name'] ?? '');
  $storedCategory = $isSetupComplete ? ($template?->category ?? 'MARKETING') : ($meta['category'] ?: 'MARKETING');
  $displayCategory = old('category', TemplateCategoryCatalog::uiCategory((string) $storedCategory, is_array($payload) ? $payload : []));
  $showDisplayLanguages = TemplateDisplayLanguageCatalog::enabled();
  $displayLanguage = old('language', $isSetupComplete ? ($template?->language ?? 'en_GB') : ($meta['language'] ?: 'en_GB'));
  if ($showDisplayLanguages) {
      $displayLanguage = TemplateDisplayLanguageCatalog::selectedCode($template, old('language'));
  }
  $displayType = old('template_type', $meta['template_type'] ?? 'regular');
  $templateName = $template?->name ?: ($meta['name'] ?? 'Template Name');
  $category = TemplateCategoryCatalog::uiCategory(
    (string) ($template?->category ?: ($meta['category'] ?? 'MARKETING')),
    is_array($payload) ? $payload : []
  );
  $language = $template?->language ?: ($meta['language'] ?? 'en_GB');
  $templateType = $meta['template_type'] ?? 'regular';
  $hideTemplateType = \App\Domains\Automation\Support\AutomationAiCreateGate::allows();
  $headerType = $payload['header']['type'] ?? 'none';
  $previewDefaults = array_replace([
    'header_type' => $headerType,
    'header_text' => $payload['header']['text'] ?? '',
    'header_image' => null,
    'header_video' => null,
    'header_document' => null,
    'header_audio' => null,
    'header_document_name' => $payload['header']['doc_name'] ?? $payload['header']['media_name'] ?? null,
    'body' => $payload['body']['text'] ?? '',
    'footer' => $payload['footer']['text'] ?? '',
    'body_samples' => $payload['body']['samples'] ?? [],
    'buttons' => $payload['buttons'] ?? [],
    'button_mode' => $payload['button_mode'] ?? 'call_to_action',
    'is_opt_out' => $payload['is_opt_out'] ?? false,
    'rejection_reason' => $template?->rejection_reason,
    'is_carousel' => (bool) ($payload['carousel']['enabled'] ?? false) || TemplateCategoryCatalog::isCarouselSelection((string) $displayCategory),
    'carousel_cards' => $payload['carousel']['cards'] ?? [],
    'lto' => $payload['lto'] ?? [],
    'auth' => $payload['auth'] ?? [],
    'category' => $storedCategory,
    'preview_kind' => TemplateCategoryCatalog::isAuthentication($storedCategory)
        ? 'authentication'
        : (TemplateCategoryCatalog::isLto($storedCategory) ? 'lto' : 'standard'),
    'lto_offer' => null,
  ], is_array($previewData) ? $previewData : []);
  if (! empty($previewDefaults['is_carousel']) && filled($payload['carousel']['body'] ?? null)) {
      $previewDefaults['body'] = $payload['carousel']['body'];
  }
  // Ensure live preview JS always has a usable media URL per card (path → stream, or remote URL).
  if (! empty($previewDefaults['carousel_cards']) && is_array($previewDefaults['carousel_cards'])) {
      $previewDefaults['carousel_cards'] = collect($previewDefaults['carousel_cards'])
          ->map(function ($card) {
              if (! is_array($card)) {
                  return $card;
              }
              $media = $card['media_url']
                  ?? $card['media_preview_url']
                  ?? $card['header_media']
                  ?? $card['url']
                  ?? null;
              if (filled($media)) {
                  $card['media_url'] = $media;
              }

              return $card;
          })
          ->values()
          ->all();
  }
@endphp

<x-layouts.app :title="$title . ' - WapApp'" active="templates.index" :suppress-validation-toasts="true">
  <div
    class="flex flex-col bg-surface"
    data-template-builder
    data-template-step="{{ $active }}"
    data-preview-defaults='@json($previewDefaults)'
  >
    <div class="flex flex-col gap-4 p-4">
      <div class="flex flex-col gap-1">
        <h1 class="fd-page-title">Create Template</h1>
        <p class="fd-page-note max-w-[854px]">
          Create personalized message templates for initiating conversation with your customers.
        </p>
      </div>

      <x-ui.validation-errors class="max-w-[854px]" />

      <div class="flex flex-col gap-8">
        <div @class(['template-identity-row', 'template-identity-row--with-type' => ! $hideTemplateType])>
          <div class="template-identity-row__name flex min-w-0 flex-col gap-2">
            <label for="template_name" class="fd-label">
              Template Name
              @if ($editableName)
                <span class="text-[red]">*</span>
              @endif
            </label>
            @if ($editableName)
              <div data-validate-field>
                <input
                  id="template_name"
                  name="name"
                  form="{{ $identityForm }}"
                  type="text"
                  value="{{ $displayName }}"
                  required
                  pattern="[a-z0-9_]+"
                  oninput="this.value = this.value.toLowerCase().replace(/[^a-z0-9_]/g, '')"
                  class="fd-input w-full rounded-xl border border-solid border-border bg-elevated p-3.5 text-text-muted focus:border-green-500 focus:outline-none focus:ring-1 focus:ring-green-500 @error('name') border-red-500 @enderror"
                  placeholder="welcome_message"
                >
                <p class="mt-1 text-xs text-text-subtle">Only lowercase letters, numbers, and underscore (_) allowed</p>
                <x-ui.field-error field="name" />
              </div>
            @else
              <div class="fd-input w-full rounded-xl border border-solid border-border bg-elevated p-3.5 text-text-muted">
                {{ $templateName }}
              </div>
            @endif
          </div>

          <div class="template-identity-row__category flex min-w-0 flex-col gap-2">
            <label for="template_category" class="fd-label">
              Category
              @if ($editableMeta)
                <span class="text-[red]">*</span>
              @endif
            </label>
            @if ($editableMeta)
              <div data-validate-field>
                <x-ui.select id="template_category" name="category" form="{{ $identityForm }}" variant="default" class="w-full" required>
                  @foreach ($categoryLabels as $categoryValue => $categoryLabel)
                    @if ($categoryValue === TemplateCategoryCatalog::CAROUSEL && ! $canUseCarousel)
                      <option value="{{ $categoryValue }}" disabled @selected($displayCategory === $categoryValue)>
                        {{ $categoryLabel }} (Advance plan required)
                      </option>
                    @else
                      <option value="{{ $categoryValue }}" @selected($displayCategory === $categoryValue)>{{ $categoryLabel }}</option>
                    @endif
                  @endforeach
                </x-ui.select>
                <x-ui.field-error field="category" />
              </div>
            @else
              <div class="fd-input w-full rounded-xl border border-solid border-border bg-elevated p-3.5 text-text-muted">
                {{ TemplateCategoryCatalog::label($category) }}
              </div>
            @endif
          </div>

          <div class="template-identity-row__language flex min-w-0 flex-col gap-2">
            <label for="template_language" class="fd-label">
              Language
              @if ($editableMeta)
                <span class="text-[red]">*</span>
              @endif
            </label>
            @if ($editableMeta)
              <div data-validate-field>
                <x-ui.select id="template_language" name="language" form="{{ $identityForm }}" variant="default" class="w-full" required>
                  @if ($showDisplayLanguages)
                    @foreach (TemplateDisplayLanguageCatalog::options() as $languageCode => $languageLabel)
                      <option value="{{ $languageCode }}" @selected($displayLanguage === $languageCode)>{{ $languageLabel }}</option>
                    @endforeach
                  @else
                    <option value="en_GB" @selected($displayLanguage === 'en_GB')>English (UK)</option>
                    <option value="en_US" @selected($displayLanguage === 'en_US')>English (US)</option>
                  @endif
                </x-ui.select>
                <x-ui.field-error field="language" />
              </div>
            @else
              <div class="fd-input w-full rounded-xl border border-solid border-border bg-elevated p-3.5 text-text-muted">
                {{ $showDisplayLanguages && $template ? TemplateDisplayLanguageCatalog::labelForTemplate($template) : TemplateLanguageCatalog::label($language) }}
              </div>
            @endif
          </div>

          @if ($hideTemplateType)
            @if ($editableMeta)
              <input type="hidden" id="template_type" name="template_type" form="{{ $identityForm }}" value="{{ $displayType === 'auto_response' ? 'auto_response' : 'regular' }}">
            @endif
          @else
            <div class="template-identity-row__type flex min-w-0 flex-col gap-2">
              <label for="template_type" class="fd-label">
                Type
                @if ($editableMeta)
                  <span class="text-[red]">*</span>
                @endif
              </label>
              @if ($editableMeta)
                <div data-validate-field>
                  <x-ui.select id="template_type" name="template_type" form="{{ $identityForm }}" variant="default" class="w-full" required>
                    <option value="regular" @selected($displayType === 'regular')>Regular</option>
                    <option value="auto_response" @selected($displayType === 'auto_response')>Auto Response</option>
                  </x-ui.select>
                  <x-ui.field-error field="template_type" />
                </div>
              @else
                <div class="fd-input w-full rounded-xl border border-solid border-border bg-elevated p-3.5 text-text-muted">
                  {{ $templateType === 'auto_response' ? 'Auto Response' : 'Regular' }}
                </div>
              @endif
            </div>
          @endif
        </div>

        <x-templates.builder-nav :active="$active" :template="$template" :setup-complete="$isSetupComplete" :builder-steps="$builderSteps ?? null" />
      </div>
    </div>

    <div class="flex flex-col gap-6 px-4 pb-4 lg:flex-row lg:items-start lg:justify-between">
      {{-- Left editor stays put; taller preview scrolls independently on the page. --}}
      <div @class([
        'min-w-0 w-full max-w-[725px] lg:sticky lg:top-4 lg:self-start',
        'rounded-lg bg-elevated p-2' => $card,
      ])>
        {{ $slot }}
      </div>

      <div class="w-full shrink-0 lg:w-[425px]">
        @if (isset($preview))
          {{ $preview }}
        @else
          <x-templates.phone-preview>
            <x-templates.message-preview-bubble :preview-data="$previewDefaults" live :scroll-body="false" />
          </x-templates.phone-preview>
        @endif
      </div>
    </div>
  </div>
</x-layouts.app>
