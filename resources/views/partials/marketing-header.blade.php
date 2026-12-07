@php
    $links = [
        ['Features', route('features'), 'features'],
        ['Live Studio', route('studio'), 'studio'],
        ['Pricing', route('pricing'), 'pricing'],
        ['Compare', route('compare'), 'compare'],
        ['Use cases', route('use-cases'), 'use-cases'],
    ];
@endphp
<header x-data="{ open: false, scrolled: false }" x-on:scroll.window="scrolled = window.scrollY > 8"
    class="sticky top-0 z-40 transition-colors duration-200"
    :class="scrolled || open ? 'bg-white/90 shadow-[0_1px_0_rgb(15_16_36/0.06)] backdrop-blur-xl' : 'bg-white/0'">
    <nav class="container-page flex h-16 items-center justify-between gap-6 lg:h-[4.5rem]" aria-label="Main">
        <a href="{{ route('home') }}" class="rounded-lg" aria-label="Meetly home">
            <x-brand.logo />
        </a>
        <ul class="hidden items-center gap-1 lg:flex">
            @foreach ($links as [$label, $href, $name])
                <li><a href="{{ $href }}" @if (request()->routeIs($name)) aria-current="page" @endif class="rounded-lg px-3 py-2 text-sm font-semibold {{ request()->routeIs($name) ? 'text-brand-700' : 'text-ink-700 hover:text-ink-900' }}">{{ $label }}</a></li>
            @endforeach
        </ul>
        <div class="hidden items-center gap-2 lg:flex">
            @auth
                <x-ui.button variant="primary" :href="route('dashboard')" icon="layout-dashboard">Open dashboard</x-ui.button>
            @else
                <a href="{{ route('join') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-ink-700 hover:text-ink-900">Join a meeting</a>
                <a href="{{ route('login') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-ink-700 hover:text-ink-900">Log in</a>
                <x-ui.button variant="primary" :href="route('register')">Start free</x-ui.button>
            @endauth
        </div>
        <button type="button" class="-mr-2 rounded-xl p-2 text-ink-800 lg:hidden" x-on:click="open = !open" :aria-expanded="open" aria-controls="mobile-nav" aria-label="Menu">
            <x-lucide-menu class="size-6" x-show="!open" />
            <x-lucide-x class="size-6" x-show="open" x-cloak />
        </button>
    </nav>
    <div id="mobile-nav" x-show="open" x-collapse x-cloak class="border-t border-ink-100 bg-white lg:hidden">
        <div class="container-page flex flex-col gap-1 py-4">
            @foreach ($links as [$label, $href, $name])
                <a href="{{ $href }}" @if (request()->routeIs($name)) aria-current="page" @endif class="rounded-xl px-3 py-3 text-base font-semibold {{ request()->routeIs($name) ? 'bg-brand-50 text-brand-700' : 'text-ink-800 hover:bg-ink-50' }}">{{ $label }}</a>
            @endforeach
            <a href="{{ route('join') }}" class="rounded-xl px-3 py-3 text-base font-semibold text-ink-800 hover:bg-ink-50">Join a meeting</a>
            <div class="mt-3 grid grid-cols-2 gap-3">
                @auth
                    <x-ui.button variant="primary" :href="route('dashboard')" class="col-span-2">Open dashboard</x-ui.button>
                @else
                    <x-ui.button variant="light" :href="route('login')">Log in</x-ui.button>
                    <x-ui.button variant="primary" :href="route('register')">Start free</x-ui.button>
                @endauth
            </div>
        </div>
    </div>
</header>
