@props([
    'name' => 'code',
    'label' => 'Authentication code',
    'digits' => 6,
    'error' => null,
    'old' => '',
])

@php
    $oldCode = preg_replace('/\D+/', '', (string) ($old ?: old($name, '')));
@endphp

<div class="flex w-full min-w-0 flex-col gap-3" {{ $attributes->only('class') }}>
    <x-form.label for="otp-1">{{ $label }}</x-form.label>
    <div class="grid w-full grid-cols-6 gap-1.5 sm:gap-3" data-otp-inputs>
        @for ($i = 1; $i <= $digits; $i++)
            <input
                id="otp-{{ $i }}"
                type="text"
                inputmode="numeric"
                autocomplete="{{ $i === 1 ? 'one-time-code' : 'off' }}"
                maxlength="1"
                placeholder="-"
                value="{{ substr($oldCode, $i - 1, 1) }}"
                aria-label="Digit {{ $i }}"
                class="min-w-0 w-full rounded-lg border border-border bg-elevated px-1 py-3 text-center text-base font-semibold leading-[1.4] text-text-primary placeholder:text-text-muted focus:border-green-500 focus:outline-none focus:ring-1 focus:ring-green-500 sm:rounded-xl sm:px-3.5 sm:py-3.5 sm:text-sm sm:font-medium"
                data-otp-digit
            >
        @endfor
    </div>
    <input type="hidden" name="{{ $name }}" id="{{ $name }}" value="{{ $oldCode }}" data-otp-hidden>
    @if ($error)
        <p class="text-sm font-medium text-red-500">{{ $error }}</p>
    @endif
</div>
