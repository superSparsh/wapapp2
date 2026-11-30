<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? config('app.name', 'WapApp') }}</title>
    <x-layouts.favicon />

    <x-layouts.theme-boot />
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh overflow-x-hidden bg-surface font-sans text-text-primary antialiased">
    {{ $slot }}
    <x-ui.confirm-dialog />
    <x-ui.page-loader />
    @php
      $flashToasts = [];

      if (session('status')) {
          $flashToasts[] = ['type' => 'success', 'message' => session('status')];
      }

      if (session('error')) {
          $flashToasts[] = ['type' => 'error', 'message' => session('error')];
      }
    @endphp
    @if (! empty($flashToasts))
      <script>window.__FLASH_TOASTS__ = @json($flashToasts);</script>
    @endif
    @stack('scripts')
    <x-legal.cookie-banner />
</body>
</html>
