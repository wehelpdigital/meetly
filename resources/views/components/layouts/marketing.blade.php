@props([
    'title' => null,
    'description' => null,
    'canonical' => null,
    'image' => null,
    'noindex' => false,
    'schema' => [],
    'headerDark' => false,
])
<!DOCTYPE html>
<html lang="en-PH" @class(['scroll-pt-24', 'dark' => \App\Support\Theme::isDark()]) data-theme="{{ \App\Support\Theme::choice() }}">
<head>
    @include('partials.head', ['headingFont' => true])
    <x-seo :title="$title" :description="$description" :canonical="$canonical" :image="$image" :noindex="$noindex" :schema="$schema" />
    {{ $head ?? '' }}
</head>
<body class="min-h-screen bg-cream">
    <a href="#main" class="sr-only z-[70] rounded-lg bg-lemon-400 px-4 py-2 font-semibold text-ink-950 focus:not-sr-only focus:fixed focus:top-3 focus:left-3">Skip to content</a>

    @include('partials.marketing-header', ['dark' => $headerDark])

    <main id="main">
        {{ $slot }}
    </main>

    @include('partials.marketing-footer')

    <x-ui.toasts />
    <x-ui.confirm />
</body>
</html>
