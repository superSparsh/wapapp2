@props([
    'action',
    'method' => 'GET',
    'searchName' => 'search',
    'searchValue' => '',
    'searchPlaceholder' => 'Search',
    'showSort' => true,
    'sortName' => 'sort',
    'directionName' => 'direction',
    'currentSort' => 'created_at',
    'currentDirection' => 'desc',
    'sortOptions' => [],
    'searchOnEnter' => true,
])

@php
  $sortComposite = $currentSort . ':' . $currentDirection;
  // Keep the real server sort selected - never fake the first option when
  // the current composite is missing from the list (that made sort look stuck).
@endphp

<form
  method="{{ $method }}"
  action="{{ $action }}"
  class="flex w-full min-w-0 flex-col gap-3"
  data-listing-toolbar
  {{ $attributes }}
>
  {{ $hidden ?? '' }}

  {{-- Mobile: search first. Desktop: one horizontal strip. --}}
  <div class="flex min-w-0 w-full flex-col gap-3 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between">
    <div class="flex min-w-0 w-full flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center lg:flex-1" data-listing-controls>
      @if ($showSort && count($sortOptions) > 0)
        <input type="hidden" name="{{ $sortName }}" value="{{ $currentSort }}" data-listing-sort-field>
        <input type="hidden" name="{{ $directionName }}" value="{{ $currentDirection }}" data-listing-sort-direction>

        <div class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-2 sm:flex sm:shrink-0 sm:items-center" data-listing-sort-group>
          <div class="flex shrink-0 items-center gap-2">
            <div class="hidden size-4 shrink-0 border-[1.5px] border-solid border-border-light bg-elevated lg:block"></div>
            <span class="text-xs font-semibold leading-[1.4] whitespace-nowrap text-primary-2 sm:text-sm">Sort by</span>
          </div>

          <div class="min-w-0 w-full sm:w-[148px] sm:shrink-0" data-listing-sort-wrap>
            <x-ui.select
              variant="listing"
              data-listing-sort
              data-listing-sort-current="{{ $sortComposite }}"
              class="w-full"
              aria-label="Sort by"
            >
              @foreach ($sortOptions as $option)
                @php
                  $value = is_array($option) ? ($option['value'] ?? '') : $option;
                  $label = is_array($option) ? ($option['label'] ?? $value) : $option;
                  $direction = is_array($option)
                      ? ($option['direction'] ?? ($value === 'name' ? 'asc' : 'desc'))
                      : ($value === 'name' ? 'asc' : 'desc');
                  $composite = $value . ':' . $direction;
                @endphp
                <option value="{{ $composite }}" @selected($sortComposite === $composite)>{{ $label }}</option>
              @endforeach
            </x-ui.select>
          </div>
        </div>
      @endif

      @if (isset($filters) && ! $filters->isEmpty())
        <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center sm:gap-2" data-listing-filters>
          {{ $filters }}
        </div>
      @endif

      <div class="flex min-w-0 w-full items-center gap-2 sm:w-auto sm:shrink-0" data-listing-search>
        <div class="flex min-w-0 flex-1 items-center gap-2 rounded-lg border border-border bg-elevated px-3 py-2.5 sm:w-[220px] sm:flex-none sm:border-0 sm:px-2.5 sm:py-2">
          <img src="{{ asset('images/automation/search.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
          <input
            type="text"
            name="{{ $searchName }}"
            value="{{ $searchValue }}"
            placeholder="{{ $searchPlaceholder }}"
            @if ($searchOnEnter)
              data-listing-search-manual
              @if (filled($searchValue)) data-listing-search-autofocus="1" @endif
            @endif
            autocomplete="off"
            enterkeyhint="search"
            class="min-w-0 flex-1 bg-transparent text-sm font-medium leading-[1.4] text-text-body placeholder:text-text-body/60 focus:outline-none"
          >
        </div>
        @if ($searchOnEnter)
          <button
            type="button"
            data-listing-search-submit
            class="shrink-0 rounded-lg bg-green-500 px-3 py-2.5 text-xs font-semibold text-white hover:bg-green-600 sm:px-3.5 sm:text-sm"
          >
            Search
          </button>
        @endif
      </div>
    </div>

    @if (isset($actions) && ! $actions->isEmpty())
      <div class="grid grid-cols-2 gap-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center sm:justify-end sm:gap-3" data-listing-actions>
        {{ $actions }}
      </div>
    @endif
  </div>
</form>
