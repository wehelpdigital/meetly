@props(['size' => 'size-9'])
{{-- The LemonJuice.io mark: a lemon-to-leaf gradient squircle with a citrus glow, and a juice drop holding a lemon slice cut out of it (public/brand/lemonjuice-mark.svg). --}}
@php($id = 'lj' . substr(md5(uniqid('', true)), 0, 6))
<svg {{ $attributes->merge(['class' => $size . ' shrink-0']) }} viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="{{ $id }}t" x1="6" y1="2" x2="58" y2="62" gradientUnits="userSpaceOnUse">
            <stop stop-color="#FFD43B"/><stop offset=".5" stop-color="#A9E34B"/><stop offset="1" stop-color="#2B8A3E"/>
        </linearGradient>
        <radialGradient id="{{ $id }}g" cx="4" cy="2" r="36" gradientUnits="userSpaceOnUse">
            <stop stop-color="#FFA94D" stop-opacity=".85"/><stop offset="1" stop-color="#FFA94D" stop-opacity="0"/>
        </radialGradient>
        <linearGradient id="{{ $id }}s" x1="22" y1="30" x2="42" y2="54" gradientUnits="userSpaceOnUse">
            <stop stop-color="#FFE066"/><stop offset="1" stop-color="#94D82D"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="18" fill="url(#{{ $id }}t)"/>
    <rect width="64" height="64" rx="18" fill="url(#{{ $id }}g)"/>
    <path d="M32 8C28.2 13.4 15 28.3 15 40a17 17 0 0 0 34 0C49 28.3 35.8 13.4 32 8Z" fill="#FFFDF5"/>
    <path d="M32.5 39.13L33.86 28.02A11.2 11.2 0 0 1 41.44 32.39ZM33 40L43.31 35.62A11.2 11.2 0 0 1 43.31 44.38ZM32.5 40.87L41.44 47.61A11.2 11.2 0 0 1 33.86 51.98ZM31.5 40.87L30.14 51.98A11.2 11.2 0 0 1 22.56 47.61ZM31 40L20.69 44.38A11.2 11.2 0 0 1 20.69 35.62ZM31.5 39.13L22.56 32.39A11.2 11.2 0 0 1 30.14 28.02Z" fill="url(#{{ $id }}s)"/>
</svg>
