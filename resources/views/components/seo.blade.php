@props([
    'title' => null,
    'description' => null,
    'canonical' => null,
    'image' => null,
    'imageWidth' => null,
    'imageHeight' => null,
    'type' => 'website',
    'noindex' => false,
    'schema' => [],
])
@php
    $brand = config('app.name', 'LemonJuice.io');
    $fullTitle = $title ? (str_contains($title, $brand) ? $title : $title . ' · ' . $brand) : $brand . ' · Don’t create just a meeting. Create everything.';
    $desc = $description ?: 'Don’t create just a meeting. Create everything: meetings and webinars with a live studio, live streams, recordings, videos, sounds and contacts. Free plan.';
    $url = $canonical ?: url()->current();
    $img = $image ? (str_starts_with($image, 'http') ? $image : asset($image)) : asset('brand/og-image.png');
    $graph = array_values(array_filter(array_merge([
        [
            '@type' => 'Organization',
            '@id' => url('/') . '#organization',
            'name' => $brand,
            'url' => url('/'),
            'logo' => asset('brand/lemonjuice-mark-512.png'),
            'slogan' => 'Don’t create just a meeting. Create everything.',
            'parentOrganization' => ['@type' => 'Organization', 'name' => 'Dragon Scale Web Company'],
        ],
        [
            '@type' => 'WebSite',
            '@id' => url('/') . '#website',
            'name' => $brand,
            'url' => url('/'),
            'publisher' => ['@id' => url('/') . '#organization'],
            'inLanguage' => 'en-PH',
        ],
    ], $schema)));
@endphp
<title>{{ $fullTitle }}</title>
<meta name="description" content="{{ $desc }}">
<link rel="canonical" href="{{ $url }}">
@if ($noindex)
<meta name="robots" content="noindex, nofollow">
@else
<meta name="robots" content="index, follow, max-image-preview:large">
@endif
<meta property="og:site_name" content="{{ $brand }}">
<meta property="og:type" content="{{ $type }}">
<meta property="og:title" content="{{ $fullTitle }}">
<meta property="og:description" content="{{ $desc }}">
<meta property="og:url" content="{{ $url }}">
<meta property="og:image" content="{{ $img }}">
@if (! $image || ($imageWidth && $imageHeight))
<meta property="og:image:width" content="{{ $image ? $imageWidth : 1200 }}">
<meta property="og:image:height" content="{{ $image ? $imageHeight : 630 }}">
@endif
<meta property="og:locale" content="en_PH">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $fullTitle }}">
<meta name="twitter:description" content="{{ $desc }}">
<meta name="twitter:image" content="{{ $img }}">
@unless ($noindex)
<script type="application/ld+json">{!! json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endunless
