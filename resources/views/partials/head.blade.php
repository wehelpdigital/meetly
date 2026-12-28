{{-- Shared <head> bits: charset, viewport, CSRF, icons, fonts, the Vite bundle, and the window every dropdown opens (meet-choices.js).
     $importMap: a page's <script type="importmap">, which has to come before the bundle's modules (Firefox ignores a later one). --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#FFD43B">
<link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
<link rel="apple-touch-icon" href="{{ asset('brand/apple-touch-icon.png') }}">
<link rel="manifest" href="{{ asset('site.webmanifest') }}">
@fonts
{{ $importMap ?? '' }}
@vite(['resources/css/app.css', 'resources/js/app.js'])
<script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-choices.js') }}" defer></script>
