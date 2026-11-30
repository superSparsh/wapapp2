@props(['title', 'count', 'total', 'percent', 'color' => 'blue', 'icon' => 'task', 'iconSrc' => null, 'detailsHref' => null, 'detailsLinkColor' => 'text-green-500'])

@php
$styles = match($color) {
    'blue' => ['bg' => 'bg-stat-blue/10', 'border' => 'border-stat-blue', 'text' => 'text-stat-blue', 'bar' => 'bg-stat-blue'],
    'green' => ['bg' => 'bg-stat-green/10', 'border' => 'border-stat-green', 'text' => 'text-stat-green', 'bar' => 'bg-stat-green'],
    'red' => ['bg' => 'bg-stat-red/10', 'border' => 'border-stat-red', 'text' => 'text-stat-red', 'bar' => 'bg-stat-red'],
    'emerald' => ['bg' => 'bg-stat-emerald/10', 'border' => 'border-stat-emerald', 'text' => 'text-stat-emerald', 'bar' => 'bg-stat-emerald'],
    'purple' => ['bg' => 'bg-stat-purple/10', 'border' => 'border-stat-purple', 'text' => 'text-stat-purple', 'bar' => 'bg-stat-purple'],
    'orange' => ['bg' => 'bg-stat-orange/10', 'border' => 'border-stat-orange', 'text' => 'text-stat-orange', 'bar' => 'bg-stat-orange'],
    default => ['bg' => 'bg-stat-blue/10', 'border' => 'border-stat-blue', 'text' => 'text-stat-blue', 'bar' => 'bg-stat-blue'],
};
$iconMap = [
    'task' => 'task',
    'send' => 'send',
    'warning' => 'warning',
    'tick-circle' => 'tick-circle',
    'task-square' => 'task-square',
    'group' => 'group',
];
$iconName = $iconMap[$icon] ?? 'task';
$barWidth = is_numeric($percent) ? $percent . '%' : $percent;
@endphp

<div {{ $attributes->class(['flex min-w-0 max-w-full flex-col gap-2.5 overflow-hidden rounded-xl border px-3 py-3 sm:gap-3 sm:px-5 sm:py-4', $styles['border'], $styles['bg']]) }}>
  <div class="flex min-w-0 items-center gap-2">
    @if ($iconSrc)
      <img src="{{ $iconSrc }}" alt="" class="size-5 shrink-0 sm:size-6" width="24" height="24">
    @else
      <x-icons.nav-icon :name="$iconName" class="size-5 sm:size-6" />
    @endif
    <p class="min-w-0 truncate text-base font-bold leading-[1.5] text-text-primary sm:text-xl" style="font-family: var(--font-display)">{{ $title }}</p>
  </div>
  <div class="flex min-w-0 items-end justify-between gap-2 sm:gap-4">
    <p class="min-w-0 flex-1 leading-none" style="font-family: var(--font-display)">
      <span data-metric-count class="text-[28px] font-semibold text-text-body sm:text-[40px]">{{ $count }}</span>
      <span class="text-xs text-text-muted sm:text-xl"> of <span data-metric-total>{{ $total }}</span> messages</span>
    </p>
    <span data-metric-percent class="shrink-0 text-lg font-medium tracking-tight sm:text-2xl {{ $styles['text'] }}" style="font-family: var(--font-display)">{{ $percent }}%</span>
  </div>
  <div class="h-2 w-full overflow-hidden rounded-full bg-border">
    <div data-metric-bar class="h-2 rounded-full {{ $styles['bar'] }}" style="width: {{ $barWidth }}"></div>
  </div>
  <div class="flex justify-end">
    @if ($detailsHref)
      <a data-metric-details href="{{ $detailsHref }}" class="fd-btn inline-flex items-center gap-1 px-2 text-sm tracking-[-0.3px] sm:px-4 sm:text-base {{ $detailsLinkColor }}">
        View Details
        @if ($iconSrc)
          <img src="{{ asset('images/campaigns/stats/arrow-right.svg') }}" alt="" class="size-3.5" width="14" height="14">
        @else
          <x-icons.nav-icon name="arrow-right" class="size-3.5" />
        @endif
      </a>
    @else
      <button type="button" class="fd-btn inline-flex items-center gap-1 px-2 text-sm tracking-[-0.3px] sm:px-4 sm:text-base {{ $detailsLinkColor }}">
        View Details
        @if ($iconSrc)
          <img src="{{ asset('images/campaigns/stats/arrow-right.svg') }}" alt="" class="size-3.5" width="14" height="14">
        @else
          <x-icons.nav-icon name="arrow-right" class="size-3.5" />
        @endif
      </button>
    @endif
  </div>
</div>
