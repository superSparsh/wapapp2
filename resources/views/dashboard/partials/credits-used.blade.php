@props([
  'credits' => [],
  'creditsPeriod' => 'daily',
])

@php
  $period = $creditsPeriod ?? ($credits['period'] ?? 'daily');
  $periodLabels = [
    'daily' => 'Daily',
    'weekly' => 'Weekly',
    'monthly' => 'Monthly',
    'yearly' => 'Yearly',
    'all' => 'All time',
  ];

  $serviceUsed = (int) ($credits['service'] ?? 0);
  $serviceLimit = $credits['service_limit'] ?? null;
  $serviceValue = $serviceLimit !== null
    ? number_format($serviceUsed).'/'.number_format((int) $serviceLimit)
    : number_format($serviceUsed);

  $freePerNumber = (int) ($credits['service_free_per_number'] ?? config('billing.service_free_messages_per_month', 1000));
  $whatsappNumbers = max(1, (int) ($credits['service_whatsapp_numbers'] ?? 1));
  $freeRemaining = (int) ($credits['service_free_remaining'] ?? 0);
  $perLine = is_array($credits['service_free_per_line'] ?? null) ? $credits['service_free_per_line'] : [];
  $showServiceFreeInfo = $serviceLimit !== null;
  $whatsappNumberLabel = $whatsappNumbers === 1 ? 'WhatsApp number' : 'WhatsApp numbers';
@endphp

<section
  class="relative z-10 flex min-h-0 flex-col justify-center gap-3 overflow-visible px-3 pb-3 pt-0 sm:min-h-[182px] sm:gap-4 sm:p-4 sm:pt-0"
  data-dashboard-credits
  data-credits-url="{{ route('dashboard.credits') }}"
>
  <div class="flex min-w-0 flex-wrap items-center gap-2 sm:gap-4">
    <h2 class="fd-section-title min-w-0 flex-1 basis-full sm:basis-auto">Credits Used</h2>
    <button type="button" data-credits-refresh class="fd-btn inline-flex min-h-10 min-w-0 items-center justify-center gap-2 rounded-lg border border-border bg-elevated px-2.5 py-2 text-xs font-medium text-text-primary transition-colors sm:gap-2.5 sm:px-3 sm:text-sm">
      <span data-refresh-text class="truncate">Refresh</span>
      <x-icons.nav-icon name="refresh-2" class="size-4 shrink-0" data-refresh-icon />
    </button>
    <label class="sr-only" for="credits_period">Sort by period</label>
    <select
      id="credits_period"
      name="credits_period"
      data-credits-period
      data-native-select="true"
      class="min-w-0 flex-1 rounded-lg border border-border bg-elevated py-2 pl-3 pr-8 text-xs font-medium text-text-primary outline-none focus:border-green-500 sm:min-w-[10.5rem] sm:flex-none sm:text-sm"
    >
      @foreach ($periodLabels as $value => $label)
        <option value="{{ $value }}" @selected($period === $value)>Sort by : {{ $label }}</option>
      @endforeach
    </select>
  </div>

  <div class="grid grid-cols-1 gap-3 overflow-visible sm:grid-cols-2 sm:gap-4 xl:grid-cols-4">
    <x-ui.credit-stat-card label="Sent" icon="send" data-credit-key="sent" :value="number_format((int) ($credits['sent'] ?? 0)).'/'.number_format((int) ($credits['sent_limit'] ?? 1000))" />

    <x-ui.credit-stat-card
      label="Marketing Conversations"
      icon="megaphone"
      data-credit-key="marketing"
      :value="number_format((int) ($credits['marketing'] ?? 0)).'/'.number_format((int) ($credits['marketing_limit'] ?? 1000))"
    >
      <x-slot name="info">
        <p class="font-semibold text-text-primary">Marketing</p>
        <p>Messages you send to promote your business - offers, sales, new products, or “buy again” reminders.</p>
        <p class="text-text-muted">Needs an approved marketing template. You can send these even if the customer hasn’t messaged you recently.</p>
      </x-slot>
    </x-ui.credit-stat-card>

    <x-ui.credit-stat-card
      label="Utility Conversations"
      icon="wrench"
      data-credit-key="utility"
      :value="number_format((int) ($credits['utility'] ?? 0)).'/'.number_format((int) ($credits['utility_limit'] ?? 1000))"
    >
      <x-slot name="info">
        <p class="font-semibold text-text-primary">Utility</p>
        <p>Helpful updates about something the customer already did - order confirmation, delivery status, payment reminder, or account alert.</p>
        <p class="text-text-muted">Not for promotions or sales. Needs an approved utility template.</p>
      </x-slot>
    </x-ui.credit-stat-card>

    @if ($showServiceFreeInfo)
      <x-ui.credit-stat-card
        label="Service messages"
        icon="headset"
        data-credit-key="service"
        data-service-free-card
        :value="$serviceValue"
      >
        <x-slot name="info">
          <p class="font-semibold text-text-primary">Service</p>
          <p>Normal chat replies after a customer messages you. For 24 hours you can reply freely - no template needed.</p>
          <p class="text-text-muted">After that window closes, use a template (marketing or utility) to message them again.</p>
          <div class="space-y-1 border-t border-border pt-2">
            <div data-service-free-summary class="font-semibold text-text-primary">
              {{ number_format($freeRemaining) }} free left this month
            </div>
            <p data-service-free-rule class="text-text-muted">
              {{ number_format($freePerNumber) }} free × {{ $whatsappNumbers }} {{ $whatsappNumberLabel }}
              · not shared across numbers
            </p>
            @if (count($perLine) > 0)
              <ul data-service-free-lines class="mt-1 space-y-1.5 border-t border-border pt-2">
                @foreach ($perLine as $line)
                  <li class="flex items-center justify-between gap-3">
                    <span class="truncate font-medium text-text-primary">{{ $line['label'] }}</span>
                    <span class="shrink-0 tabular-nums text-text-muted">{{ number_format((int) $line['remaining']) }}/{{ number_format((int) $line['limit']) }}</span>
                  </li>
                @endforeach
              </ul>
            @endif
          </div>
        </x-slot>
      </x-ui.credit-stat-card>
    @else
      <x-ui.credit-stat-card
        label="Service messages"
        icon="headset"
        data-credit-key="service"
        :value="$serviceValue"
      >
        <x-slot name="info">
          <p class="font-semibold text-text-primary">Service</p>
          <p>Normal chat replies after a customer messages or calls you. For 24 hours you can reply freely — no template needed.</p>
          <p class="text-text-muted">After that window closes, use a template (marketing or utility) to message them again.</p>
        </x-slot>
      </x-ui.credit-stat-card>
    @endif
  </div>
</section>
