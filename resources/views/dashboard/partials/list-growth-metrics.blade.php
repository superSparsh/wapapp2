@php
  $m = $growthMetrics ?? ['subscribed' => 0, 'unsubscribed' => 0, 'blacklisted' => 0, 'subscribeRate' => '0.00%', 'unsubscribeRate' => '0.00%'];
  $subscriberSeries = $subscriberSeries ?? [];
@endphp
<section class="flex flex-col gap-3 bg-surface px-3 pb-3 sm:gap-4 sm:p-4">
  <div class="flex flex-wrap items-center gap-2 sm:gap-4">
    <h2 class="fd-section-title min-w-0 flex-1">List Growth</h2>
  </div>

  <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4 xl:grid-cols-4">
    <x-ui.growth-metric-card label="Avg subscribe rate" :value="(string) $m['subscribed']" :badge="$m['subscribeRate']" :up="true" icon="graph" />
    <x-ui.growth-metric-card label="Avg unsubscribe rate" :value="(string) $m['unsubscribed']" :badge="$m['unsubscribeRate']" :up="false" icon="presentation-chart" />
    <x-ui.growth-metric-card label="Total unsubscribers" :value="(string) $m['unsubscribed']" :badge="$m['unsubscribeRate']" :up="false" icon="personal-card" />
    <x-ui.growth-metric-card label="Total Blacklisted" :value="(string) $m['blacklisted']" badge="" :up="false" icon="danger" :danger="$m['blacklisted'] > 0" />
  </div>

  <div class="min-w-0 overflow-hidden rounded-lg border border-[0.5px] border-border-light bg-elevated p-3 sm:p-4">
    <h3 class="fd-section-title mb-3 text-lg font-semibold sm:mb-4 sm:text-xl">Subscribers</h3>
    <div class="min-w-0 overflow-x-auto">
      <x-ui.subscribers-chart :series="$subscriberSeries" />
    </div>
  </div>
</section>
