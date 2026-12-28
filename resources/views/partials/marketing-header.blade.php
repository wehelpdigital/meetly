@php
    $links = [
        ['Features', route('features'), 'features'],
        ['Live Studio', route('studio'), 'studio'],
        ['Pricing', route('pricing'), 'pricing'],
        ['Compare', route('compare'), 'compare'],
        ['Use cases', route('use-cases'), 'use-cases'],
    ];
@endphp
{{-- At the top of the page a white rounded bar a little away from the edges; once the page scrolls, a bar the
     full width of the window, flush with the top (the links stay where they were) --}}
<header x-data="{ scrolled: false }" x-init="scrolled = window.scrollY > 8" x-on:scroll.window="scrolled = window.scrollY > 8"
    class="sticky top-0 z-40 px-3 pt-3 transition-[padding] duration-200 sm:px-5" :class="scrolled && 'pt-0!'">
    <div class="pointer-events-none absolute inset-0 border-b border-ink-100 bg-white/90 shadow-soft backdrop-blur-xl transition-opacity duration-200" style="opacity: 0" :style="{ opacity: scrolled ? 1 : 0 }" aria-hidden="true" data-header-bar></div>
    <nav class="relative mx-auto flex h-14 max-w-6xl items-center justify-between gap-6 rounded-full pr-2 pl-4 ring-1 transition duration-200 lg:h-16 lg:pl-5"
        :class="scrolled ? 'ring-transparent' : 'bg-white/60 ring-ink-100/70 backdrop-blur'" aria-label="Main">
        <a href="{{ route('home') }}" class="rounded-lg" aria-label="LemonJuice.io home">
            <x-brand.logo size="size-8" text="text-xl" />
        </a>
        <ul class="hidden items-center gap-0.5 lg:flex">
            @foreach ($links as [$label, $href, $name])
                <li><a href="{{ $href }}" @if (request()->routeIs($name)) aria-current="page" @endif class="rounded-full px-3.5 py-2 text-sm font-semibold transition {{ request()->routeIs($name) ? 'bg-lemon-200 text-ink-950' : 'text-ink-700 hover:bg-ink-50 hover:text-ink-950' }}">{{ $label }}</a></li>
            @endforeach
        </ul>
        <div class="hidden items-center gap-1 lg:flex">
            <x-ui.theme-toggle />
            @auth
                <x-ui.button variant="primary" :href="route('dashboard')" icon="layout-dashboard" class="rounded-full">Open dashboard</x-ui.button>
            @else
                <a href="{{ route('join') }}" class="rounded-full px-3 py-2 text-sm font-semibold text-ink-700 hover:text-ink-950">Join a meeting</a>
                <a href="{{ route('login') }}" class="rounded-full px-3 py-2 text-sm font-semibold text-ink-700 hover:text-ink-950">Log in</a>
                <x-ui.button variant="primary" :href="route('register')" class="rounded-full">Start free</x-ui.button>
            @endauth
        </div>
        {{-- the phone's menu opens as a window (site-menu, after the header: its blur would hold it in) --}}
        <div class="flex items-center gap-1 lg:hidden">
            <x-ui.theme-toggle />
            <button type="button" class="grid size-10 place-items-center rounded-full bg-ink-900 text-cream" x-on:click="$dispatch('open-modal', 'site-menu')" aria-haspopup="dialog" aria-label="Menu">
                <x-lucide-menu class="size-5" />
            </button>
        </div>
    </nav>
</header>
<div class="lg:hidden">
    <x-ui.modal name="site-menu" title="Menu" max-width="sm:max-w-sm">
        <nav class="flex flex-col gap-1" aria-label="Main">
            @foreach ($links as [$label, $href, $name])
                <a href="{{ $href }}" @if (request()->routeIs($name)) aria-current="page" @endif class="rounded-2xl px-3 py-3 text-base font-semibold {{ request()->routeIs($name) ? 'bg-lemon-200 text-ink-950' : 'text-ink-800 hover:bg-ink-50' }}">{{ $label }}</a>
            @endforeach
            <a href="{{ route('join') }}" class="rounded-2xl px-3 py-3 text-base font-semibold text-ink-800 hover:bg-ink-50">Join a meeting</a>
        </nav>
        <p class="mt-4 mb-1.5 text-xs font-bold tracking-wide text-ink-500 uppercase">Look</p>
        <x-ui.theme-picker />
        <div class="mt-4 grid grid-cols-2 gap-3">
            @auth
                <x-ui.button variant="primary" :href="route('dashboard')" class="col-span-2">Open dashboard</x-ui.button>
            @else
                <x-ui.button variant="light" :href="route('login')">Log in</x-ui.button>
                <x-ui.button variant="primary" :href="route('register')">Start free</x-ui.button>
            @endauth
        </div>
    </x-ui.modal>
</div>
