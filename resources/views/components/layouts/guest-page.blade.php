@props(['title', 'brand' => null, 'description' => null, 'width' => 'max-w-2xl', 'fit' => false])
{{-- A page guests see before a meeting (join form, registration done, booking pages): the host's brand when their
     plan includes it (App\Support\JoinBrand: logo, name, colours, page style light | dark | brand), LemonJuice's look
     otherwise. Never in search. The content sits on a white card whatever the style.
     fit: the page is exactly the window's height and never scrolls: the logo and the footer stay, main is a flex
     column the page's card fills (max-h-full) and scrolls inside when it must (the booking page, the join form). Low windows
     (short: / shorter: / shortest:) get less space around it. --}}
@php
    $style = $brand['style'] ?? 'light';
    $primary = $brand['primary'] ?? '#FFD43B';
    $primaryInk = $brand['primaryInk'] ?? '#1C1D16';
    // --brand-text: the brand colour as text on the card. A light colour (lemon) would not read on white, so near-black
    // there; on the dark card the light colour reads and a dark one is lightened.
    $brandText = $primaryInk === '#FFFFFF' ? $primary : '#1C1D16';
    $brandTextDark = $primaryInk === '#FFFFFF' ? 'color-mix(in oklab, ' . $primary . ' 45%, #fff)' : $primary;
    $vars = '--brand: ' . $primary . '; --brand-ink: ' . $primaryInk . '; --brand-accent: ' . ($brand['accent'] ?? '#E67700') . '; --brand-accent-ink: ' . ($brand['accentInk'] ?? '#FFFFFF') . '; --brand-text: ' . $brandText . '; --brand-text-dark: ' . $brandTextDark . ';';
    $onDark = in_array($style, ['dark', 'brand'], true);
    $page = match ($style) {
        'dark' => 'bg-ink-950',
        'brand' => 'bg-(--brand)',
        default => 'bg-cream',
    };
    $headText = $style === 'brand' ? 'text-(--brand-ink)' : ($onDark ? 'text-white' : 'text-ink-900');
    // the visitor's light or dark look (App\Support\Theme) in the light style; a host's dark or brand style stays as chosen
    $theme = $style === 'light' ? \App\Support\Theme::choice() : 'light';
@endphp
<!DOCTYPE html>
<html lang="en-PH" @class(['h-full', 'dark' => $theme === 'dark']) data-theme="{{ $theme }}">
<head>
    @include('partials.head')
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}{{ $brand ? ' · ' . $brand['name'] : ' · LemonJuice.io' }}</title>
    @if ($description)<meta name="description" content="{{ $description }}">@endif
    {{ $head ?? '' }}
</head>
<body class="min-h-full {{ $page }}" style="{{ $vars }}">
    <div @class(['relative overflow-hidden', 'h-dvh' => $fit, 'min-h-screen' => ! $fit])>
        @if ($style === 'brand')
            <div class="pointer-events-none absolute -top-40 -right-32 size-[36rem] rounded-full bg-(--brand-accent) opacity-30 blur-3xl"></div>
        @elseif ($style === 'dark')
            <div class="pointer-events-none absolute -top-40 left-1/2 size-[40rem] -translate-x-1/2 rounded-full bg-(--brand) opacity-25 blur-3xl"></div>
        @else
            <div class="pointer-events-none absolute inset-x-0 top-0 h-[28rem] bg-linear-to-b from-(--brand)/12 via-(--brand)/5 to-transparent"></div>
        @endif

        <div class="relative mx-auto flex w-full {{ $width }} flex-col px-4 {{ $fit ? 'h-full py-4 sm:py-8 short:py-5 shorter:py-3' : 'min-h-screen py-8 sm:py-12 short:py-6 shorter:py-3' }} shortest:py-2">
            <header class="flex items-center justify-center gap-3 {{ $fit ? 'mb-3 shrink-0 sm:mb-6 short:mb-4 shorter:mb-3' : 'mb-6 sm:mb-8 short:mb-5 shorter:mb-3' }} shortest:mb-2">
                @if ($brand)
                    @if ($brand['logoUrl'])
                        <img src="{{ $brand['logoUrl'] }}" alt="{{ $brand['name'] }}" class="h-11 max-w-48 object-contain shortest:h-9">
                    @else
                        <span class="grid size-11 place-items-center rounded-2xl bg-(--brand) text-lg font-extrabold shortest:size-9 shortest:text-base text-(--brand-ink) ring-2 ring-white/40">{{ mb_strtoupper(mb_substr($brand['name'], 0, 1)) }}</span>
                    @endif
                    <span class="min-w-0">
                        <span class="block truncate text-lg font-extrabold tracking-tight {{ $headText }}">{{ $brand['name'] }}</span>
                        @if ($brand['tagline'])<span class="block truncate text-sm {{ $onDark ? 'opacity-75' : 'text-ink-500' }} {{ $headText }}">{{ $brand['tagline'] }}</span>@endif
                    </span>
                @else
                    <a href="{{ url('/') }}" aria-label="LemonJuice.io"><x-brand.logo :dark="$onDark" size="size-9" text="text-2xl" /></a>
                @endif
            </header>

            <main @class(['flex-1', 'flex min-h-0 flex-col' => $fit])>
                {{ $slot }}
            </main>

            <footer class="{{ $fit ? 'mt-3 shrink-0 sm:mt-6 short:mt-4 shorter:mt-3' : 'mt-10 short:mt-6 shorter:mt-4' }} shortest:mt-2 text-center text-xs {{ $onDark ? 'opacity-70' : 'text-ink-500' }} {{ $headText }}">
                Meetings by <a href="{{ url('/') }}" class="font-semibold underline-offset-2 hover:underline" target="_blank" rel="noopener">LemonJuice</a>
            </footer>
        </div>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
    {{ $scripts ?? '' }}
</body>
</html>
