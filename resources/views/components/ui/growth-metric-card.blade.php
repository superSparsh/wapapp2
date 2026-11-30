@props(['label', 'value', 'badge', 'up' => true, 'icon' => 'graph', 'danger' => false])

<div @class([
  'flex flex-col gap-3 rounded-xl border bg-elevated p-3 sm:gap-5 sm:p-5',
  'border-danger/50' => $danger,
  'border-border' => ! $danger,
])>
  <div @class([
    'flex size-10 items-center justify-center rounded-xl p-2.5 sm:size-12 sm:p-3',
    'bg-green-50' => ! $danger,
    'bg-danger/10' => $danger,
  ])>
    <x-icons.nav-icon :name="$icon" class="size-5 sm:size-6" />
  </div>
  <div class="flex items-end justify-between gap-3 sm:gap-5">
    <div class="min-w-0">
      <p class="truncate text-sm font-medium leading-[1.4] text-text-primary sm:text-base" style="font-family: var(--font-display)">{{ $label }}</p>
      <p class="mt-1.5 text-xl font-bold leading-tight text-text-primary sm:mt-2 sm:text-2xl sm:leading-[38px]" style="font-family: var(--font-display)">{{ $value }}</p>
    </div>
    @if ($badge !== '' && $badge !== null)
      <span @class([
        'inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium sm:px-2.5 sm:text-sm',
        'bg-green-50 text-green-700' => $up,
        'bg-danger/10 text-danger' => ! $up,
      ]) style="font-family: var(--font-display)">
        @if ($up)
          <img src="{{ asset('images/charts/arrow-up.svg') }}" alt="" class="size-3" width="12" height="12">
        @else
          <img src="{{ asset('images/charts/arrow-down.svg') }}" alt="" class="size-3" width="12" height="12">
        @endif
        {{ $badge }}
      </span>
    @endif
  </div>
</div>
