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
  class="flex w-full min-w-0 flex-wrap items-center justify-between gap-2 sm:gap-3"
  data-listing-toolbar
  {{ $attributes }}
>
  {{ $hidden ?? '' }}

  <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2 overflow-visible" data-listing-controls>
    @if ($showSort && count($sortOptions) > 0)
      <input type="hidden" name="{{ $sortName }}" value="{{ $currentSort }}" data-listing-sort-field>
      <input type="hidden" name="{{ $directionName }}" value="{{ $currentDirection }}" data-listing-sort-direction>

      <div class="flex shrink-0 items-center gap-2">
        <div class="hidden size-4 shrink-0 border-[1.5px] border-solid border-border-light bg-elevated sm:block"></div>
        <span class="text-xs font-semibold leading-[1.4] whitespace-nowrap text-primary-2 sm:text-sm">Sort by</span>
      </div>

      <div class="min-w-0 w-full max-w-[148px] shrink-0 sm:w-[148px]" data-listing-sort-wrap>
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
    @endif

    {{ $filters ?? '' }}

    <div class="flex min-w-0 w-full max-w-none flex-1 items-center gap-2 overflow-hidden rounded-lg bg-elevated px-2.5 py-2 sm:w-[220px] sm:max-w-[220px] sm:flex-none">
      <img src="{{ asset('images/automation/search.svg') }}" alt="" class="size-4 shrink-0" width="16" height="16">
      <input
        type="search"
        name="{{ $searchName }}"
        value="{{ $searchValue }}"
        placeholder="{{ $searchPlaceholder }}"
        @if ($searchOnEnter) data-listing-search-enter data-listing-search-debounce="350" @endif
        autocomplete="off"
        class="min-w-0 flex-1 bg-transparent text-sm font-medium leading-[1.4] text-text-body placeholder:text-text-body/60 focus:outline-none"
      >
    </div>
  </div>

  @if (isset($actions))
    <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:shrink-0 sm:gap-3">
      {{ $actions }}
    </div>
  @endif
</form>
