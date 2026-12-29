{{-- Shared error page: works without a session (no CSRF token, no auth lookups: the look comes from the lj_theme cookie alone). --}}
@php($theme = \App\Support\Theme::cookieChoice())
<!DOCTYPE html>
<html lang="en-PH" @class(['h-full', 'dark' => $theme === 'dark']) data-theme="{{ $theme }}">
<head>
    <meta charset="utf-8">
    <script>(function(){var d=document.documentElement,m=window.matchMedia&&matchMedia("(prefers-color-scheme: dark)");if(d.getAttribute("data-theme")==="system"&&m&&m.matches)d.classList.add("dark");})();</script>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#FFD43B">
    <title>{{ $title }} · LemonJuice.io</title>
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ \App\Services\Media\MediaStorage::versioned('favicon.ico') }}" sizes="32x32">
    @fonts(['outfit', 'salted-lemons'])
    @vite(['resources/css/app.css'])
</head>
<body class="flex min-h-full flex-col bg-cream">
    <header class="container-page flex h-16 items-center">
        <a href="{{ url('/') }}" aria-label="LemonJuice.io home"><x-brand.logo size="size-8" text="text-xl" /></a>
    </header>
    <main class="container-page flex flex-1 items-center py-12">
        <div class="relative mx-auto max-w-xl text-center">
            <div class="pointer-events-none absolute -top-24 left-1/2 -z-10 size-72 -translate-x-1/2 rounded-full bg-lemon-300/60 blur-3xl dark:bg-lemon-300/15"></div>
            <p class="text-7xl font-extrabold tracking-tight sm:text-8xl"><span class="text-gradient">{{ $code }}</span></p>
            <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">{{ $title }}</h1>
            <p class="mt-3 text-ink-600">{{ $message }}</p>
            <div class="mt-8 flex flex-wrap justify-center gap-3">
                <a href="{{ url('/') }}" class="btn btn-primary">Go to the home page</a>
                <button type="button" onclick="history.length > 1 ? history.back() : location.assign('/')" class="btn btn-light">Go back</button>
            </div>
        </div>
    </main>
    <footer class="container-page py-6 text-center text-sm text-ink-500">Need help? <a class="font-semibold text-brand-700 hover:underline" href="mailto:{{ config('meetly.support_email') }}">{{ config('meetly.support_email') }}</a></footer>
</body>
</html>
