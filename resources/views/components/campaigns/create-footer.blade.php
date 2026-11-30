@props([
    'cancelRoute' => 'campaigns.index',
    'showCancel' => true,
    'previousRoute' => null,
    'nextRoute' => null,
    'nextLabel' => 'Next step',
    'previousLabel' => 'Previous Step',
    'secondaryNextRoute' => null,
    'secondaryNextLabel' => null,
    'secondaryOpenModal' => null,
])

@php
$resolveUrl = fn ($val) => $val && str_starts_with($val, 'http') ? $val : ($val ? route($val) : null);
$cancelUrl = $resolveUrl($cancelRoute);
$prevUrl = $resolveUrl($previousRoute);
@endphp

<div class="sticky bottom-0 z-50 border-t border-[rgba(90,90,90,0.15)] bg-elevated p-3 sm:p-4" data-wizard-footer>
  <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
    <div class="flex min-w-0 items-center gap-2 sm:gap-3">
      @if ($showCancel)
        <a href="{{ $cancelUrl }}" class="fd-btn inline-flex min-h-11 min-w-0 flex-1 items-center justify-center rounded-lg border border-green-500 bg-elevated px-4 py-2.5 text-sm font-semibold text-green-500 transition-colors hover:bg-surface sm:flex-none sm:px-6 sm:py-3 sm:text-base">
          Cancel
        </a>
      @elseif ($prevUrl)
        <a href="{{ $prevUrl }}" class="fd-btn inline-flex min-h-11 min-w-0 flex-1 items-center justify-center rounded-lg border border-green-500 bg-elevated px-4 py-2.5 text-sm font-semibold text-green-500 transition-colors hover:bg-surface sm:flex-none sm:px-6 sm:py-3 sm:text-base">
          {{ $previousLabel }}
        </a>
      @endif
    </div>

    <div class="flex min-w-0 flex-wrap items-stretch justify-end gap-2 sm:items-center" data-action-bar>
      @if ($showCancel && $prevUrl)
        <a href="{{ $prevUrl }}" class="fd-btn inline-flex min-h-11 items-center justify-center rounded-lg border border-green-500 bg-elevated px-4 py-2.5 text-sm font-semibold text-green-500 transition-colors hover:bg-surface sm:px-6 sm:py-3 sm:text-base">
          {{ $previousLabel }}
        </a>
      @endif

      @if ($secondaryNextLabel && $secondaryOpenModal)
        <button
          type="button"
          data-open-modal="{{ $secondaryOpenModal }}"
          class="fd-btn inline-flex min-h-11 items-center justify-center rounded-lg bg-green-500 px-4 py-2.5 text-sm font-semibold text-primary-2 transition-colors hover:opacity-90 sm:px-6 sm:py-3 sm:text-base"
        >
          {{ $secondaryNextLabel }}
        </button>
      @elseif ($secondaryNextRoute && $secondaryNextLabel)
        <a href="{{ $secondaryNextRoute }}" class="fd-btn inline-flex min-h-11 items-center justify-center rounded-lg bg-green-500 px-4 py-2.5 text-sm font-semibold text-primary-2 transition-colors hover:opacity-90 sm:px-6 sm:py-3 sm:text-base">
          {{ $secondaryNextLabel }}
        </a>
      @endif

      @if ($nextRoute)
        <button type="submit" form="campaign-wizard-form" class="fd-btn inline-flex min-h-11 items-center justify-center rounded-lg bg-green-500 px-4 py-2.5 text-sm font-semibold text-primary-2 transition-colors hover:opacity-90 sm:px-6 sm:py-3 sm:text-base">
          {{ $nextLabel }}
        </button>
      @endif
    </div>
  </div>
</div>
