@props(['size' => 'size-9'])
{{-- The LemonJuice.io mark: a glass of lemon juice with a lemon slice on the rim and a straw, on a leaf-green squircle (public/brand/lemonjuice-mark.svg). --}}
@php($id = 'lj' . substr(md5(uniqid('', true)), 0, 6))
<svg {{ $attributes->merge(['class' => $size . ' shrink-0']) }} viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="{{ $id }}t" x1="8" y1="4" x2="56" y2="60" gradientUnits="userSpaceOnUse">
            <stop stop-color="#40C057"/><stop offset=".55" stop-color="#2F9E44"/><stop offset="1" stop-color="#278A3B"/>
        </linearGradient>
        <linearGradient id="{{ $id }}j" x1="0" y1="27" x2="0" y2="56" gradientUnits="userSpaceOnUse">
            <stop stop-color="#FFE066"/><stop offset="1" stop-color="#FAB005"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="18" fill="url(#{{ $id }}t)"/>
    <path d="M23.5 20 19.3 6.5" stroke="#FFFDF5" stroke-width="4.6" stroke-linecap="round"/>
    <path d="M14.5 18h33l-3.3 34.2q-.4 4.3-4.7 4.3H22.5q-4.3 0-4.7-4.3Z" fill="#FFFDF5"/>
    <path d="M15.4 28q7.7-2.6 15.6 0t15.6 0l-2.4 24.2q-.4 4.3-4.7 4.3H22.5q-4.3 0-4.7-4.3Z" fill="url(#{{ $id }}j)"/>
    <circle cx="25" cy="45" r="2.1" fill="#FFFDF5"/><circle cx="34" cy="38" r="1.5" fill="#FFFDF5"/>
    <path d="M14.5 18h33l-3.3 34.2q-.4 4.3-4.7 4.3H22.5q-4.3 0-4.7-4.3Z" fill="none" stroke="#1C1D16" stroke-width="3.4" stroke-linejoin="round"/>
    <circle cx="47.5" cy="17.5" r="11.4" fill="#1C1D16"/>
    <circle cx="47.5" cy="17.5" r="9.6" fill="#FFFDF0"/>
    <circle cx="47.5" cy="17.5" r="7.9" fill="#FFD43B"/>
    <path d="M47.5 17.5V9.8M47.5 17.5l6.7 3.9M47.5 17.5l-6.7 3.9M47.5 17.5l6.7-3.9M47.5 17.5l-6.7-3.9M47.5 17.5v7.7" fill="none" stroke="#FFFDF0" stroke-width="1.7" stroke-linecap="round"/>
</svg>
