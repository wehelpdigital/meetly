{{-- Shared <head> bits: charset, viewport, CSRF, icons, fonts, the Vite bundle, the window every dropdown opens (meet-choices.js),
     and the look: an <html data-theme="system"> turns dark with the device, before the page is drawn (App\Support\Theme).
     $importMap: a page's <script type="importmap">, which has to come before the bundle's modules (Firefox ignores a later one).
     $headingFont: the website's layout sets it, so its big headings' font (LEMON MILK) is preloaded there and nowhere else. --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<script>(function(){var d=document.documentElement,m=window.matchMedia&&matchMedia("(prefers-color-scheme: dark)");function f(){if(d.getAttribute("data-theme")==="system")d.classList.toggle("dark",!!(m&&m.matches));}f();if(m&&m.addEventListener)m.addEventListener("change",f);})();</script>
<meta name="theme-color" content="#FFD43B">
<link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
<link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.ico') }}" sizes="32x32">
<link rel="apple-touch-icon" href="{{ \App\Services\Media\MediaStorage::versioned('brand/apple-touch-icon.png') }}">
<link rel="manifest" href="{{ \App\Services\Media\MediaStorage::versioned('site.webmanifest') }}">
@fonts(($headingFont ?? false) ? ['outfit', 'salted-lemons', 'lemon-milk'] : ['outfit', 'salted-lemons'])
{{ $importMap ?? '' }}
@vite(['resources/css/app.css', 'resources/js/app.js'])
<script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-choices.js') }}" defer></script>
