@props(['size' => 'size-9'])
{{-- The LemonJuice.io mark: a lemon-yellow squircle with a lemon slice a shade darker, so it shows (public/brand/lemonjuice-mark.svg). --}}
<svg {{ $attributes->merge(['class' => $size . ' shrink-0']) }} viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="lj-{{ $id = 'g' . substr(md5(uniqid('', true)), 0, 6) }}" x1="8" y1="4" x2="56" y2="60" gradientUnits="userSpaceOnUse">
            <stop stop-color="#FFE45C"/><stop offset=".6" stop-color="#FFD43B"/><stop offset="1" stop-color="#FCC419"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="18" fill="url(#lj-{{ $id }})"/>
    <circle cx="32" cy="32" r="21.5" fill="#E67700"/>
    <circle cx="32" cy="32" r="19.5" fill="#FFFDF0"/>
    <circle cx="32" cy="32" r="16.2" fill="#FAB005"/>
    <path d="M32 32V16.2M32 32l13.7 7.9M32 32l-13.7 7.9M32 32l13.7-7.9M32 32l-13.7-7.9M32 32v15.8" fill="none" stroke="#FFFDF0" stroke-width="2.7" stroke-linecap="round"/>
    <circle cx="32" cy="32" r="2.9" fill="#FFFDF0"/>
</svg>
