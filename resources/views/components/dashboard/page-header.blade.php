@props(['title', 'subtitle' => null])

<div class="flex flex-col gap-1 px-3 py-3 sm:p-4">
  <h1 class="fd-page-title !text-xl sm:!text-2xl">{{ $title }}</h1>
  @if ($subtitle)
    <p class="fd-page-note !text-sm !opacity-50">{{ $subtitle }}</p>
  @endif
</div>
