@props([
    'action',
    'search' => '',
    'searchName' => 'q',
    'searchPlaceholder' => 'Search…',
    'dateFrom' => '',
    'dateTo' => '',
    'showDates' => true,
    'sort' => '',
    'direction' => 'desc',
    'sortOptions' => [],
    'showSort' => true,
])

@php
  $sortComposite = $sort !== '' ? ($sort.':'.$direction) : '';
@endphp

<form
  method="GET"
  action="{{ $action }}"
  class="mx-3 mb-4 flex flex-col gap-3 rounded-[20px] border border-border bg-elevated p-3 sm:mx-4 sm:p-4"
  data-listing-toolbar
  {{ $attributes }}
>
  {{ $hidden ?? '' }}

  <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
    @if ($showSort && count($sortOptions) > 0)
      <input type="hidden" name="sort" value="{{ $sort }}" data-listing-sort-field>
      <input type="hidden" name="direction" value="{{ $direction }}" data-listing-sort-direction>

      <label class="flex min-w-0 flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">Sort by</span>
        <select
          data-listing-sort
          data-listing-sort-current="{{ $sortComposite }}"
          class="w-full rounded-lg border border-border bg-surface px-3 py-2.5 text-sm text-text-primary"
          aria-label="Sort by"
        >
          @foreach ($sortOptions as $option)
            @php
              $value = is_array($option) ? ($option['value'] ?? '') : $option;
              $label = is_array($option) ? ($option['label'] ?? $value) : $option;
              $dir = is_array($option) ? ($option['direction'] ?? 'desc') : 'desc';
              $composite = $value.':'.$dir;
            @endphp
            <option value="{{ $composite }}" @selected($sortComposite === $composite)>{{ $label }}</option>
          @endforeach
        </select>
      </label>
    @endif

    {{ $filters ?? '' }}

    @if ($showDates)
      <label class="flex min-w-0 flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">From (IST)</span>
        <input
          type="date"
          name="date_from"
          value="{{ $dateFrom }}"
          class="w-full rounded-lg border border-border bg-surface px-3 py-2.5 text-sm text-text-primary"
        >
      </label>
      <label class="flex min-w-0 flex-col gap-1.5 text-sm">
        <span class="font-semibold text-text-primary">To (IST)</span>
        <input
          type="date"
          name="date_to"
          value="{{ $dateTo }}"
          class="w-full rounded-lg border border-border bg-surface px-3 py-2.5 text-sm text-text-primary"
        >
      </label>
    @endif

    <label class="flex min-w-0 flex-col gap-1.5 text-sm sm:col-span-2 lg:col-span-1">
      <span class="font-semibold text-text-primary">Search</span>
      <div class="flex items-center gap-2 rounded-lg border border-border bg-surface px-3 py-2.5">
        <img src="{{ asset('images/automation/search.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
        <input
          type="search"
          name="{{ $searchName }}"
          value="{{ $search }}"
          placeholder="{{ $searchPlaceholder }}"
          data-listing-search-enter
          data-listing-search-debounce="350"
          autocomplete="off"
          class="min-w-0 flex-1 bg-transparent text-sm text-text-primary placeholder:text-text-subtle focus:outline-none"
        >
      </div>
    </label>
  </div>

  <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
    <button type="submit" class="min-h-11 w-full rounded-lg bg-green-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-green-600 sm:w-auto">
      Apply
    </button>

    @if (isset($actions))
      <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center sm:gap-2">
        {{ $actions }}
      </div>
    @endif
  </div>
</form>
