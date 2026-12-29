@props(['title' => 'Admin', 'heading' => null, 'subheading' => null])
@php
    $admin = auth()->user();
    $nav = [
        ['Dashboard', 'admin.dashboard', 'layout-dashboard', ['admin.dashboard']],
        ['Clients', 'admin.clients.index', 'users', ['admin.clients.*']],
        ['Subscriptions', 'admin.subscriptions', 'repeat', ['admin.subscriptions']],
        ['Orders', 'admin.orders.index', 'receipt', ['admin.orders.*']],
        ['Sales report', 'admin.sales', 'chart-column', ['admin.sales', 'admin.sales.*']],
        ['Support tickets', 'admin.tickets.index', 'life-buoy', ['admin.tickets.*']],
        ['Cloud saving', 'admin.cloud.index', 'cloud-upload', ['admin.cloud.*']],
        ['Admins', 'admin.admins.index', 'shield-check', ['admin.admins.*']],
        ['Audit log', 'admin.audit', 'scroll-text', ['admin.audit']],
    ];
    $initials = collect(explode(' ', trim($admin->name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');
@endphp
<!DOCTYPE html>
<html lang="en-PH" @class(['h-full bg-cream', 'dark' => \App\Support\Theme::isDark()]) data-theme="{{ \App\Support\Theme::choice() }}">
<head>
    @include('partials.head')
    <x-seo :title="$title . ' · LemonJuice.io admin'" noindex />
    {{ $head ?? '' }}
</head>
<body class="min-h-full bg-cream" x-data="{ menu: false }" x-on:keydown.escape.window="menu = false">
    <div class="min-h-full">
        {{-- Sidebar: fixed on desktop, a drawer on phones and tablets --}}
        <div x-show="menu" x-cloak x-transition.opacity class="fixed inset-0 z-40 bg-ink-950/60 backdrop-blur-sm lg:hidden" x-on:click="menu = false"></div>
        {{-- closed on a phone it is hidden as well as out of sight, so the keyboard does not walk through it --}}
        <aside id="admin-nav" class="fixed inset-y-0 left-0 z-50 flex w-72 -translate-x-full flex-col bg-ink-900 text-white transition-[translate,visibility] duration-200 lg:z-30 lg:w-64 lg:translate-x-0"
            :class="menu ? 'translate-x-0' : 'max-lg:invisible'" aria-label="Admin">
            <div class="flex h-16 items-center justify-between gap-2 px-5">
                <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2 rounded-lg" aria-label="LemonJuice.io admin home">
                    <x-brand.logo dark size="size-8" text="text-xl" />
                    <span class="rounded-full bg-accent-500 px-2 py-0.5 text-[11px] font-bold tracking-wide text-ink-950 uppercase">Admin</span>
                </a>
                <button type="button" class="rounded-lg p-1.5 text-white/70 hover:bg-white/10 hover:text-white lg:hidden" x-on:click="menu = false" aria-label="Close menu"><x-lucide-x class="size-5" /></button>
            </div>
            <nav class="mt-2 flex-1 space-y-1 overflow-y-auto px-3" x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' })">
                @foreach ($nav as [$label, $route, $icon, $patterns])
                    @php($active = request()->routeIs(...$patterns))
                    <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif
                        class="group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold transition {{ $active ? 'bg-lemon-400 text-ink-950' : 'text-white/65 hover:bg-white/5 hover:text-white' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-5 {{ $active ? 'text-ink-950' : 'text-white/45 group-hover:text-lemon-300' }}" />
                        {{ $label }}
                    </a>
                @endforeach
            </nav>
            <div class="m-3 rounded-2xl bg-white/5 p-3 ring-1 ring-white/10">
                <div class="flex items-center gap-3">
                    <span class="grid size-9 shrink-0 place-items-center rounded-full bg-lemon-400 text-sm font-bold text-ink-950">{{ $initials }}</span>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-bold">{{ $admin->name }}</p>
                        <p class="truncate text-xs text-white/55">{{ $admin->email }}</p>
                    </div>
                </div>
                <a href="{{ route('dashboard') }}" class="mt-3 flex items-center justify-center gap-2 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold hover:bg-white/15"><x-lucide-arrow-left class="size-4" /> Back to the app</a>
            </div>
        </aside>

        <div class="lg:pl-64">
            <header class="sticky top-0 z-20 border-b border-ink-100 bg-white/85 backdrop-blur-xl">
                <div class="flex h-16 items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
                    <div class="flex min-w-0 items-center gap-2">
                        <button type="button" class="-ml-1.5 rounded-lg p-2 text-ink-700 hover:bg-ink-100 lg:hidden" x-on:click="menu = true" :aria-expanded="menu" aria-controls="admin-nav" aria-label="Open menu"><x-lucide-menu class="size-6" /></button>
                        <p class="truncate text-sm font-semibold text-ink-500"><span class="hidden sm:inline">Admin · </span>{{ $title }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <a href="{{ route('admin.clients.index') }}" class="btn btn-ghost hidden sm:inline-flex" aria-label="Find a client"><x-lucide-search class="size-4" /> Find a client</a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="btn btn-light btn-sm"><x-lucide-log-out class="size-4" /> <span class="hidden sm:inline">Log out</span></button>
                        </form>
                    </div>
                </div>
            </header>

            <main class="px-4 pt-6 pb-16 sm:px-6 lg:px-8 lg:pt-8">
                @if ($heading || isset($actions))
                    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between lg:mb-8">
                        <div class="min-w-0">
                            @if ($heading)<h1 class="text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">{{ $heading }}</h1>@endif
                            @if ($subheading)<p class="mt-1 text-sm text-ink-600 sm:text-base">{{ $subheading }}</p>@endif
                        </div>
                        @isset($actions)<div class="flex flex-wrap items-center gap-2 sm:max-w-[65%] sm:shrink-0 sm:justify-end">{{ $actions }}</div>@endisset
                    </div>
                @endif
                {{ $slot }}
            </main>
        </div>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
    {{ $scripts ?? '' }}
</body>
</html>
