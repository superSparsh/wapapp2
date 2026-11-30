@props([
    'label' => 'Delete selected',
])

<div data-bulk-actions {{ $attributes->class(['hidden w-full items-center gap-2 sm:w-auto sm:gap-3']) }}>
  <span class="text-xs text-text-muted sm:text-sm"><span data-bulk-count>0</span> selected</span>
  <button
    type="button"
    data-bulk-delete
    class="fd-btn-sm min-h-10 flex-1 rounded border border-red-500 px-3 py-2 text-sm text-red-600 hover:bg-red-50 sm:min-h-0 sm:flex-none sm:px-4"
  >
    {{ $label }}
  </button>
</div>
