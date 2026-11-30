{{-- Compact brand mark for 2FA challenge / setup cards --}}
@php
    $lightSrc = asset('images/tittu-logo.jpeg');
    $darkSrc = asset('images/auth/logo-green.png');
@endphp

<span {{ $attributes->class('mx-auto flex h-auto w-full max-w-[220px] shrink-0 items-center justify-center overflow-hidden rounded-2xl sm:max-w-[250px]') }}>
    <img
        src="{{ $lightSrc }}"
        alt="WapApp"
        class="h-auto w-full object-contain dark:hidden"
        width="250"
        height="171"
    >
    <img
        src="{{ $darkSrc }}"
        alt="WapApp"
        class="hidden h-auto w-full object-contain dark:block"
        width="250"
        height="171"
    >
</span>
