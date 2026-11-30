@props([
    'walletBalance' => 0,
    'subscription' => [],
    'rechargeHref' => null,
])

@php
  $addCreditsHref = $rechargeHref ?? request()->fullUrlWithQuery(['modal' => 'recharge']);
  $planName = $subscription['planName'] ?? null;
  $expiresAt = $subscription['expiresAt'] ?? null;
  $daysRemaining = $subscription['daysRemaining'] ?? null;
  $validityPercent = (int) ($subscription['validityPercent'] ?? 0);
  $hasPlan = (bool) ($subscription['hasPlan'] ?? filled($planName));
  $hasSubscription = (bool) ($subscription['hasSubscription'] ?? false);
  $hasValidity = $expiresAt !== null || $daysRemaining !== null;
  // Legacy newdashboard: danger styling when ≤ 60 days remaining.
  $validityUrgent = $daysRemaining !== null && $daysRemaining <= 60;
  $walletLowThreshold = 2000;
  $walletLow = (float) $walletBalance < $walletLowThreshold;
@endphp

<section class="grid gap-3 px-3 pb-3 pt-0 sm:gap-4 sm:p-4 sm:pt-0 lg:grid-cols-[minmax(0,1fr)_minmax(280px,400px)]">
  <div class="flex min-w-0 flex-col gap-3 rounded-lg border border-[0.5px] border-border-light bg-elevated p-3 sm:gap-4 sm:p-4">
    <div class="flex flex-wrap items-center gap-2 sm:gap-4">
      <p class="text-sm font-bold leading-[1.5] sm:text-base {{ $validityUrgent ? 'text-danger-red' : 'text-text-primary' }}" style="font-family: var(--font-display)">Account Validity</p>
      @if ($daysRemaining !== null)
        <span class="rounded px-2 py-1.5 text-xs font-semibold {{ $validityUrgent ? 'bg-red-50 text-danger-red' : 'bg-green-50 text-green-500' }}" style="font-family: var(--font-display)">{{ $daysRemaining }} days remaining</span>
      @elseif ($hasPlan || $hasSubscription)
        <span class="rounded bg-green-50 px-2 py-1.5 text-xs font-semibold text-green-500" style="font-family: var(--font-display)">Active</span>
      @else
        <span class="rounded bg-stat-orange/15 px-2 py-1.5 text-xs font-semibold text-text-body" style="font-family: var(--font-display)">No active subscription</span>
      @endif
    </div>
    <div class="h-2.5 overflow-hidden rounded-full bg-blue-50">
      <div class="h-full rounded-full {{ $validityUrgent ? 'bg-danger-red' : 'bg-auth-gradient' }}" style="width: {{ max($hasValidity || $hasPlan || $hasSubscription ? 8 : 0, $validityPercent) }}%"></div>
    </div>
    <div class="grid gap-3 sm:grid-cols-2">
      <div class="flex items-center gap-2.5 rounded border border-border-light bg-elevated p-2">
        <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-green-50">
          <img src="{{ asset('images/icons/tick-circle.svg') }}" alt="" class="size-4" width="16" height="16">
        </div>
        <p class="fd-label min-w-0 flex-1 text-sm leading-snug text-primary-2">
          @if ($planName)
            You are subscribed to {{ $planName }} plan
          @elseif ($hasSubscription)
            Subscription is active
          @else
            No subscription plan selected
          @endif
        </p>
      </div>
      <div class="flex items-center gap-2.5 rounded border border-border-light bg-elevated p-2">
        <div class="flex size-8 shrink-0 items-center justify-center rounded-full {{ $validityUrgent ? 'bg-red-50' : 'bg-blue-50' }}">
          <img src="{{ asset('images/icons/clipboard-text.svg') }}" alt="" class="size-4" width="16" height="16">
        </div>
        <p class="fd-label min-w-0 flex-1 text-sm leading-snug {{ $validityUrgent ? 'text-danger-red' : 'text-primary-2' }}">
          @if ($expiresAt)
            Expires on {{ $expiresAt->format('F d, Y') }}
          @elseif ($hasPlan || $hasSubscription)
            Expiry date not set - ask admin to extend validity
          @else
            No subscription expiry on file
          @endif
        </p>
      </div>
    </div>
    <a href="{{ route('profile.subscription') }}" class="fd-btn inline-flex items-center gap-3 text-sm font-semibold text-text-primary">
      Manage
      <x-icons.nav-icon name="arrow-right" class="size-4" />
    </a>
  </div>

  <div class="flex min-w-0 flex-col gap-3 rounded-lg border border-[0.5px] border-border-light bg-elevated p-3 sm:gap-4 sm:p-4">
    <div class="flex items-start gap-3">
      <div class="min-w-0 flex-1">
        <p class="text-xl font-bold leading-[1.4] sm:text-2xl {{ $walletLow ? 'text-danger-red' : 'text-text-primary' }}" style="font-family: var(--font-display)">₹ {{ number_format($walletBalance, 2) }}</p>
        <p class="mt-1.5 text-sm leading-[1.4] sm:mt-2 {{ $walletLow ? 'text-danger-red' : 'text-text-primary opacity-70' }}" style="font-family: var(--font-display)">
          Wallet Balance
          @if ($walletLow)
            <span class="opacity-80"> · Low</span>
          @endif
        </p>
      </div>
      <img src="{{ asset('images/icons/wallet.svg') }}" alt="" class="size-12 shrink-0 rounded-full p-2.5 sm:size-[62px] sm:p-3 {{ $walletLow ? 'bg-red-50' : 'bg-green-50' }}" width="62" height="62">
    </div>
    <div class="grid grid-cols-2 gap-2 sm:gap-4">
      <x-ui.link-button href="{{ route('dashboard.wallet') }}" variant="outline" size="toolbar" class="w-full justify-center gap-1.5 px-2 py-2.5 text-xs sm:gap-3 sm:px-4 sm:py-3 sm:text-sm">
        <x-icons.nav-icon name="refresh-2" class="size-4 shrink-0" />
        <span class="truncate">Wallet History</span>
      </x-ui.link-button>
      <x-ui.link-button
        href="{{ $addCreditsHref }}"
        variant="primary"
        size="toolbar"
        class="w-full justify-center gap-1.5 px-2 py-2.5 text-xs sm:gap-3 sm:px-4 sm:py-3 sm:text-sm"
      >
        <x-icons.nav-icon name="refresh-2" class="size-4 shrink-0 brightness-0 invert" />
        <span class="truncate">Add Credits</span>
      </x-ui.link-button>
    </div>
  </div>
</section>
