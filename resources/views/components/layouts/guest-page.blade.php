@props(['title', 'brand' => null, 'description' => null, 'width' => 'max-w-2xl'])
{{-- A page guests see before a meeting (join form, registration done, booking pages): the host's brand when their
     plan includes it (App\Support\JoinBrand: logo, name, colours, page style light | dark | brand), Meetly's look
     otherwise. Never in search. The content sits on a white card whatever the style. --}}
@php
    $style = $brand['style'] ?? 'light';
    $primary = $brand['primary'] ?? '#5B45F2';
    $vars = '--brand: ' . $primary . '; --brand-ink: ' . ($brand['primaryInk'] ?? '#FFFFFF') . '; --brand-accent: ' . ($brand['accent'] ?? '#FF5C4D') . '; --brand-accent-ink: ' . ($brand['accentInk'] ?? '#FFFFFF') . ';';
    $onDark = in_array($style, ['dark', 'brand'], true);
    $page = match ($style) {
        'dark' => 'bg-ink-950',
        'brand' => 'bg-(--brand)',
        default => 'bg-ink-50',
    };
    $headText = $style === 'brand' ? 'text-(--brand-ink)' : ($onDark ? 'text-white' : 'text-ink-900');
@endphp
<!DOCTYPE html>
<html lang="en-PH" class="h-full">
<head>
    @include('partials.head')
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}{{ $brand ? ' · ' . $brand['name'] : ' · Meetly' }}</title>
    @if ($description)<meta name="description" content="{{ $description }}">@endif
    {{ $head ?? '' }}
</head>
<body class="min-h-full {{ $page }}" style="{{ $vars }}">
    <div class="relative min-h-screen overflow-hidden">
        @if ($style === 'brand')
            <div class="pointer-events-none absolute -top-40 -right-32 size-[36rem] rounded-full bg-(--brand-accent) opacity-30 blur-3xl"></div>
        @elseif ($style === 'dark')
            <div class="pointer-events-none absolute -top-40 left-1/2 size-[40rem] -translate-x-1/2 rounded-full bg-(--brand) opacity-25 blur-3xl"></div>
        @else
            <div class="pointer-events-none absolute inset-x-0 top-0 h-[28rem] bg-linear-to-b from-(--brand)/12 via-(--brand)/5 to-transparent"></div>
        @endif

        <div class="relative mx-auto flex min-h-screen w-full {{ $width }} flex-col px-4 py-8 sm:py-12">
            <header class="mb-6 flex items-center justify-center gap-3 sm:mb-8">
                @if ($brand)
                    @if ($brand['logoUrl'])
                        <img src="{{ $brand['logoUrl'] }}" alt="{{ $brand['name'] }}" class="h-11 max-w-48 object-contain">
                    @else
                        <span class="grid size-11 place-items-center rounded-2xl bg-(--brand) text-lg font-extrabold text-(--brand-ink) ring-2 ring-white/40">{{ mb_strtoupper(mb_substr($brand['name'], 0, 1)) }}</span>
                    @endif
                    <span class="min-w-0">
                        <span class="block truncate text-lg font-extrabold tracking-tight {{ $headText }}">{{ $brand['name'] }}</span>
                        @if ($brand['tagline'])<span class="block truncate text-sm {{ $onDark ? 'opacity-75' : 'text-ink-500' }} {{ $headText }}">{{ $brand['tagline'] }}</span>@endif
                    </span>
                @else
                    <a href="{{ url('/') }}" aria-label="Meetly"><x-brand.logo :dark="$onDark" size="size-9" text="text-2xl" /></a>
                @endif
            </header>

            <main class="flex-1">
                {{ $slot }}
            </main>

            <footer class="mt-10 text-center text-xs {{ $onDark ? 'opacity-70' : 'text-ink-500' }} {{ $headText }}">
                Meetings by <a href="{{ url('/') }}" class="font-semibold underline-offset-2 hover:underline" target="_blank" rel="noopener">Meetly</a>
            </footer>
        </div>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
    {{ $scripts ?? '' }}
</body>
</html>
