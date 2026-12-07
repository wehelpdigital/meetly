@props(['size' => 'size-9'])
{{-- The Meetly mark: violet squircle, white "m" of two arches, coral live dot. --}}
<svg {{ $attributes->merge(['class' => $size . ' shrink-0']) }} viewBox="0 0 64 64" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="mk-{{ $id = 'g' . substr(md5(uniqid('', true)), 0, 6) }}" x1="6" y1="2" x2="58" y2="62" gradientUnits="userSpaceOnUse">
            <stop stop-color="#8B78FF"/><stop offset=".55" stop-color="#5B45F2"/><stop offset="1" stop-color="#3D2CA8"/>
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="18" fill="url(#mk-{{ $id }})"/>
    <path d="M8 20a14 14 0 0 1 14-14h20" fill="none" stroke="#fff" stroke-opacity=".14" stroke-width="3" stroke-linecap="round"/>
    <path d="M16.5 45V31.75a7.75 7.75 0 0 1 15.5 0V45M32 31.75a7.75 7.75 0 0 1 15.5 0V45" fill="none" stroke="#fff" stroke-width="6.2" stroke-linecap="round" stroke-linejoin="round"/>
    <circle cx="48.5" cy="15.5" r="6.5" fill="#FF5C4D" stroke="#fff" stroke-width="2.6"/>
</svg>
