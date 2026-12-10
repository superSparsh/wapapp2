<x-admin.layout title="Customer Engagement - Admin" active="admin.customer-engagement.index">
  <div class="flex flex-wrap items-start justify-between gap-3 p-4">
    <div>
      <h1 class="text-2xl font-bold text-text-primary">Customer Engagement</h1>
      <p class="text-sm text-text-subtle opacity-70">
        Connected customers who are underusing WapApp — email check-ins until usage resumes.
      </p>
    </div>
    <a href="{{ route('admin.customer-engagement.export', request()->query()) }}" class="rounded-lg border border-border px-3 py-2 text-xs font-semibold hover:bg-surface">Export CSV</a>
  </div>

  @php
    $activeSegment = (string) ($filters['segment'] ?? 'due');
    $kpiCards = [
      ['key' => 'due', 'label' => 'Due for email', 'value' => $kpi['due']],
      ['key' => 'never_sent', 'label' => 'Never sent', 'value' => $kpi['never_sent']],
      ['key' => 'quiet', 'label' => 'Quiet 15–29d', 'value' => $kpi['quiet']],
      ['key' => 'inactive', 'label' => 'Inactive 30d+', 'value' => $kpi['inactive']],
      ['key' => 'active', 'label' => 'Active', 'value' => $kpi['active']],
      ['key' => 'waiting', 'label' => 'Waiting (new)', 'value' => $kpi['waiting']],
      ['key' => 'not_connected', 'label' => 'Not connected', 'value' => $kpi['not_connected']],
      ['key' => 'all', 'label' => 'Total scanned', 'value' => $kpi['total']],
    ];
    $kpiQueryBase = request()->except(['page', 'segment']);
    $segmentLabels = $segmentLabels ?? [];
  @endphp

  <section class="grid gap-3 p-4 pt-0 sm:grid-cols-2 xl:grid-cols-4">
    @foreach ($kpiCards as $card)
      @php $isActive = $activeSegment === $card['key']; @endphp
      <a
        href="{{ route('admin.customer-engagement.index', array_merge($kpiQueryBase, ['segment' => $card['key']])) }}"
        class="rounded-[20px] border p-4 transition-colors hover:border-green-500 hover:bg-surface focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-500 {{ $isActive ? 'border-green-500 bg-green-50 ring-1 ring-green-500' : 'border-border bg-elevated' }}"
        aria-current="{{ $isActive ? 'true' : 'false' }}"
      >
        <p class="text-xs font-medium uppercase tracking-wide text-text-subtle">{{ $card['label'] }}</p>
        <p class="mt-1 text-2xl font-bold text-text-primary">{{ $card['value'] }}</p>
        <p class="mt-1 text-[11px] font-medium {{ $isActive ? 'text-green-700' : 'text-text-subtle' }}">
          {{ $isActive ? 'Showing below' : 'Click to filter table' }}
        </p>
      </a>
    @endforeach
  </section>

  <x-admin.filter-bar
    :action="route('admin.customer-engagement.index')"
    :search="$filters['q'] ?? ''"
    search-placeholder="Search customer, email, or ID"
    :show-dates="false"
    :sort="$filters['sort'] ?? 'days_quiet'"
    :direction="$filters['direction'] ?? 'desc'"
    :sort-options="$sortOptions"
  >
    <x-slot:filters>
      <label class="flex min-w-[150px] flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Segment</span>
        <select name="segment" class="rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary" data-listing-filter>
          @foreach ($segmentLabels as $value => $label)
            <option value="{{ $value }}" @selected(($filters['segment'] ?? 'due') === $value)>{{ $label }}</option>
          @endforeach
        </select>
      </label>
      <label class="flex min-w-[140px] flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Connected</span>
        <select name="connected" class="rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary" data-listing-filter>
          <option value="">Any</option>
          <option value="yes" @selected(($filters['connected'] ?? '') === 'yes')>Connected</option>
          <option value="no" @selected(($filters['connected'] ?? '') === 'no')>Not connected</option>
        </select>
      </label>
      <label class="flex min-w-[150px] flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Email status</span>
        <select name="notified" class="rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary" data-listing-filter>
          <option value="">Any</option>
          <option value="due" @selected(($filters['notified'] ?? '') === 'due')>Due now</option>
          <option value="never" @selected(($filters['notified'] ?? '') === 'never')>Never emailed</option>
          <option value="recent" @selected(($filters['notified'] ?? '') === 'recent')>Emailed recently</option>
        </select>
      </label>
      <label class="flex min-w-[140px] flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Status</span>
        <select name="status" class="rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary" data-listing-filter>
          <option value="">Any status</option>
          @foreach (['active', 'suspended', 'pending'] as $status)
            <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>
          @endforeach
        </select>
      </label>
      <label class="flex min-w-[110px] flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Quiet ≥ days</span>
        <input type="number" min="0" name="days_min" value="{{ $filters['days_min'] ?? '' }}" placeholder="e.g. 15" class="rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary">
      </label>
      <label class="flex min-w-[110px] flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Quiet ≤ days</span>
        <input type="number" min="0" name="days_max" value="{{ $filters['days_max'] ?? '' }}" placeholder="e.g. 60" class="rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary">
      </label>
    </x-slot:filters>
  </x-admin.filter-bar>

  <div class="p-4 pt-0">
    <x-ui.data-table
      :headers="['Customer', 'Segment', 'Quiet days', 'Last outbound', 'Last emailed', 'Status', 'Actions']"
      :paginator="$items"
    >
      @forelse ($items as $row)
        @php
          $segment = (string) ($row['segment'] ?? '');
          $segmentBadge = match ($segment) {
            'never_sent' => 'bg-amber-50 text-amber-800 border-amber-200',
            'quiet' => 'bg-orange-50 text-orange-800 border-orange-200',
            'inactive' => 'bg-red-50 text-red-700 border-red-200',
            'active' => 'bg-green-50 text-green-700 border-green-200',
            'waiting' => 'bg-sky-50 text-sky-800 border-sky-200',
            'not_connected' => 'bg-zinc-50 text-zinc-600 border-zinc-200',
            'expired' => 'bg-rose-50 text-rose-700 border-rose-200',
            default => 'bg-surface text-text-subtle border-border',
          };
        @endphp
        <tr class="bg-elevated">
          <td class="fd-table-cell p-2 align-middle">
            <div class="fd-table-name">{{ $row['name'] }}</div>
            <div class="text-xs text-text-subtle">{{ $row['email'] ?: $row['id'] }}</div>
            @if (! empty($row['email_due']))
              <div class="mt-1 text-[11px] font-semibold text-green-700">Due for email</div>
            @elseif (! empty($row['recently_notified']))
              <div class="mt-1 text-[11px] font-medium text-text-subtle">Recently emailed</div>
            @endif
          </td>
          <td class="fd-table-cell p-2 align-middle">
            <span class="inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $segmentBadge }}">
              {{ str_replace('_', ' ', $segment) }}
            </span>
            <div class="mt-1 text-[11px] text-text-subtle">
              {{ $row['connected'] ? ($row['connected_lines'].' connected line(s)') : 'Not connected' }}
            </div>
          </td>
          <td class="fd-table-cell p-2 align-middle text-sm">
            {{ $row['days_quiet'] === null ? '-' : $row['days_quiet'] }}
          </td>
          <td class="fd-table-cell p-2 align-middle text-sm">
            @if (! empty($row['last_outbound_at']))
              {{ format_ist($row['last_outbound_at'], 'd M Y') }}
            @else
              Never
            @endif
          </td>
          <td class="fd-table-cell p-2 align-middle text-sm">
            @if (! empty($row['last_sent_at']))
              {{ format_ist($row['last_sent_at'], 'd M Y') }}
              <div class="text-[11px] text-text-subtle">{{ (int) ($row['send_count'] ?? 0) }} sent</div>
            @else
              —
            @endif
          </td>
          <td class="fd-table-cell p-2 align-middle"><x-admin.status-badge :status="$row['status']" /></td>
          <td class="w-[220px] p-2 align-middle">
            <div class="flex flex-wrap items-center gap-1.5">
              <x-ui.table-actions
                :actions="['eye']"
                :links="['eye' => route('admin.customer-engagement.show', $row['id'])]"
              />
              <form method="POST" action="{{ route('admin.customer-engagement.email', $row['id']) }}">
                @csrf
                <input type="hidden" name="force" value="1">
                <button
                  type="submit"
                  class="rounded-md border border-border px-2 py-1 text-[11px] font-semibold hover:bg-surface disabled:cursor-not-allowed disabled:opacity-40"
                  title="Send engagement email"
                  @disabled(empty($row['email']) || in_array($segment, ['not_connected', 'active', 'waiting', 'expired'], true))
                >
                  Email
                </button>
              </form>
            </div>
          </td>
        </tr>
      @empty
        <tr><td colspan="7" class="p-6 text-center text-sm text-text-subtle">No customers match these filters.</td></tr>
      @endforelse
    </x-ui.data-table>
  </div>
</x-admin.layout>
