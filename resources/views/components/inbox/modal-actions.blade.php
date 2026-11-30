@props(['label' => 'Cancel', 'submit' => 'Send'])

<div class="flex min-w-0 items-center justify-between gap-2 border-t border-[rgba(90,90,90,0.15)] pt-4">
    <button type="button" data-modal-close class="fd-btn min-h-11 min-w-0 flex-1 rounded-lg border border-green-500 px-4 py-3 text-sm text-green-500 hover:bg-green-50 sm:flex-none sm:px-6 sm:text-base">
        <span class="truncate">{{ $label }}</span>
    </button>
    <button type="submit" class="fd-btn min-h-11 min-w-0 flex-1 rounded-lg bg-green-500 px-4 py-3 text-sm text-primary-2 hover:opacity-90 sm:flex-none sm:px-6 sm:text-base">
        <span class="truncate">{{ $submit }}</span>
    </button>
</div>
