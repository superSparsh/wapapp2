<x-layouts.app title="Inbox - WapApp" active="inbox.index" mainOverflow="overflow-hidden">
  <div
    class="flex h-full min-h-0 flex-col overflow-hidden"
    data-inbox-root
    data-poll-interval="{{ config('inbox.poll_interval_ms', 30000) }}"
    data-realtime-fallback-poll="{{ config('inbox.realtime_fallback_poll_ms', 15000) }}"
    data-realtime-enabled="{{ config('inbox.realtime_enabled') && in_array(config('broadcasting.default'), ['reverb', 'pusher', 'ably'], true) ? '1' : '0' }}"
    data-tenant-id="{{ tenant('id') }}"
    data-add-contact-url="{{ route('inbox.api.contacts.store') }}"
    data-threads-url="{{ route('inbox.api.threads') }}"
    data-inbox-base-url="{{ url('/inbox') }}"
    data-export-all-url="{{ route('inbox.api.export-all') }}"
    data-wallet-blocked="{{ ! empty($walletBlocked) ? '1' : '0' }}"
    data-threads-cursor="{{ $threadsCursor ?? '' }}"
    data-threads-has-more="{{ ! empty($threadsHasMore) ? '1' : '0' }}"
    data-unread-total="{{ (int) ($unreadTotal ?? 0) }}"
    data-active-line="{{ $activeLine->uuid ?? ($filters['line'] ?? '') }}"
    data-lookback-days="{{ (int) ($filters['lookback_days'] ?? config('inbox.default_lookback_days', 7)) }}"
    data-templates-url="{{ route('inbox.api.templates', array_filter(['line' => $activeLine?->uuid])) }}"
  >
    <div class="relative z-40 flex shrink-0 flex-col gap-1.5 px-3 pb-1 pt-2.5 sm:gap-2 sm:px-4 sm:pb-1.5 sm:pt-3" data-inbox-header>
      <h1 class="fd-page-title text-lg sm:text-xl">Inbox</h1>
      @include('inbox.partials.toolbar', [
        'filters' => $filters ?? [],
        'filterOptions' => $filterOptions ?? [],
        'selectedConversation' => $selectedConversation ?? null,
        'availableLines' => $availableLines ?? [],
        'activeLine' => $activeLine ?? null,
        'aiForAll' => $aiForAll ?? false,
        'showAddContact' => true,
        'unreadTotal' => $unreadTotal ?? 0,
      ])
    </div>

    <div class="relative min-h-0 flex-1 overflow-hidden">
      <div
        class="flex h-full min-h-0 min-w-0 flex-col gap-3 overflow-hidden bg-surface px-3 pb-3 lg:flex-row xl:gap-4 xl:px-4 xl:pb-4"
        data-inbox-workspace
        data-inbox-mobile-view="{{ ! empty($selectedConversation) ? 'chat' : 'list' }}"
      >
        @include('inbox.partials.contact-list', [
          'threads' => $threads ?? [],
          'selectedConversation' => $selectedConversation ?? null,
          'filters' => $filters ?? [],
          'availableLines' => $availableLines ?? [],
          'activeLine' => $activeLine ?? null,
          'threadsCursor' => $threadsCursor ?? null,
          'threadsHasMore' => $threadsHasMore ?? false,
        ])

        @if (! empty($selectedConversation) && ! empty($selectedContact))
          @include('inbox.partials.chat-panel', [
            'contact' => $selectedContact,
            'messages' => $messages ?? [],
            'conversation' => $selectedConversation,
            'assignableAgents' => $assignableAgents ?? collect(),
            'menuOpen' => false,
            'walletBlocked' => $walletBlocked ?? false,
            'messagesHasMore' => $messagesHasMore ?? false,
            'messagesOldestId' => $messagesOldestId ?? null,
            'activeLine' => $activeLine ?? null,
          ])
        @else
          @include('inbox.partials.chat-empty')
        @endif
      </div>
    </div>
  </div>

  @include('inbox.partials.modals', ['activeModal' => $activeModal ?? null])
</x-layouts.app>
