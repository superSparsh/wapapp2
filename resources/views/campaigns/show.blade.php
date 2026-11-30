<x-layouts.app title="{{ $campaign->name }} - WapApp" active="campaigns.index">
  <x-campaigns.campaign-header :campaign="$campaign" activeTab="overview" :metrics="$metrics">
    <div class="flex flex-col gap-4 bg-surface px-4 pb-4">
      @php
        $detailRoute = fn (?string $status = null) => route('campaigns.statistics.detail', array_filter([
            'bulkCampaign' => $campaign,
            'status' => $status,
        ]));

        $overviewMetrics = [
            [
                'label' => 'Total Recipients',
                'value' => number_format($metrics['total'] ?? $campaign->total_recipients),
                'valueClass' => 'text-text-primary',
                'status' => null,
            ],
            [
                'label' => 'Delivered',
                'value' => number_format($metrics['delivered'] ?? $campaign->total_delivered),
                'valueClass' => 'text-green-500',
                'status' => 'delivered',
            ],
            [
                'label' => 'Failed',
                'value' => number_format($metrics['failed'] ?? $campaign->total_failed),
                'valueClass' => 'text-red-500',
                'status' => 'failed',
            ],
            [
                'label' => 'Read',
                'value' => number_format($metrics['read'] ?? $campaign->total_read),
                'valueClass' => 'text-blue-500',
                'status' => 'read',
            ],
            [
                'label' => 'Response',
                'value' => number_format($metrics['response'] ?? $campaign->total_response),
                'valueClass' => 'text-purple-500',
                'status' => 'response',
            ],
        ];
      @endphp
      <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-5">
        @foreach ($overviewMetrics as $metric)
          <a
            href="{{ $detailRoute($metric['status']) }}"
            class="group rounded-lg bg-elevated p-4 transition hover:ring-2 hover:ring-green-500/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-green-500"
          >
            <p class="text-xs font-medium text-text-subtle">{{ $metric['label'] }}</p>
            <p class="mt-1 text-2xl font-bold {{ $metric['valueClass'] }}">{{ $metric['value'] }}</p>
            <p class="mt-2 text-xs font-semibold text-green-500 opacity-0 transition group-hover:opacity-100">View logs →</p>
          </a>
        @endforeach
      </div>

      <div class="flex flex-col gap-3 rounded-lg bg-elevated p-4">
        <h3 class="text-sm font-semibold text-text-primary">Campaign Details</h3>
        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <p class="text-xs text-text-subtle">Audience</p>
            <p class="text-sm font-medium text-text-primary">{{ $campaign->audienceName() }}</p>
          </div>
          <div>
            <p class="text-xs text-text-subtle">WhatsApp Phone Number</p>
            <p class="text-sm font-medium text-text-primary">{{ $campaign->whatsappLine?->displayLabel() ?? 'Not set' }}</p>
          </div>
          <div>
            <p class="text-xs text-text-subtle">Template</p>
            <p class="text-sm font-medium text-text-primary">{{ $campaign->template?->name ?? 'Not set' }}</p>
          </div>
          <div>
            <p class="text-xs text-text-subtle">Scheduled At</p>
            <p class="text-sm font-medium text-text-primary">{{ $campaign->scheduled_at?->format('d M Y h:i A') ?? 'Not scheduled' }}</p>
          </div>
          @if (\App\Domains\Admin\Support\AdminSession::impersonation() !== null)
            <div>
              <p class="text-xs text-text-subtle">Started</p>
              <p class="text-sm font-medium text-text-primary">{{ $campaign->started_at?->format('d M Y h:i A') ?? '-' }}</p>
            </div>
            <div>
              <p class="text-xs text-text-subtle">Completed</p>
              <p class="text-sm font-medium text-text-primary">{{ $campaign->completed_at?->format('d M Y h:i A') ?? ($campaign->isSending() || $campaign->isPaused() ? 'In progress' : '-') }}</p>
            </div>
            <div>
              <p class="text-xs text-text-subtle">Campaign duration</p>
              <p class="text-sm font-medium text-text-primary">{{ $campaign->durationForHumans() ?? '-' }}</p>
            </div>
            @php
              $ociSnap = app(\App\Domains\Infrastructure\Oci\CampaignOciWorkerLifecycle::class)->statusSnapshot();
              $ociLast = $ociSnap['last_session'] ?? null;
            @endphp
            <div>
              <p class="text-xs text-text-subtle">Container (shared)</p>
              <p class="text-sm font-medium text-text-primary">
                @if (! empty($ociSnap['ocid']))
                  Active {{ $ociSnap['active_for_humans'] ?? '-' }}
                @elseif (is_array($ociLast))
                  Last ran {{ $ociLast['active_for_humans'] ?? '-' }}
                @else
                  -
                @endif
              </p>
            </div>
          @endif
          <div>
            <p class="text-xs text-text-subtle">Completion Rate</p>
            <p class="text-sm font-medium text-text-primary">{{ $campaign->completionRate() }}</p>
          </div>
        </div>
      </div>

      <div class="flex w-full min-w-0 flex-wrap gap-2 sm:gap-3" data-action-bar>
        <a href="{{ route('campaigns.statistics', $campaign) }}" class="fd-btn flex items-center justify-center gap-2 rounded bg-green-500 px-3 py-2.5 text-xs font-semibold text-primary-2 transition-opacity hover:opacity-90 sm:px-4 sm:py-3">
          <span class="truncate">View Statistics</span>
        </a>
        <a
          href="{{ route('campaigns.export-report', $campaign) }}"
          class="fd-btn flex items-center justify-center gap-2 rounded border border-green-500 bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:px-4 sm:py-3"
        >
          <img src="{{ asset('images/campaigns/download-report.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
          <span class="truncate">Download Report</span>
        </a>
        <a
          href="{{ route('campaigns.statistics.export', $campaign) }}"
          class="fd-btn flex items-center justify-center gap-2 rounded border border-green-500 bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:px-4 sm:py-3"
        >
          <span class="truncate">Export CSV</span>
        </a>
        <button type="button" data-open-modal="create-delivered-list" class="fd-btn flex items-center justify-center rounded border border-green-500 bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:px-4 sm:py-3">
          <span class="truncate">Create delivered list</span>
        </button>
        @php
          $failedCount = (int) ($metrics['failed'] ?? $campaign->total_failed ?? 0);
          $canResendFailed = $failedCount > 0 && ! $campaign->isDraft() && ! $campaign->isCancelled();
        @endphp
        @if ($canResendFailed)
          <a
            href="{{ route('campaigns.statistics', ['bulkCampaign' => $campaign, 'modal' => 'resend-failed']) }}"
            class="fd-btn flex items-center justify-center gap-2 rounded bg-green-500 px-3 py-2.5 text-xs font-semibold text-primary-2 transition-opacity hover:opacity-90 sm:px-4 sm:py-3"
          >
            <span class="truncate">Resend Failed</span>
          </a>
          <form method="POST" action="{{ route('campaigns.resend-opt-in', $campaign) }}" data-confirm="Resend the opt-in template to all failed recipients of this campaign?" data-confirm-title="Resend opt-in" data-confirm-label="Send opt-in">
            @csrf
            <button type="submit" class="fd-btn flex w-full items-center justify-center rounded border border-green-500 bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:px-4 sm:py-3">
              <span class="truncate">Resend Opt-in</span>
            </button>
          </form>
        @endif
        @if ($campaign->canBeEdited())
          <a href="{{ route('campaigns.edit', $campaign) }}" class="fd-btn flex items-center justify-center rounded border border-green-500 bg-elevated px-3 py-2.5 text-xs font-semibold text-green-500 transition-colors hover:bg-surface sm:px-4 sm:py-3">
            <span class="truncate">Edit Campaign</span>
          </a>
        @endif
        <form method="POST" action="{{ route('campaigns.destroy', $campaign) }}" data-confirm="Delete this campaign? This action cannot be undone." data-confirm-title="Delete campaign" data-confirm-label="Delete">
          @csrf
          @method('DELETE')
          <button type="submit" class="fd-btn flex w-full items-center justify-center rounded bg-[red] px-3 py-2.5 sm:px-4 sm:py-3" aria-label="Delete campaign">
            <img src="{{ asset('images/automation/trash-white.svg') }}" alt="" class="size-5" width="20" height="20">
          </button>
        </form>
      </div>
    </div>
  </x-campaigns.campaign-header>

  <div id="modal-create-delivered-list" data-modal="create-delivered-list" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/60 p-4">
    <div class="w-full max-w-md rounded-[20px] bg-elevated p-5 shadow-lg">
      <div class="mb-4 flex items-start justify-between">
        <h2 class="text-xl font-bold text-text-primary">Create list from delivered</h2>
        <button type="button" data-modal-close class="text-text-muted">&times;</button>
      </div>
      <form method="POST" action="{{ route('campaigns.create-delivered-list', $campaign) }}" class="space-y-4">
        @csrf
        <div>
          <label class="mb-1 block text-sm font-semibold">New list name</label>
          <input name="new_list_name" type="text" required value="{{ $campaign->name }} - Delivered" class="w-full rounded-xl border border-border bg-elevated px-3 py-3 text-sm">
        </div>
        <p class="text-xs text-text-muted">Contacts with Delivered / Read / Response status will be copied into the new list.</p>
        <div class="flex justify-end gap-2">
          <button type="button" data-modal-close class="rounded border border-green-500 px-4 py-2 text-sm font-semibold text-green-500">Cancel</button>
          <button type="submit" class="rounded bg-green-500 px-4 py-2 text-sm font-semibold text-primary-2">Create list</button>
        </div>
      </form>
    </div>
  </div>

  @push('scripts')
  <script src="{{ asset('js/campaigns/campaigns.js') }}" defer></script>
  @endpush
</x-layouts.app>
