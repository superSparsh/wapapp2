<x-layouts.app title="{{ $campaign->name }} Statistics - WapApp" active="campaigns.index">
  <x-campaigns.campaign-header :campaign="$campaign" activeTab="statistics" :metrics="$metrics">
    <div class="flex flex-col gap-4 bg-surface px-4 pb-4">
      <div class="flex flex-col gap-1">
        <h2 class="text-2xl font-bold leading-[1.5] text-text-primary">{{ $campaign->name }}</h2>
        <p class="text-sm font-normal leading-[1.4] text-text-subtle/50">
          Total {{ number_format($metrics['total']) }} Messages
          @if ($campaign->whatsappLine)
            From {{ $campaign->whatsappLine->displayLabel() }}
          @endif
        </p>
      </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <h3 class="text-lg font-bold leading-[1.5] text-text-primary sm:text-xl">Statistics</h3>
        <div class="flex w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto" data-action-bar>
          <a
            href="{{ route('campaigns.statistics', $campaign) }}"
            class="fd-btn inline-flex items-center justify-center gap-2 rounded border border-border-light bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:gap-3 sm:px-4 sm:py-3 sm:text-sm"
          >
            <img src="{{ asset('images/campaigns/refresh.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
            <span class="truncate">Refresh</span>
          </a>
          <a
            href="{{ route('campaigns.export-report', $campaign) }}"
            class="fd-btn inline-flex items-center justify-center gap-2 rounded border border-solid border-green-500 bg-green-50 px-3 py-2.5 text-xs font-semibold leading-[1.3] text-green-500 transition-colors hover:bg-green-100 sm:gap-3 sm:px-4 sm:py-3 sm:text-sm"
          >
            <img src="{{ asset('images/campaigns/download-report.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
            <span class="truncate">Download Report</span>
          </a>
          <a
            href="{{ route('campaigns.statistics.export', $campaign) }}"
            class="fd-btn inline-flex items-center justify-center gap-2 rounded border border-solid border-green-500 bg-green-50 px-3 py-2.5 text-xs font-semibold leading-[1.3] text-green-500 transition-colors hover:bg-green-100 sm:gap-3 sm:px-4 sm:py-3 sm:text-sm"
          >
            <img src="{{ asset('images/automation/export-csv.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
            <span class="truncate">Export CSV</span>
          </a>
          @php
            $failedCount = (int) ($metrics['failed'] ?? $campaign->total_failed ?? 0);
            $canResendFailed = $failedCount > 0
              && ! $campaign->isDraft()
              && ! $campaign->isCancelled();
          @endphp
          @if ($canResendFailed)
            <a
              href="{{ request()->fullUrlWithQuery(['modal' => 'resend-failed']) }}"
              class="fd-btn inline-flex items-center justify-center gap-2 rounded bg-green-500 px-3 py-2.5 text-xs font-semibold text-primary-2 transition-colors hover:opacity-90 sm:px-4 sm:py-3 sm:text-sm"
            >
              <img src="{{ asset('images/campaigns/stats/resend.svg') }}" alt="" class="size-4 shrink-0 sm:size-5" width="20" height="20">
              <span class="truncate">Resend Failed</span>
            </a>
            <form method="POST" action="{{ route('campaigns.resend-opt-in', $campaign) }}" data-confirm="Resend the opt-in template to all failed recipients of this campaign?" data-confirm-title="Resend opt-in" data-confirm-label="Send opt-in">
              @csrf
              <button
                type="submit"
                class="fd-btn inline-flex w-full items-center justify-center gap-2 rounded border border-solid border-green-500 bg-green-50 px-3 py-2.5 text-xs font-semibold leading-[1.3] text-green-500 transition-colors hover:bg-green-100 sm:px-4 sm:py-3 sm:text-sm"
              >
                <span class="truncate">Resend Opt-in</span>
              </button>
            </form>
          @endif
        </div>
      </div>
    </div>

    <section class="bg-surface p-4 pt-0">
      <div class="rounded-lg bg-elevated p-3">
        <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          @php
            $detailRoute = fn (?string $status = null) => route('campaigns.statistics.detail', array_filter([
                'bulkCampaign' => $campaign,
                'status' => $status,
            ]));

            $stats = [
                [
                    'title' => 'Total Recipients',
                    'count' => number_format($metrics['total']),
                    'total' => number_format($metrics['total']),
                    'percent' => '100',
                    'color' => 'blue',
                    'icon' => 'task.svg',
                    'status' => null,
                ],
                [
                    'title' => 'Delivered',
                    'count' => number_format($metrics['delivered']),
                    'total' => number_format($metrics['total']),
                    'percent' => str_replace('%', '', $metrics['delivered_pct']),
                    'color' => 'green',
                    'icon' => 'send.svg',
                    'status' => 'delivered',
                ],
                [
                    'title' => 'Failed',
                    'count' => number_format($metrics['failed']),
                    'total' => number_format($metrics['total']),
                    'percent' => str_replace('%', '', $metrics['failed_pct']),
                    'color' => 'red',
                    'icon' => 'warning.svg',
                    'status' => 'failed',
                ],
                [
                    'title' => 'Read',
                    'count' => number_format($metrics['read']),
                    'total' => number_format($metrics['total']),
                    'percent' => str_replace('%', '', $metrics['read_pct']),
                    'color' => 'emerald',
                    'icon' => 'tick-circle.svg',
                    'status' => 'read',
                ],
                [
                    'title' => 'Response',
                    'count' => number_format($metrics['response']),
                    'total' => number_format($metrics['total']),
                    'percent' => str_replace('%', '', $metrics['response_pct']),
                    'color' => 'purple',
                    'icon' => 'task-square.svg',
                    'status' => 'response',
                ],
                [
                    'title' => 'Unsubscribed',
                    'count' => number_format($metrics['unsubscribed']),
                    'total' => number_format($metrics['total']),
                    'percent' => str_replace('%', '', $metrics['unsubscribed_pct']),
                    'color' => 'orange',
                    'icon' => 'group.svg',
                    'status' => 'unsubscribed',
                ],
            ];
          @endphp

          @foreach ($stats as $stat)
            <x-ui.campaign-metric-card
              :title="$stat['title']"
              :count="$stat['count']"
              :total="$stat['total']"
              :percent="$stat['percent']"
              :color="$stat['color']"
              :icon-src="asset('images/campaigns/stats/' . $stat['icon'])"
              :details-href="$detailRoute($stat['status'])"
              :details-link-color="$stat['color'] === 'red' || $stat['color'] === 'orange' ? 'text-[#71b56d]' : 'text-green-500'"
            />
          @endforeach
        </div>
      </div>
    </section>
  </x-campaigns.campaign-header>

  @if (request('modal') === 'resend-failed')
    <x-dashboard.resend-failed-modal
      :show="true"
      :close-href="route('campaigns.statistics', $campaign)"
      :failed-count="(int) ($metrics['failed'] ?? $campaign->total_failed ?? 0)"
      :campaign-name="$campaign->name"
      :suggested-list-name="$campaign->name.' - Failed'"
      :suggested-campaign-name="$campaign->name.' - Resend'"
      :action-url="route('campaigns.resend-failed', $campaign)"
    />
  @endif

  @if (session('status'))
    <div class="mx-4 mb-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-700">{{ session('status') }}</div>
  @endif

  @push('scripts')
  <script src="{{ asset('js/campaigns/campaigns.js') }}" defer></script>
  @endpush
</x-layouts.app>
