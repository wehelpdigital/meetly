@props([
    'src',
    'alt',
    'sizes' => '(min-width: 1024px) 50vw, 100vw',
    'eager' => false,
    'priority' => false,
])
{{--
    A responsive photo from public/images: "images/marketing/team.webp" also has
    "team-sm.webp" (half width). Width/height are read from the file so the
    browser reserves the space (no layout shift). Below the fold = lazy.
--}}
@php
    $path = public_path($src);
    [$w, $h] = is_file($path) ? (getimagesize($path) ?: [1600, 1067]) : [1600, 1067];
    $small = preg_replace('/\.webp$/', '-sm.webp', $src);
    $smallSize = is_file(public_path($small)) ? getimagesize(public_path($small)) : false;
    $hasSmall = (bool) $smallSize;
    $smallWidth = $hasSmall ? $smallSize[0] : null;
@endphp
<img src="{{ asset($src) }}"
    @if ($hasSmall) srcset="{{ asset($small) }} {{ $smallWidth }}w, {{ asset($src) }} {{ $w }}w" sizes="{{ $sizes }}" @endif
    alt="{{ $alt }}" width="{{ $w }}" height="{{ $h }}"
    @if ($priority) fetchpriority="high" loading="eager" @elseif ($eager) loading="eager" @else loading="lazy" @endif
    decoding="async"
    {{ $attributes->merge(['class' => 'object-cover']) }}>
