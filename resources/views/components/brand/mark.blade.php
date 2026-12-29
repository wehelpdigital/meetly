@props(['size' => 'size-9'])
{{-- The LemonJuice.io mark: a leaf-green squircle with a lemon slice (public/brand/lemonjuice-mark.svg). --}}
<svg {{ $attributes->merge(['class' => $size . ' shrink-0']) }} viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="lj-{{ $id = 'g' . substr(md5(uniqid('', true)), 0, 6) }}" x1="8" y1="4" x2="56" y2="60" gradientUnits="userSpaceOnUse">
            <stop stop-color="#51CF66"/><stop offset=".5" stop-color="#37B24D"/><stop offset="1" stop-color="#2F9E44"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="18" fill="url(#lj-{{ $id }})"/>
    <circle cx="32" cy="32" r="22" fill="#FCC419"/>
    <circle cx="32" cy="32" r="19.8" fill="#FFFDF0"/>
    <circle cx="32" cy="32" r="16.4" fill="#FFE066"/>
    <path d="M32 32V16.2M32 32l13.7 7.9M32 32l-13.7 7.9M32 32l13.7-7.9M32 32l-13.7-7.9M32 32v15.8" fill="none" stroke="#FFFDF0" stroke-width="2.7" stroke-linecap="round"/>
    <circle cx="32" cy="32" r="2.9" fill="#FFFDF0"/>
</svg>
