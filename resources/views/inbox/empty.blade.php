<x-layouts.app title="Inbox - WapApp" active="inbox" mainOverflow="overflow-hidden">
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
        'selectedConversation' => null,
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
        data-inbox-mobile-view="list"
      >
      <div
        class="flex min-h-0 w-full flex-1 flex-col gap-2.5 lg:w-[300px] lg:flex-none lg:shrink-0 xl:w-[360px] 2xl:w-[405px]"
        data-inbox-thread-panel
        data-threads-cursor="{{ $threadsCursor ?? '' }}"
        data-threads-has-more="{{ ! empty($threadsHasMore) ? '1' : '0' }}"
      >
        <form class="flex shrink-0 items-center gap-3 rounded-lg bg-elevated p-3" data-inbox-search-form>
          @if (! empty(($activeLine->uuid ?? null) ?: ($filters['line'] ?? null)))
            <input type="hidden" name="line" value="{{ $activeLine->uuid ?? $filters['line'] }}">
          @endif
          <x-icons.nav-icon name="search-inbox" class="size-5 shrink-0 text-text-body/60" />
          <input
            type="search"
            name="q"
            placeholder="Search by name or number"
            class="fd-filter-placeholder min-w-0 flex-1 bg-transparent focus:outline-none"
            data-inbox-search-input
            autocomplete="off"
          >
        </form>

        <div class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-[12px] bg-elevated shadow-[0px_4px_6px_rgba(0,0,0,0.04)]" data-inbox-thread-card>
          <div class="flex min-h-0 flex-1 flex-col items-center justify-center overflow-y-auto px-8 py-16 text-center touch-pan-y" data-inbox-thread-list>
            <div class="flex size-16 items-center justify-center rounded-full bg-green-50">
              <x-icons.nav-icon name="device-message" class="size-8 text-green-500" />
            </div>
            <h3 class="mt-4 text-base font-semibold text-text-subtle" style="font-family: var(--font-display)">No conversations yet</h3>
            <p class="mt-2 max-w-xs text-sm leading-[1.4] text-text-body/60" style="font-family: var(--font-display)">When customers message your WhatsApp number, conversations will appear here.</p>
            <button
              type="button"
              data-open-modal="add-contact"
              class="fd-btn mt-6 inline-flex items-center gap-2 rounded-lg bg-green-500 px-4 py-2 text-sm font-medium text-primary-2 hover:opacity-90"
            >
              <x-icons.nav-icon name="add" class="size-4" />
              Add New Contact
            </button>
          </div>
        </div>
      </div>

      <div class="relative hidden h-full min-h-0 min-w-0 flex-1 items-center justify-center overflow-hidden rounded-xl lg:flex" data-inbox-chat-empty>
        <img
          src="{{ asset('images/inbox/chat-wallpaper.png') }}"
          alt=""
          class="pointer-events-none absolute inset-0 size-full rounded-xl object-cover opacity-40"
        >
        <div class="relative flex flex-col items-center text-center">
          <div class="flex size-20 items-center justify-center rounded-full bg-elevated/80">
            <x-icons.nav-icon name="device-message" class="size-10 text-text-body/40" />
          </div>
          <p class="mt-4 text-sm text-text-body/60" style="font-family: var(--font-display)">Select a conversation to start messaging</p>
        </div>
      </div>
      </div>
    </div>
  </div>

  @include('inbox.partials.modals', ['activeModal' => null])
</x-layouts.app>
