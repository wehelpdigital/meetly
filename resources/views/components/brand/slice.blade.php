@props(['class' => 'size-64'])
{{-- A big lemon slice to decorate a section (the mark's slice without its squircle); hidden from screen readers. --}}
<svg {{ $attributes->merge(['class' => $class . ' pointer-events-none select-none']) }} viewBox="0 0 100 100" aria-hidden="true" focusable="false">
    <circle cx="50" cy="50" r="48" fill="#F59F00"/>
    <circle cx="50" cy="50" r="44" fill="#FFFDF0"/>
    <circle cx="50" cy="50" r="37" fill="#FFDD57"/>
    <g fill="none" stroke="#FFFDF0" stroke-width="3.6" stroke-linecap="round">
        <path d="M50 50V14M50 50l31.2 18M50 50l-31.2 18M50 50l31.2-18M50 50l-31.2-18M50 50v36"/>
    </g>
    <g fill="#FFE98A" opacity=".8">
        <ellipse cx="50" cy="28" rx="4" ry="9"/>
        <ellipse cx="50" cy="72" rx="4" ry="9"/>
        <ellipse cx="31" cy="39" rx="4" ry="9" transform="rotate(-60 31 39)"/>
        <ellipse cx="69" cy="61" rx="4" ry="9" transform="rotate(-60 69 61)"/>
        <ellipse cx="69" cy="39" rx="4" ry="9" transform="rotate(60 69 39)"/>
        <ellipse cx="31" cy="61" rx="4" ry="9" transform="rotate(60 31 61)"/>
    </g>
    <circle cx="50" cy="50" r="5" fill="#FFFDF0"/>
</svg>
