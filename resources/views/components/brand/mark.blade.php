@props(['size' => 'size-9'])
{{-- The LemonJuice.io mark: a lemon-yellow squircle with a lemon slice and a green leaf (public/brand/lemonjuice-mark.svg). --}}
<svg {{ $attributes->merge(['class' => $size . ' shrink-0']) }} viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="lj-{{ $id = 'g' . substr(md5(uniqid('', true)), 0, 6) }}" x1="8" y1="4" x2="56" y2="60" gradientUnits="userSpaceOnUse">
            <stop stop-color="#FFE45C"/><stop offset=".6" stop-color="#FFD43B"/><stop offset="1" stop-color="#FCC419"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="18" fill="url(#lj-{{ $id }})"/>
    <circle cx="30" cy="36" r="20.5" fill="#F59F00"/>
    <circle cx="30" cy="36" r="18.6" fill="#FFFDF0"/>
    <circle cx="30" cy="36" r="15.4" fill="#FFDD57"/>
    <path d="M30 36V21M30 36l13 7.5M30 36l-13 7.5M30 36l13-7.5M30 36l-13-7.5M30 36v15" fill="none" stroke="#FFFDF0" stroke-width="2.6" stroke-linecap="round"/>
    <circle cx="30" cy="36" r="2.8" fill="#FFFDF0"/>
    <path d="M43.5 19.5c0-7.4 5.2-12 12.5-12 0 7.4-5.2 12-12.5 12z" fill="#2F9E44"/>
    <path d="M44.5 18.5c3-3.2 6-5.6 9.5-8" fill="none" stroke="#B2F2BB" stroke-width="1.4" stroke-linecap="round"/>
</svg>
