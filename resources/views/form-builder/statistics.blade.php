<x-layouts.app title="{{ $form->name }} Statistics - WapApp" active="form-builder.index">
  <div class="flex flex-col bg-surface">
    <div class="flex flex-col gap-4 p-4">
      <div class="flex flex-col gap-1">
        <div class="flex flex-wrap items-center gap-3">
          <a href="{{ route('form-builder.index') }}" class="text-sm font-medium text-green-500 hover:underline">&larr; Back to forms</a>
        </div>
        <h1 class="fd-page-title text-2xl">{{ $form->name }}</h1>
        <p class="fd-page-note">
          Form statistics
          @if ($form->mailList)
            · List: {{ $form->mailList->name }}
          @endif
          @if ($form->template)
            · Template: {{ $form->template->name }}
          @endif
        </p>
      </div>

      <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <h2 class="text-lg font-bold leading-[1.5] text-text-primary sm:text-xl">Statistics</h2>
        <div class="flex w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto" data-action-bar>
          <a
            href="{{ route('form-builder.statistics', $form) }}"
            class="fd-btn inline-flex items-center justify-center gap-2 rounded border border-border-light bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:gap-3 sm:px-4 sm:py-3 sm:text-sm"
          >
            <img src="{{ asset('images/form-builder/refresh.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
            <span class="truncate">Refresh</span>
          </a>
          <a
            href="{{ $form->publicUrl() }}"
            target="_blank"
            class="fd-btn inline-flex items-center justify-center gap-2 rounded border border-border-light bg-elevated px-3 py-2.5 text-xs font-semibold text-text-body transition-colors hover:bg-surface sm:px-4 sm:py-3 sm:text-sm"
          >
            <span class="truncate">Open public form</span>
          </a>
          <a
            href="{{ route('form-builder.edit', $form) }}"
            class="fd-btn inline-flex items-center justify-center gap-2 rounded bg-green-500 px-3 py-2.5 text-xs font-semibold text-primary-2 transition-colors hover:opacity-90 sm:px-4 sm:py-3 sm:text-sm"
          >
            <span class="truncate">Edit form</span>
          </a>
        </div>
      </div>
    </div>

    <section class="bg-surface p-4 pt-0">
      <div class="rounded-lg bg-elevated p-3">
        <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          @php
            $total = max(0, (int) ($stats['total'] ?? 0));
            $detailRoute = fn (?string $status = null) => route('form-builder.statistics.detail', array_filter([
                'form' => $form,
                'status' => $status,
            ]));
            $cards = [
              ['title' => 'Total Submissions', 'count' => $total, 'percent' => $total > 0 ? '100' : '0', 'color' => 'blue', 'icon' => 'task', 'status' => null],
              ['title' => 'Messages Sent', 'count' => (int) ($stats['sent'] ?? 0), 'percent' => $percent['sent'], 'color' => 'green', 'icon' => 'send', 'status' => 'sent'],
              ['title' => 'Delivered', 'count' => (int) ($stats['delivered'] ?? 0), 'percent' => $percent['delivered'], 'color' => 'emerald', 'icon' => 'send', 'status' => 'delivered'],
              ['title' => 'Read', 'count' => (int) ($stats['read'] ?? 0), 'percent' => $percent['read'], 'color' => 'purple', 'icon' => 'tick-circle', 'status' => 'read'],
              ['title' => 'Failed', 'count' => (int) ($stats['failed'] ?? 0), 'percent' => $percent['failed'], 'color' => 'red', 'icon' => 'warning', 'status' => 'failed'],
            ];
          @endphp

          @foreach ($cards as $card)
            <x-ui.campaign-metric-card
              :title="$card['title']"
              :count="number_format($card['count'])"
              :total="number_format($total)"
              :percent="$card['percent']"
              :color="$card['color']"
              :icon="$card['icon']"
              :details-href="$detailRoute($card['status'])"
              :details-link-color="$card['color'] === 'red' ? 'text-[#71b56d]' : 'text-green-500'"
            />
          @endforeach
        </div>
      </div>
    </section>

    <section class="bg-surface p-4 pt-0">
      <div class="rounded-lg bg-elevated p-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-lg font-bold text-text-primary">Recent submissions</h3>
          <a
            href="{{ route('form-builder.statistics.detail', $form) }}"
            class="text-sm font-semibold text-green-500 hover:underline"
          >
            View all details
          </a>
        </div>
        @if ($recentSubmissions->isEmpty())
          <p class="py-8 text-center text-sm text-text-muted">No submissions yet. Share the public form link to start collecting leads.</p>
        @else
          <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-left text-sm">
              <thead>
                <tr class="border-b border-border text-xs font-semibold uppercase tracking-wide text-text-muted">
                  <th class="px-3 py-2">Phone</th>
                  <th class="px-3 py-2">Status</th>
                  <th class="px-3 py-2">Failure reason</th>
                  <th class="px-3 py-2">Submitted</th>
                  <th class="px-3 py-2">Sent</th>
                  <th class="px-3 py-2">Delivered</th>
                  <th class="px-3 py-2">Read</th>
                </tr>
              </thead>
              <tbody>
                @foreach ($recentSubmissions as $submission)
                  @php
                    $status = $submission->displayStatus();
                    $statusClass = match ($status) {
                      'sent' => 'bg-green-50 text-green-700',
                      'delivered' => 'bg-teal-50 text-teal-700',
                      'read' => 'bg-blue-50 text-blue-700',
                      'failed' => 'bg-red-50 text-red-600',
                      default => 'bg-muted-surface text-text-muted',
                    };
                    $failedReason = trim((string) ($submission->failed_reason ?? ''));
                  @endphp
                  <tr class="border-b border-border/60">
                    <td class="px-3 py-2.5 font-medium text-text-body">{{ $submission->phone ?: '-' }}</td>
                    <td class="px-3 py-2.5">
                      <span class="inline-flex rounded px-2 py-1 text-[10px] font-medium {{ $statusClass }}">{{ ucfirst($status) }}</span>
                    </td>
                    <td class="px-3 py-2.5 text-text-muted">
                      @if ($status === 'failed' && $failedReason !== '')
                        <span class="block max-w-[280px] whitespace-normal break-words text-red-600" title="{{ $failedReason }}">{{ $failedReason }}</span>
                      @else
                        -
                      @endif
                    </td>
                    <td class="px-3 py-2.5 text-text-muted">{{ $submission->created_at?->format('d M Y h:i A') ?? '-' }}</td>
                    <td class="px-3 py-2.5 text-text-muted">{{ $submission->sent_at?->format('d M Y h:i A') ?? '-' }}</td>
                    <td class="px-3 py-2.5 text-text-muted">{{ $submission->delivered_at?->format('d M Y h:i A') ?? '-' }}</td>
                    <td class="px-3 py-2.5 text-text-muted">{{ $submission->read_at?->format('d M Y h:i A') ?? '-' }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        @endif
      </div>
    </section>
  </div>
</x-layouts.app>
