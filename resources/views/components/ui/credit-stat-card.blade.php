@props([
  'label',
  'value',
  'icon' => 'chart',
])

@php
  $iconSrc = match ($icon) {
    'send' => asset('images/icons/send.svg'),
    'megaphone' => asset('images/icons/device-message.svg'),
    'wrench' => asset('images/icons/task-square.svg'),
    'headset' => asset('images/icons/microphone.svg'),
    'chart' => asset('images/icons/data.svg'),
    default => asset('images/icons/data.svg'),
  };
  $hasInfo = isset($info) && ! $info->isEmpty();
@endphp

<div {{ $attributes->class(['relative flex items-center gap-2.5 overflow-visible rounded-lg border border-[0.5px] border-border-light bg-elevated p-3 sm:gap-3 sm:p-4']) }}>
  <div class="min-w-0 flex-1 overflow-visible">
    <div class="flex min-w-0 items-center gap-1.5">
      <p class="truncate text-xs leading-[1.4] text-text-primary opacity-70 sm:text-sm" style="font-family: var(--font-display)" title="{{ $label }}">{{ $label }}</p>
      @if ($hasInfo)
        <div
          data-credit-info-trigger
          class="group relative z-20 inline-flex size-5 shrink-0 cursor-help items-center justify-center rounded-full text-text-muted transition-colors hover:bg-green-50 hover:text-green-600"
          aria-label="{{ $label }} info"
          tabindex="0"
        >
          <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd" />
          </svg>

          <div
            data-credit-info-panel
            class="pointer-events-none invisible absolute bottom-[calc(100%+10px)] left-1/2 z-[90] w-[min(20rem,calc(100vw-1.5rem))] -translate-x-1/2 rounded-xl border border-border bg-elevated p-3 text-left opacity-0 shadow-lg transition-opacity group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100"
            role="tooltip"
          >
            <div data-credit-info-body class="space-y-2 text-xs leading-relaxed text-text-body">
              {{ $info }}
            </div>
          </div>
        </div>
      @endif
    </div>
    <p data-credit-value class="mt-1.5 text-xl font-bold leading-[1.4] text-text-primary sm:mt-2 sm:text-2xl" style="font-family: var(--font-display)">{{ $value }}</p>
  </div>
  <div class="flex size-12 shrink-0 items-center justify-center rounded-full bg-green-50 sm:size-[62px]">
    <img src="{{ $iconSrc }}" alt="" class="size-5 opacity-80 sm:size-7" width="28" height="28">
  </div>
</div>
