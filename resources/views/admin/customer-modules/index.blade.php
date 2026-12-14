@php
  $summary = $summary ?? ['total' => 0, 'visible_to_all' => 0, 'globally_off' => 0, 'limited' => 0];
  $open = (string) request('open', '');
  $grouped = [];
  foreach ($catalog as $key => $module) {
      $grouped[$module['group'] ?? 'core'][$key] = $module;
  }
  $customerNames = collect($customers)->keyBy('id');
@endphp

<x-admin.layout title="Customer modules - Admin" active="admin.customer-modules.index">
  <div class="flex flex-wrap items-start justify-between gap-3 p-4">
    <div class="max-w-3xl">
      <p class="text-xs font-semibold uppercase tracking-[0.16em] text-text-subtle">Customer settings</p>
      <h1 class="mt-1 text-2xl font-bold text-text-primary">Customer modules</h1>
      <p class="mt-2 text-sm leading-6 text-text-subtle">
        Control which modules customers can see. Every module starts visible to all customers.
        Turn a module off for everyone if it is broken, or keep it on and hide it only from selected active customers.
        Hidden modules disappear from the customer menu and direct links are blocked.
      </p>
    </div>
  </div>

  @if ($errors->any())
    <div class="mx-4 mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-600">{{ $errors->first() }}</div>
  @endif

  <div class="mx-4 mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
    <div class="rounded-2xl border border-border bg-elevated p-4">
      <p class="text-xs font-semibold uppercase tracking-wide text-text-subtle">Modules</p>
      <p class="mt-2 text-2xl font-bold">{{ $summary['total'] }}</p>
    </div>
    <div class="rounded-2xl border border-border bg-elevated p-4">
      <p class="text-xs font-semibold uppercase tracking-wide text-text-subtle">Visible to everyone</p>
      <p class="mt-2 text-2xl font-bold text-green-700">{{ $summary['visible_to_all'] }}</p>
    </div>
    <div class="rounded-2xl border border-border bg-elevated p-4">
      <p class="text-xs font-semibold uppercase tracking-wide text-text-subtle">Off for everyone</p>
      <p class="mt-2 text-2xl font-bold text-red-600">{{ $summary['globally_off'] }}</p>
    </div>
    <div class="rounded-2xl border border-border bg-elevated p-4">
      <p class="text-xs font-semibold uppercase tracking-wide text-text-subtle">Hidden from some customers</p>
      <p class="mt-2 text-2xl font-bold text-amber-700">{{ $summary['limited'] }}</p>
    </div>
  </div>

  <section class="mx-4 mb-4 rounded-[20px] border border-border bg-elevated p-4">
    <h2 class="text-base font-bold">Check one customer</h2>
    <p class="mt-1 text-sm text-text-subtle">See which modules an active customer can open right now.</p>
    <form method="GET" action="{{ route('admin.customer-modules.index') }}" class="mt-3 flex flex-col gap-3 sm:flex-row">
      <select name="customer" class="min-w-0 flex-1 rounded-lg border border-border px-3 py-2 text-sm">
        <option value="">Select a customer</option>
        @foreach ($customers as $customer)
          <option value="{{ $customer['id'] }}" @selected($previewId === $customer['id'])>
            {{ $customer['label'] }} · {{ $customer['id'] }}{{ $customer['status'] !== 'active' ? ' · '.$customer['status'] : '' }}
          </option>
        @endforeach
      </select>
      <button type="submit" class="rounded-lg bg-green-500 px-4 py-2 text-sm font-semibold text-primary-2">Show access</button>
    </form>

    @if ($preview)
      <div class="mt-4">
        <p class="text-sm font-semibold">{{ $preview['name'] }} <span class="font-normal text-text-subtle">({{ $preview['id'] }})</span></p>
        <div class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          @foreach ($preview['rows'] as $row)
            <div class="flex items-center justify-between rounded-xl border border-border px-3 py-2 text-sm">
              <span>{{ $row['label'] }}</span>
              @if ($row['visible'])
                <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">Visible</span>
              @elseif (! $row['enabled'])
                <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">Off for everyone</span>
              @else
                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Hidden for this customer</span>
              @endif
            </div>
          @endforeach
        </div>
      </div>
    @endif
  </section>

  <div class="mx-4 mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
    <input
      type="search"
      id="module-search"
      placeholder="Search modules"
      class="w-full rounded-lg border border-border px-3 py-2 text-sm lg:max-w-sm"
    >
    <div class="flex flex-wrap gap-2" id="module-filters">
      <button type="button" data-filter="all" class="rounded-full bg-green-500 px-3 py-1.5 text-xs font-semibold text-primary-2">All</button>
      <button type="button" data-filter="visible" class="rounded-full border border-border px-3 py-1.5 text-xs font-semibold">Visible to all</button>
      <button type="button" data-filter="off" class="rounded-full border border-border px-3 py-1.5 text-xs font-semibold">Off for everyone</button>
      <button type="button" data-filter="limited" class="rounded-full border border-border px-3 py-1.5 text-xs font-semibold">Hidden from some</button>
    </div>
  </div>

  <div class="mx-4 mb-10 space-y-6">
    @foreach ($groups as $groupKey => $groupLabel)
      @continue(empty($grouped[$groupKey]))
      <section data-module-group>
        <h2 class="mb-3 text-lg font-bold text-text-primary">{{ $groupLabel }}</h2>
        <div class="space-y-3">
          @foreach ($grouped[$groupKey] as $key => $module)
            @php
              $row = $state[$key];
              $status = ! $row['enabled'] ? 'off' : ($row['hidden_tenant_ids'] !== [] ? 'limited' : 'visible');
              $hiddenNames = collect($row['hidden_tenant_ids'])->map(function ($id) use ($customerNames) {
                  $found = $customerNames->get($id);
                  return $found ? $found['label'] : $id;
              });
            @endphp
            <details
              class="rounded-[20px] border border-border bg-elevated"
              data-module-card
              data-status="{{ $status }}"
              data-search="{{ strtolower($module['label'].' '.$module['description'].' '.$module['where'].' '.$key) }}"
              @if ($open === $key) open @endif
            >
              <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 px-4 py-4">
                <div class="min-w-0">
                  <div class="flex flex-wrap items-center gap-2">
                    <h3 class="text-base font-bold">{{ $module['label'] }}</h3>
                    @if ($status === 'visible')
                      <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">On · all customers</span>
                    @elseif ($status === 'off')
                      <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700">Off · all customers</span>
                    @else
                      <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">On · hidden from {{ count($row['hidden_tenant_ids']) }}</span>
                    @endif
                  </div>
                  <p class="mt-1 text-sm text-text-subtle">{{ $module['description'] }}</p>
                  <p class="mt-1 text-xs text-text-subtle">{{ $module['where'] }}</p>
                </div>
                <span class="text-xs font-semibold text-text-subtle">Configure</span>
              </summary>

              <div class="border-t border-border px-4 py-4">
                <form method="POST" action="{{ route('admin.customer-modules.update', $key) }}" class="space-y-4">
                  @csrf
                  @method('PUT')

                  <div class="grid gap-3 sm:grid-cols-2">
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-border p-3">
                      <input type="radio" name="enabled" value="1" class="mt-1" @checked($row['enabled'])>
                      <span>
                        <span class="block text-sm font-semibold">Show this module</span>
                        <span class="block text-xs text-text-subtle">Customers can use it, except anyone selected below.</span>
                      </span>
                    </label>
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-border p-3">
                      <input type="radio" name="enabled" value="0" class="mt-1" @checked(! $row['enabled'])>
                      <span>
                        <span class="block text-sm font-semibold">Turn off for everyone</span>
                        <span class="block text-xs text-text-subtle">Use this when the module is broken or not ready.</span>
                      </span>
                    </label>
                  </div>

                  <label class="flex flex-col gap-1.5 text-sm">
                    <span class="font-semibold">Internal note</span>
                    <input name="note" value="{{ $row['note'] }}" maxlength="500" placeholder="Why this module is limited, if needed" class="rounded-lg border border-border px-3 py-2">
                  </label>

                  <div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                      <div>
                        <p class="text-sm font-semibold">Hide from these active customers</p>
                        <p class="text-xs text-text-subtle">Leave everyone unchecked to keep the default: visible to all. Checked customers will not see this module.</p>
                      </div>
                      <p class="text-xs font-semibold text-text-subtle">{{ count($row['hidden_tenant_ids']) }} selected</p>
                    </div>

                    @if ($hiddenNames->isNotEmpty())
                      <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($hiddenNames as $name)
                          <span class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">{{ $name }}</span>
                        @endforeach
                      </div>
                    @endif

                    <input
                      type="search"
                      placeholder="Search active customers"
                      class="mt-3 w-full rounded-lg border border-border px-3 py-2 text-sm"
                      data-customer-search
                    >
                    <div class="mt-2 max-h-56 overflow-y-auto rounded-xl border border-border">
                      @forelse ($customers as $customer)
                        <label
                          class="flex items-center gap-3 border-b border-border px-3 py-2 text-sm last:border-b-0"
                          data-customer-row
                          data-search="{{ strtolower($customer['label'].' '.$customer['id'].' '.$customer['email']) }}"
                        >
                          <input
                            type="checkbox"
                            name="hidden_tenant_ids[]"
                            value="{{ $customer['id'] }}"
                            @checked(in_array($customer['id'], $row['hidden_tenant_ids'], true))
                          >
                          <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium">{{ $customer['label'] }}</span>
                            <span class="block truncate text-xs text-text-subtle">{{ $customer['id'] }}{{ $customer['email'] !== '' ? ' · '.$customer['email'] : '' }}{{ $customer['status'] !== 'active' ? ' · '.$customer['status'] : '' }}</span>
                          </span>
                        </label>
                      @empty
                        <p class="px-3 py-4 text-sm text-text-subtle">No active customers found.</p>
                      @endforelse
                    </div>
                  </div>

                  @if ($row['updated_at'])
                    <p class="text-xs text-text-subtle">Last saved {{ $row['updated_at'] }}{{ $row['updated_by'] ? ' by '.$row['updated_by'] : '' }}</p>
                  @else
                    <p class="text-xs text-text-subtle">Using the default. No custom setting has been saved yet.</p>
                  @endif

                  <div class="flex flex-wrap gap-2">
                    <button type="submit" class="rounded-lg bg-green-500 px-4 py-2 text-sm font-semibold text-primary-2">Save {{ $module['label'] }}</button>
                  </div>
                </form>

                <form method="POST" action="{{ route('admin.customer-modules.reset', $key) }}" class="mt-2">
                  @csrf
                  <button type="submit" class="rounded-lg border border-border px-4 py-2 text-sm font-semibold">Restore default</button>
                </form>
              </div>
            </details>
          @endforeach
        </div>
      </section>
    @endforeach
  </div>

  <script>
    (function () {
      var search = document.getElementById('module-search');
      var filters = document.getElementById('module-filters');
      var activeFilter = 'all';

      function applyFilters() {
        var needle = (search && search.value ? search.value : '').toLowerCase().trim();
        document.querySelectorAll('[data-module-card]').forEach(function (card) {
          var hay = card.getAttribute('data-search') || '';
          var status = card.getAttribute('data-status') || '';
          var matchesSearch = needle === '' || hay.indexOf(needle) !== -1;
          var matchesFilter = activeFilter === 'all' || status === activeFilter;
          card.classList.toggle('hidden', !(matchesSearch && matchesFilter));
        });
        document.querySelectorAll('[data-module-group]').forEach(function (group) {
          var visible = Array.prototype.some.call(group.querySelectorAll('[data-module-card]'), function (card) {
            return !card.classList.contains('hidden');
          });
          group.classList.toggle('hidden', !visible);
        });
      }

      if (search) {
        search.addEventListener('input', applyFilters);
      }

      if (filters) {
        filters.addEventListener('click', function (event) {
          var button = event.target.closest('[data-filter]');
          if (!button) return;
          activeFilter = button.getAttribute('data-filter') || 'all';
          filters.querySelectorAll('[data-filter]').forEach(function (item) {
            item.className = 'rounded-full border border-border px-3 py-1.5 text-xs font-semibold';
          });
          button.className = 'rounded-full bg-green-500 px-3 py-1.5 text-xs font-semibold text-primary-2';
          applyFilters();
        });
      }

      document.querySelectorAll('[data-customer-search]').forEach(function (input) {
        input.addEventListener('input', function () {
          var needle = input.value.toLowerCase().trim();
          var box = input.parentElement;
          if (!box) return;
          box.querySelectorAll('[data-customer-row]').forEach(function (row) {
            var hay = row.getAttribute('data-search') || '';
            row.classList.toggle('hidden', needle !== '' && hay.indexOf(needle) === -1);
          });
        });
      });
    })();
  </script>
</x-admin.layout>
