<x-admin.layout title="Engagement - {{ $tenant->company_name ?: $tenant->name }}" active="admin.customer-engagement.index">
  @php
    $segment = (string) ($row['segment'] ?? '');
    $segmentLabel = $segmentLabels[$segment] ?? str_replace('_', ' ', $segment);
  @endphp

  <div class="flex flex-wrap items-start justify-between gap-3 p-4">
    <div>
      <a href="{{ route('admin.customer-engagement.index') }}" class="text-xs font-semibold text-green-600 hover:underline">← Customer Engagement</a>
      <h1 class="mt-1 text-2xl font-bold text-text-primary">{{ $tenant->company_name ?: $tenant->name }}</h1>
      <p class="text-sm text-text-subtle">{{ $tenant->id }}</p>
    </div>
    <div class="flex flex-wrap gap-2">
      <a href="{{ route('admin.customers.show', $tenant) }}" class="rounded-lg border border-border px-3 py-2 text-xs font-semibold hover:bg-surface">Customer profile</a>
      <form method="POST" action="{{ route('admin.customers.login-as', $tenant) }}">
        @csrf
        <button class="rounded-lg bg-green-500 px-3 py-2 text-xs font-semibold text-white">Login as</button>
      </form>
    </div>
  </div>

  <section class="grid gap-4 p-4 pt-0 xl:grid-cols-3">
    <div class="rounded-[20px] border border-border bg-elevated p-5 xl:col-span-2">
      <h2 class="text-lg font-bold">Usage snapshot</h2>
      <dl class="mt-4 grid gap-3 sm:grid-cols-2 text-sm">
        <div>
          <dt class="text-xs uppercase text-text-subtle">Segment</dt>
          <dd class="mt-1 font-semibold capitalize">{{ $segmentLabel }}</dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Status</dt>
          <dd class="mt-1"><x-admin.status-badge :status="$tenant->status" /></dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Connected lines</dt>
          <dd class="font-semibold">{{ (int) ($row['connected_lines'] ?? 0) }}</dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Quiet days</dt>
          <dd class="font-semibold">{{ $row['days_quiet'] === null ? '-' : $row['days_quiet'] }}</dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Last outbound</dt>
          <dd class="font-semibold">
            @if (! empty($row['last_outbound_at']))
              {{ format_ist($row['last_outbound_at'], 'd M Y H:i') }}
            @else
              Never sent
            @endif
          </dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Owner email</dt>
          <dd class="font-semibold">{{ $row['email'] ?: ($tenant->email ?: '-') }}</dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Last engagement email</dt>
          <dd class="font-semibold">
            @if (! empty($row['last_sent_at']))
              {{ format_ist($row['last_sent_at'], 'd M Y H:i') }}
              <span class="text-xs font-normal text-text-subtle">({{ (int) ($row['send_count'] ?? 0) }} total)</span>
            @else
              Never
            @endif
          </dd>
        </div>
        <div>
          <dt class="text-xs uppercase text-text-subtle">Email due?</dt>
          <dd class="font-semibold {{ ! empty($row['email_due']) ? 'text-green-700' : 'text-text-subtle' }}">
            {{ ! empty($row['email_due']) ? 'Yes' : 'No' }}
          </dd>
        </div>
      </dl>

      <div class="mt-5 rounded-xl border border-border bg-surface p-4">
        <h3 class="text-sm font-bold text-text-primary">Send engagement email</h3>
        <p class="mt-1 text-xs text-text-subtle">
          Uses the same template as the daily automation. CTA:
          <a href="{{ $schedule_url }}" class="font-semibold text-green-700 hover:underline" target="_blank" rel="noopener">{{ $schedule_url }}</a>
        </p>
        <div class="mt-3 flex flex-wrap gap-2">
          <form method="POST" action="{{ route('admin.customer-engagement.email', $tenant) }}">
            @csrf
            <input type="hidden" name="force" value="1">
            <button
              type="submit"
              class="rounded-lg border border-green-600 bg-green-500 px-3 py-2 text-xs font-semibold text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
              @disabled(blank($row['email'] ?? null) && blank($tenant->email))
            >
              Send email now
            </button>
          </form>
        </div>
        @if (blank($row['email'] ?? null) && blank($tenant->email))
          <p class="mt-2 text-xs text-amber-700">No owner/customer email on file.</p>
        @endif
        @if (in_array($segment, ['not_connected', 'active', 'waiting', 'expired'], true))
          <p class="mt-2 text-xs text-amber-700">
            Current segment is “{{ $segmentLabel }}” — force send may still be blocked by eligibility rules.
          </p>
        @endif
      </div>
    </div>

    <div class="rounded-[20px] border border-border bg-elevated p-5">
      <h2 class="text-lg font-bold">Add follow-up note</h2>
      <form method="POST" action="{{ route('admin.customer-engagement.notes.store', $tenant) }}" class="mt-4 flex flex-col gap-3">
        @csrf
        <select name="action_type" class="rounded-lg border border-border px-3 py-2 text-sm">
          <option value="engagement_note">Note</option>
          <option value="called">Called</option>
          <option value="emailed">Emailed</option>
          <option value="scheduled_call">Call scheduled</option>
          <option value="resolved">Resolved / using again</option>
        </select>
        <textarea name="note" rows="4" required maxlength="2000" class="rounded-lg border border-border px-3 py-2 text-sm" placeholder="Outreach notes…"></textarea>
        <button class="rounded-lg bg-green-500 px-3 py-2 text-xs font-semibold text-white">Save note</button>
      </form>
    </div>
  </section>

  <section class="p-4 pt-0">
    <div class="rounded-[20px] border border-border bg-elevated p-5">
      <h2 class="text-lg font-bold">Engagement notes</h2>
      <div class="mt-4 divide-y divide-border">
        @forelse ($notes as $note)
          <div class="py-3">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-text-subtle">
              <span>{{ $note['admin_name'] ?? 'Admin' }} · {{ $note['action_type'] ?? 'note' }}</span>
              <span>{{ isset($note['created_at']) ? \Illuminate\Support\Carbon::parse($note['created_at'])->diffForHumans() : '' }}</span>
            </div>
            <p class="mt-1 text-sm text-text-primary">{{ $note['note'] ?? '' }}</p>
          </div>
        @empty
          <p class="py-4 text-sm text-text-subtle">No notes yet.</p>
        @endforelse
      </div>
    </div>
  </section>
</x-admin.layout>
