<x-layouts.app title="Module unavailable - WapApp">
  <div class="mx-auto flex max-w-xl flex-col items-start gap-3 p-6">
    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-text-subtle">Temporarily unavailable</p>
    <h1 class="text-2xl font-bold text-text-primary">{{ $moduleLabel }} is not available</h1>
    <p class="text-sm leading-6 text-text-subtle">
      This module is turned off for your account right now. You can keep using the rest of WapApp, and this page will return when the module is available again.
    </p>
    @php
      $moduleAccess = app(\App\Domains\Admin\Services\CustomerModuleAccessService::class);
      $homeRoute = $moduleAccess->visibleForTenant('dashboard', $moduleAccess->currentTenantId())
          ? route('dashboard')
          : route('profile.index');
    @endphp
    <a href="{{ $homeRoute }}" class="mt-2 rounded-lg bg-green-500 px-4 py-2.5 text-sm font-semibold text-primary-2">
      Go back
    </a>
  </div>
</x-layouts.app>
