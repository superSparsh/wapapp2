@php
  $menuOpen = $menuOpen ?? false;
  $contact = $contact ?? [
    'initials' => '??',
    'name' => 'Contact',
    'phone' => '',
    'ai_enabled' => false,
  ];
  $messages = $messages ?? [];
  $conversation = $conversation ?? null;
  $assignableAgents = $assignableAgents ?? collect();
  $walletBlocked = (bool) ($walletBlocked ?? false);
  $messagesHasMore = (bool) ($messagesHasMore ?? false);
  $messagesOldestId = $messagesOldestId ?? null;
  $activeLine = $activeLine ?? null;
@endphp

<div
  class="relative flex h-full min-h-0 min-w-0 flex-1 flex-col overflow-hidden rounded-xl"
  data-inbox-chat
  data-wallet-blocked="{{ $walletBlocked ? '1' : '0' }}"
  data-stopped="{{ ! empty($contact['stopped']) ? '1' : '0' }}"
  @if ($conversation)
    data-conversation-uuid="{{ $conversation->uuid }}"
    data-messages-url="{{ route('inbox.api.messages', $conversation) }}"
    data-send-url="{{ route('inbox.api.send', $conversation) }}"
    data-media-url="{{ route('inbox.api.send-media', $conversation) }}"
    data-template-url="{{ route('inbox.api.send-template', $conversation) }}"
    data-flow-url="{{ route('inbox.api.send-flow', $conversation) }}"
    data-flows-url="{{ route('getflowData') }}"
    data-interactive-url="{{ route('inbox.api.send-interactive', $conversation) }}"
    data-interactive-messages-url="{{ route('inbox.api.interactive-messages') }}"
    data-location-url="{{ route('inbox.api.send-location', $conversation) }}"
    data-sticker-url="{{ route('inbox.api.send-sticker', $conversation) }}"
    data-contact-url="{{ route('inbox.api.send-contact', $conversation) }}"
    data-payment-url="{{ route('inbox.api.request-payment', $conversation) }}"
    data-opt-in-url="{{ route('inbox.api.resend-opt-in', $conversation) }}"
    data-templates-url="{{ route('inbox.api.templates', array_filter(['line' => $activeLine->uuid ?? null])) }}"
    data-window-url="{{ route('inbox.api.window', $conversation) }}"
    data-window-hours="{{ config('whatsapp.service_window_hours', 24) }}"
    data-read-url="{{ route('inbox.api.read', $conversation) }}"
    data-assign-url="{{ route('inbox.api.assign', $conversation) }}"
    data-export-url="{{ route('inbox.api.export', $conversation) }}"
    data-response-type-url="{{ route('inbox.api.response-type', $conversation) }}"
    data-interactive-compose-url="{{ route('inbox.api.send-interactive-compose', $conversation) }}"
    data-delete-url="{{ route('inbox.api.destroy', $conversation) }}"
  @endif
>
  <img
    src="{{ asset('images/inbox/chat-wallpaper.png') }}"
    alt=""
    class="pointer-events-none absolute inset-0 size-full rounded-xl object-cover"
  >

  <div
    class="relative flex shrink-0 flex-nowrap items-center gap-x-1.5 gap-y-2 overflow-x-auto rounded-t-xl bg-green-500 p-2 lg:flex-wrap lg:overflow-visible lg:rounded-t-xl xl:gap-x-2"
    data-inbox-chat-header
  >
    <a
      href="{{ route('inbox.index', array_filter([
        'q' => request('q'),
        'scope' => request('scope'),
        'assignee' => request('assignee'),
        'days' => request('days'),
        'line' => request('line') ?: ($activeLine->uuid ?? null),
      ], fn ($value) => $value !== null && $value !== '')) }}"
      class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-white/10 transition hover:bg-white/20 lg:size-8 lg:bg-transparent lg:hover:bg-transparent"
      aria-label="Back to conversations"
    >
      <img src="{{ asset('images/inbox/arrow-square-left.svg') }}" alt="" class="size-8" width="32" height="32">
    </a>
    <div class="fd-btn-sm flex size-9 shrink-0 items-center justify-center rounded-full bg-green-50 text-sm text-green-500 xl:size-10 xl:text-base">
      {{ $contact['initials'] }}
    </div>
    <div class="min-w-0 flex-1 basis-[8rem]">
      <div class="flex flex-wrap items-center gap-2" data-inbox-contact-title>
        <p class="fd-card-title truncate text-sm text-text-subtle xl:text-base">{{ $contact['name'] }}</p>
        <span
          data-inbox-stop-badge
          class="rounded bg-red-100 px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-red-700 {{ empty($contact['stopped']) ? 'hidden' : '' }}"
          title="{{ $contact['stop_label'] ?? 'Marked STOP' }}"
        >
          STOP
        </span>
      </div>
      @if (! empty($contact['phone']) && $contact['phone'] !== $contact['name'])
        <p class="fd-table-cell truncate text-xs text-white xl:text-sm">{{ $contact['phone'] }}</p>
      @endif
      <p
        data-inbox-stop-subtitle
        class="mt-0.5 truncate text-[11px] font-medium text-white/90 {{ empty($contact['stopped']) ? 'hidden' : '' }}"
      >{{ $contact['stop_label'] ?? 'This contact marked STOP and is unsubscribed' }}</p>
    </div>
    @if ($conversation)
      <div class="flex shrink-0 items-center gap-1.5 rounded-lg bg-white/10 px-2 py-1.5 xl:gap-2.5 xl:px-3 xl:py-2">
        <div class="hidden min-w-0 flex-col xl:flex">
          <span class="text-xs font-semibold leading-tight text-white" data-inbox-ai-mode>{{ ! empty($contact['ai_enabled']) ? 'AI' : 'Human' }}</span>
          <span class="text-[10px] leading-tight text-white/75" data-inbox-ai-status>
            {{ ! empty($contact['ai_enabled']) ? 'AI reply' : 'Human reply' }}
          </span>
        </div>
        <x-ui.toggle-switch
          :active="! empty($contact['ai_enabled'])"
          data-inbox-ai-toggle
          aria-label="Toggle AI Reply"
        />
      </div>
      <a
        href="{{ route('inbox.api.export', [$conversation, 'content' => 'both']) }}"
        data-inbox-export-chat
        class="hidden shrink-0 items-center gap-1.5 rounded-lg bg-white/10 px-2 py-1.5 text-xs font-medium text-white transition hover:bg-white/20 sm:inline-flex xl:px-3 xl:py-2"
        title="Export chat + flow form responses"
      >
        <x-icons.nav-icon name="document-text" class="size-3.5" />
        <span class="hidden 2xl:inline">Export</span>
      </a>
      <button
        type="button"
        data-inbox-delete-chat
        data-delete-url="{{ route('inbox.api.destroy', $conversation) }}"
        class="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-white/10 px-2 py-1.5 text-xs font-medium text-white transition hover:bg-red-500/80 xl:px-3 xl:py-2"
        title="Delete this chat"
      >
        <x-icons.nav-icon name="trash" class="size-3.5 brightness-0 invert" />
        <span class="hidden 2xl:inline">Delete</span>
      </button>
    @endif
    @if ($conversation && $assignableAgents->isNotEmpty())
      <label class="hidden min-w-0 shrink-0 sm:block">
        <span class="sr-only">Assign agent</span>
        {{-- Native select: themed custom dropdowns clip inside the chat header. --}}
        <select
          data-inbox-assignee
          data-native-select="true"
          class="max-w-[96px] rounded bg-green-600 px-2 py-1 text-xs text-white focus:outline-none xl:max-w-[140px] 2xl:max-w-[160px]"
          title="Assign agent"
        >
          <option value="unassigned" @selected(empty($contact['assignee']))>Unassigned</option>
          @foreach ($assignableAgents as $agent)
            <option value="{{ $agent['key'] }}" @selected(($contact['assignee'] ?? null) === $agent['key'])>{{ $agent['label'] }}</option>
          @endforeach
        </select>
      </label>
    @endif
    <button
      type="button"
      data-inbox-minimize
      hidden
      class="hidden flex shrink-0 items-center justify-center gap-2 rounded-lg border border-white/30 bg-white/10 px-3 py-2 text-xs font-semibold text-white transition hover:bg-white/20"
      title="Restore conversation"
    >
      <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M19 12H5m7-7-7 7 7 7"/>
      </svg>
      Minimize
    </button>
    <button
      type="button"
      data-inbox-maximize
      class="hidden shrink-0 items-center justify-center rounded-lg border border-white/30 bg-white/10 p-2 transition hover:bg-white/20 lg:flex"
      aria-label="Maximize conversation"
      aria-pressed="false"
    >
      <img
        src="{{ asset('images/automation/maximize.svg') }}"
        alt=""
        class="size-5 brightness-0 invert"
        width="20"
        height="20"
        data-inbox-maximize-icon
      >
    </button>
  </div>

  <div
    class="relative z-0 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto overscroll-contain p-4"
    data-inbox-messages
    data-oldest-id="{{ $messagesOldestId ?? '' }}"
    data-has-more="{{ $messagesHasMore ? '1' : '0' }}"
  >
    @php $lastDateKey = null; @endphp
    @foreach ($messages as $message)
      @php
        $isOutbound = ! empty($message['is_outbound']);
        $messageType = (string) ($message['message_type'] ?? 'text');
        $mediaUrl = $message['media_url'] ?? null;
        $fileName = $message['file_name'] ?? null;
        $body = trim((string) ($message['body'] ?? ''));
        $contacts = is_array($message['contacts'] ?? null) ? $message['contacts'] : [];
        $templateCode = trim((string) ($message['template_code'] ?? ''));
        $interactivePreview = is_array($message['interactive_preview'] ?? null)
          ? $message['interactive_preview']
          : null;
        $dateKey = $message['date_key'] ?? null;
        $dateLabel = $message['date_label'] ?? null;
      @endphp
      @if ($dateKey && $dateKey !== $lastDateKey)
        <div class="flex justify-center py-1" data-inbox-date-sep="{{ $dateKey }}">
          <span class="rounded-full bg-elevated/90 px-3 py-1 text-[11px] font-semibold text-text-body shadow-sm">
            {{ $dateLabel }}
          </span>
        </div>
        @php $lastDateKey = $dateKey; @endphp
      @endif
      <div
        @class(['flex', 'justify-end' => $isOutbound, 'justify-start' => ! $isOutbound])
        @if (! empty($message['uuid'])) data-message-uuid="{{ $message['uuid'] }}" @endif
        @if (! empty($message['id'])) data-message-id="{{ $message['id'] }}" @endif
        @if ($dateKey) data-date-key="{{ $dateKey }}" @endif
        @if ($dateLabel) data-date-label="{{ $dateLabel }}" @endif
      >
        <div @class([
          'max-w-[min(640px,100%)] break-words rounded-bl-[12px] rounded-br-[12px] rounded-tr-[12px] p-3 text-xs leading-[1.8] text-text-body xl:p-4',
          'bg-green-100 rounded-tl-[12px]' => $isOutbound,
          'bg-muted-surface' => ! $isOutbound,
        ]) style="font-family: 'Poppins', var(--font-sans)">
          @if (in_array($messageType, ['image', 'sticker'], true) && $mediaUrl)
            <button
              type="button"
              data-inbox-media-open
              data-media-type="image"
              data-media-url="{{ $mediaUrl }}"
              class="mb-2 block max-w-full cursor-zoom-in border-0 bg-transparent p-0 text-left"
            >
              <img src="{{ $mediaUrl }}" alt="{{ $fileName ?: 'Media' }}" class="pointer-events-none max-h-72 max-w-full rounded-lg object-contain">
            </button>
            @if ($body !== '')
              <div>{{ $body }}</div>
            @endif
          @elseif ($messageType === 'video' && $mediaUrl)
            <button
              type="button"
              data-inbox-media-open
              data-media-type="video"
              data-media-url="{{ $mediaUrl }}"
              class="mb-2 block max-w-full cursor-zoom-in border-0 bg-transparent p-0 text-left"
            >
              <video src="{{ $mediaUrl }}" class="pointer-events-none max-h-72 max-w-full rounded-lg" muted preload="metadata"></video>
            </button>
            @if ($body !== '')
              <div>{{ $body }}</div>
            @endif
          @elseif ($messageType === 'audio')
            <div class="flex w-full min-w-[220px] flex-col gap-1">
              @if ($mediaUrl)
                <audio controls preload="metadata" class="w-full" data-inbox-audio>
                  <source src="{{ $mediaUrl }}" type="audio/ogg">
                  <source src="{{ $mediaUrl }}" type="audio/mpeg">
                </audio>
                <a href="{{ $mediaUrl }}" target="_blank" rel="noopener" download class="text-[11px] font-medium text-green-700 underline">
                  {{ $fileName ?: 'Download voice message' }}
                </a>
              @else
                <div class="text-sm text-gray-600">Voice message (saving locally…)</div>
              @endif
            </div>
          @elseif ($messageType === 'document' && $mediaUrl)
            <a href="{{ $mediaUrl }}" target="_blank" rel="noopener" class="font-semibold text-green-700 underline">
              {{ $fileName ?: 'Download document' }}
            </a>
            @if ($body !== '')
              <div class="mt-1">{{ $body }}</div>
            @endif
          @elseif ($messageType === 'location' && isset($message['latitude'], $message['longitude']))
            <a
              href="https://www.google.com/maps?q={{ $message['latitude'] }},{{ $message['longitude'] }}"
              target="_blank"
              rel="noopener"
              class="font-semibold text-green-700 underline"
            >
              View location ({{ $message['latitude'] }}, {{ $message['longitude'] }})
            </a>
          @elseif ($messageType === 'contact' && $contacts !== [])
            <div class="flex flex-col gap-2">
              @foreach ($contacts as $sharedContact)
                @php
                  $contactName = is_array($sharedContact['name'] ?? null)
                    ? (string) ($sharedContact['name']['formatted_name'] ?? $sharedContact['name']['first_name'] ?? 'Contact')
                    : (string) ($sharedContact['name'] ?? ($body !== '' ? $body : 'Contact'));
                  $contactPhone = is_array($sharedContact['phones'][0] ?? null)
                    ? (string) ($sharedContact['phones'][0]['phone'] ?? '')
                    : '';
                  $contactCompany = is_array($sharedContact['org'] ?? null)
                    ? (string) ($sharedContact['org']['company'] ?? '')
                    : '';
                @endphp
                <div class="rounded-lg border border-green-200/80 bg-white/70 px-3 py-2">
                  <div class="text-[10px] font-semibold uppercase tracking-wide text-green-700">Contact</div>
                  <div class="mt-1 font-semibold text-text-subtle">{{ $contactName }}</div>
                  @if ($contactPhone !== '')
                    <div class="text-text-body/70">{{ $contactPhone }}</div>
                  @endif
                  @if ($contactCompany !== '')
                    <div class="text-text-body/60">{{ $contactCompany }}</div>
                  @endif
                </div>
              @endforeach
            </div>
          @elseif ($messageType === 'template')
            @php
              $templateName = trim((string) ($message['template_name'] ?? ''));
              $templateButtons = is_array($message['template_buttons'] ?? null) ? $message['template_buttons'] : [];
              $isProviderCodeBody = $body !== '' && ($body === $templateCode || preg_match('/^[0-9]{10,}$/', $body));
              $templateActions = [];
              foreach ($templateButtons as $templateButton) {
                  if (is_string($templateButton)) {
                      $templateActions[] = ['text' => $templateButton, 'type' => 'quick_reply'];
                  } elseif (is_array($templateButton)) {
                      $templateActions[] = [
                          'text' => (string) ($templateButton['text'] ?? ''),
                          'type' => (string) ($templateButton['type'] ?? 'quick_reply'),
                      ];
                  }
              }
            @endphp
            @if ($body !== '' && ! $isProviderCodeBody)
              <x-inbox.wa-rich-message
                :body="$body"
                :actions="$templateActions"
                :caption="$templateName !== '' ? 'Template · '.$templateName : 'Template'"
              />
            @else
              <div class="inline-flex items-center gap-2 rounded-full border border-green-300 bg-white/70 px-3 py-1 text-[11px] font-semibold text-green-800">
                <span>Template</span>
                <span class="font-medium text-text-body">{{ $templateName !== '' ? $templateName : ($templateCode !== '' ? $templateCode : ($body !== '' ? $body : 'message')) }}</span>
              </div>
            @endif
          @elseif ($messageType === 'interactive')
            @php
              $interactiveBody = trim((string) ($interactivePreview['body'] ?? $body));
              $interactiveActions = is_array($interactivePreview['actions'] ?? null) ? $interactivePreview['actions'] : [];
              if ($interactiveActions === [] && is_array($interactivePreview['buttons'] ?? null)) {
                  foreach ($interactivePreview['buttons'] as $buttonLabel) {
                      $interactiveActions[] = ['text' => (string) $buttonLabel, 'type' => 'quick_reply'];
                  }
              }
              $flowReply = is_array($interactivePreview['flow_reply'] ?? null) ? $interactivePreview['flow_reply'] : null;
              $flowFields = is_array($flowReply['fields'] ?? null) ? $flowReply['fields'] : [];
            @endphp
            <div class="flex flex-col gap-2">
              @if ($flowReply !== null)
                <div class="text-[10px] font-semibold uppercase tracking-wide text-green-700">
                  {{ $flowReply['title'] ?? 'Form submitted' }}
                </div>
                @if (! empty($flowReply['flow_name']))
                  <div class="text-[11px] text-text-body/70">{{ $flowReply['flow_name'] }}</div>
                @endif
                @if ($flowFields !== [])
                  <div class="mt-0.5 flex flex-col gap-1.5 rounded-lg border border-green-200/80 bg-white/70 p-2">
                    @foreach ($flowFields as $field)
                      @php
                        $fieldLabel = trim((string) ($field['label'] ?? $field['name'] ?? 'Field'));
                        $fieldValue = trim((string) ($field['value'] ?? ''));
                      @endphp
                      @continue($fieldValue === '')
                      <div class="flex flex-col gap-0.5">
                        <span class="text-[10px] font-semibold uppercase tracking-wide text-text-body/55">{{ $fieldLabel }}</span>
                        <span class="text-xs font-medium text-text-body break-words">{{ $fieldValue }}</span>
                      </div>
                    @endforeach
                  </div>
                @else
                  <div class="text-xs text-text-body/70">No form answers were included in this reply.</div>
                @endif
              @else
                <x-inbox.wa-rich-message
                  :body="$interactiveBody !== '' ? $interactiveBody : '[interactive]'"
                  :header="$interactivePreview['header'] ?? null"
                  :footer="$interactivePreview['footer'] ?? ''"
                  :actions="$interactiveActions"
                  :list="$interactivePreview['list'] ?? null"
                />
              @endif
            </div>
          @elseif ($messageType === 'reaction')
            @php
              $reactionEmoji = trim((string) ($message['reaction_emoji'] ?? $body));
              $reactionRemoved = ! empty($message['reaction_removed']) || $reactionEmoji === '' || $reactionEmoji === 'Reaction removed';
            @endphp
            <div class="flex flex-col items-start gap-1">
              <div class="text-[10px] font-semibold uppercase tracking-wide text-green-700">Reaction</div>
              @if ($reactionRemoved)
                <div class="text-text-body/70">Reaction removed</div>
              @else
                <div class="text-3xl leading-none">{{ $reactionEmoji }}</div>
              @endif
            </div>
          @else
            {{ $body !== '' ? $body : '['.$messageType.']' }}
          @endif
          <div class="mt-1 flex items-center justify-end gap-1 text-[10px] leading-none text-text-body/55">
            <span data-message-time>{{ $message['time'] ?? '' }}</span>
            @if ($isOutbound)
              @php
                $status = strtolower((string) ($message['status'] ?? 'queued'));
                $failedReason = trim((string) ($message['failed_reason'] ?? ''));
                if ($failedReason === '') {
                  $failedReason = 'Message failed to send.';
                }
              @endphp
              <span
                @class([
                  'inline-flex items-center',
                  'cursor-help' => $status === 'failed',
                ])
                data-message-status="{{ $status }}"
                @if ($status === 'failed')
                  data-failed-reason="{{ $failedReason }}"
                  aria-label="{{ $failedReason }}"
                @else
                  title="{{ ucfirst($status) }}"
                @endif
              >
                @if ($status === 'failed')
                  <span class="font-semibold text-red-500">Failed</span>
                @elseif ($status === 'read')
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 15" width="14" height="14" aria-label="read" class="text-[#53bdeb]">
                    <path fill="currentColor" d="M15.01 3.316l-.478-.372a.365.365 0 0 0-.51.063L8.666 9.879a.32.32 0 0 1-.484.033l-.358-.325a.319.319 0 0 0-.484.032l-.378.483a.418.418 0 0 0 .036.541l1.32 1.266c.143.14.361.125.484-.033l6.272-8.048a.366.366 0 0 0-.064-.512zm-4.1 0l-.478-.372a.365.365 0 0 0-.51.063L4.566 9.879a.32.32 0 0 1-.484.033L1.891 7.769a.366.366 0 0 0-.515.006l-.423.433a.364.364 0 0 0 .006.514l3.258 3.185c.143.14.361.125.484-.033l6.272-8.048a.365.365 0 0 0-.063-.51z"/>
                  </svg>
                @elseif (in_array($status, ['delivered', 'sent', 'queued', 'pending'], true))
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 15" width="14" height="14" aria-label="{{ $status }}" class="text-text-body/50">
                    <path fill="currentColor" d="M15.01 3.316l-.478-.372a.365.365 0 0 0-.51.063L8.666 9.879a.32.32 0 0 1-.484.033l-.358-.325a.319.319 0 0 0-.484.032l-.378.483a.418.418 0 0 0 .036.541l1.32 1.266c.143.14.361.125.484-.033l6.272-8.048a.366.366 0 0 0-.064-.512zm-4.1 0l-.478-.372a.365.365 0 0 0-.51.063L4.566 9.879a.32.32 0 0 1-.484.033L1.891 7.769a.366.366 0 0 0-.515.006l-.423.433a.364.364 0 0 0 .006.514l3.258 3.185c.143.14.361.125.484-.033l6.272-8.048a.365.365 0 0 0-.063-.51z"/>
                  </svg>
                @endif
              </span>
            @endif
          </div>
        </div>
      </div>
    @endforeach
  </div>

  <div
    class="relative z-20 flex shrink-0 flex-col gap-2.5 p-3 sm:gap-4 sm:p-4"
    data-inbox-composer-bar
  >
    <div
      data-inbox-window-banner
      class="hidden rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-900"
      role="status"
    >
      <span data-inbox-window-banner-text>
        Session expired. Send an approved template message to reach this contact again.

When they reply, a 24-hour window opens so you can send normal free-form messages.

Sending a template alone does not start that window - the customer still needs to reply once so the 24-hour window can begin.
      </span>
    </div>

    <form data-inbox-send-form data-inbox-composer data-no-loader class="relative">
      <div class="flex items-center gap-3 rounded-lg bg-elevated p-3 sm:gap-3.5 sm:p-3.5">
        <div class="relative z-50 shrink-0" data-inbox-menu-anchor>
          <button
            type="button"
            data-inbox-menu-toggle
            data-inbox-session-action
            class="flex size-8 cursor-pointer items-center justify-center sm:size-5"
            aria-expanded="{{ $menuOpen ? 'true' : 'false' }}"
            aria-controls="inbox-message-menu"
          >
            <x-icons.nav-icon name="add" class="size-5" />
          </button>
        </div>
        <input
          type="text"
          name="body"
          data-inbox-message-input
          data-inbox-session-action
          placeholder="Type a message"
          class="fd-input min-w-0 flex-1 bg-transparent text-sm placeholder:text-text-body focus:outline-none disabled:cursor-not-allowed disabled:opacity-50 sm:text-xs"
          autocomplete="off"
          required
        >
        <button type="submit" class="shrink-0 text-sm font-semibold text-green-600 disabled:cursor-not-allowed disabled:opacity-50 sm:text-xs" data-inbox-send-button data-inbox-session-action>Send</button>
      </div>
    </form>

    <div class="flex flex-nowrap items-stretch gap-1.5 sm:gap-2" data-inbox-expired-actions>
      <button
        type="button"
        data-open-modal="send-templates"
        class="fd-btn inline-flex min-w-0 flex-1 items-center justify-center gap-1 rounded border border-green-500 bg-green-100 px-1.5 py-2 text-[10px] font-semibold leading-tight text-primary-2 transition-colors hover:opacity-90 sm:gap-1.5 sm:px-2.5 sm:py-2.5 sm:text-xs"
        title="Send Template Message"
      >
        <x-icons.nav-icon name="device-message" class="size-3.5 shrink-0 sm:size-4" />
        <span class="truncate">Send Template</span>
      </button>
      <button
        type="button"
        data-inbox-resend-opt-in
        class="fd-btn inline-flex min-w-0 flex-1 items-center justify-center gap-1 rounded border border-green-500 bg-green-100 px-1.5 py-2 text-[10px] font-semibold leading-tight text-primary-2 transition-colors hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 sm:gap-1.5 sm:px-2.5 sm:py-2.5 sm:text-xs"
        title="Resend opt-in"
      >
        <x-icons.nav-icon name="device-message" class="size-3.5 shrink-0 sm:size-4" />
        <span class="truncate">Resend opt-in</span>
      </button>
      <button
        type="button"
        data-open-modal="request-payment"
        class="fd-btn inline-flex min-w-0 flex-1 items-center justify-center gap-1 rounded border border-green-500 bg-green-100 px-1.5 py-2 text-[10px] font-semibold leading-tight text-primary-2 transition-colors hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 sm:gap-1.5 sm:px-2.5 sm:py-2.5 sm:text-xs"
        title="Send Payment Link"
      >
        <x-icons.nav-icon name="wallet" class="size-3.5 shrink-0 sm:size-4" />
        <span class="truncate">Payment Link</span>
      </button>
    </div>
  </div>

  @include('inbox.partials.message-menu', ['menuOpen' => $menuOpen])
</div>

{{-- Fullscreen media viewer (photo / video click) --}}
<div
  id="inbox-media-lightbox"
  class="fixed inset-0 z-[200] hidden items-center justify-center bg-black/85 p-4"
  data-inbox-media-lightbox
  role="dialog"
  aria-modal="true"
  aria-label="Media preview"
>
  <button
    type="button"
    data-inbox-media-close
    class="absolute top-4 right-4 rounded-full bg-white/15 px-3 py-1.5 text-sm font-semibold text-white hover:bg-white/25"
  >
    Close
  </button>
  <img data-inbox-lightbox-image src="" alt="" class="hidden max-h-[90vh] max-w-[90vw] rounded-lg object-contain">
  <video data-inbox-lightbox-video src="" class="hidden max-h-[90vh] max-w-[90vw] rounded-lg" controls playsinline></video>
</div>
