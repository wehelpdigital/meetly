@props(['title' => 'Dashboard', 'heading' => null, 'subheading' => null, 'area' => null])
{{-- area: the menu item a page belongs to when its route name doesn't say so (a webinar's own page is meetings.show) --}}
@php
    $user = auth()->user();
    $plan = $user->currentPlan();
    $nav = [
        ['Dashboard', 'dashboard', 'layout-dashboard', 'dashboard'],
        ['Meetings', 'meetings.index', 'video', 'meetings.*'],
        ['Webinars', 'webinars.index', 'presentation', 'webinars.*'],
        ['Bookings', 'bookings.index', 'calendar-check', 'bookings.*'],
        ['Recordings', 'recordings.index', 'clapperboard', 'recordings.*'],
        ['Video editor', 'editor', 'scissors', 'editor'],
        ['Post calendar', 'posts.index', 'calendar-days', 'posts.*'],
        ['Decks', 'decks.index', 'gallery-horizontal-end', 'decks.*'],
        ['Products', 'products.index', 'shopping-bag', 'products.*'],
        ['Certificates', 'certificates.index', 'award', 'certificates.*'],
        ['Billing', 'billing.index', 'credit-card', 'billing.*'],
        ['Settings', 'settings.index', 'settings', 'settings.*|streaming.*|cloud.*'],
        ['Help & support', 'support.index', 'life-buoy', 'support.*'],
    ];
    $isIn = fn (string $pattern) => $area ? $pattern === $area . '.*' : request()->routeIs(...explode('|', $pattern));
    $initials = collect(explode(' ', trim($user->name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');
@endphp
<!DOCTYPE html>
<html lang="en-PH" class="h-full bg-ink-50">
<head>
    @include('partials.head')
    <x-seo :title="$title" noindex />
    {{ $head ?? '' }}
</head>
<body class="min-h-full bg-ink-50" x-data>
    <div class="min-h-full">
        {{-- Desktop sidebar --}}
        <aside class="fixed inset-y-0 left-0 z-30 hidden w-64 flex-col border-r border-ink-100 bg-white lg:flex">
            <div class="flex h-16 items-center px-5">
                <a href="{{ route('dashboard') }}" class="rounded-lg" aria-label="Meetly dashboard"><x-brand.logo size="size-8" text="text-xl" /></a>
            </div>
            <div class="px-4 pt-2 pb-4">
                <form method="POST" action="{{ route('meetings.instant') }}">
                    @csrf
                    <button type="submit" class="btn btn-primary w-full py-3"><x-lucide-video class="size-4" /> New meeting</button>
                </form>
            </div>
            <nav class="flex-1 space-y-1 overflow-y-auto px-3" aria-label="App">
                @foreach ($nav as [$label, $route, $icon, $pattern])
                    @php($active = $isIn($pattern))
                    <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif
                        class="group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold transition {{ $active ? 'bg-brand-50 text-brand-700' : 'text-ink-600 hover:bg-ink-50 hover:text-ink-900' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-5 {{ $active ? 'text-brand-600' : 'text-ink-400 group-hover:text-ink-600' }}" />
                        {{ $label }}
                    </a>
                @endforeach
            </nav>
            <div class="m-4 rounded-2xl bg-gradient-to-br from-brand-600 to-brand-800 p-4 text-white shadow-glow">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold tracking-wide text-white/75 uppercase">Your plan</span>
                    <span class="rounded-full bg-white/15 px-2 py-0.5 text-xs font-bold">{{ $plan['name'] }}</span>
                </div>
                <p class="mt-2 text-sm text-white/90">{{ \App\Support\Plans::peopleLabel((int) $plan['maxParticipants']) }}<br>{{ \App\Support\Plans::monthlyLabel((int) $plan['monthlyMinutes']) }}</p>
                @if ($user->planEndsAt())
                    <p class="mt-1 text-xs text-white/70">Renews by {{ $user->planEndsAt()->format('M j, Y') }}</p>
                @endif
                @if ($plan['key'] === 'free')
                    <a href="{{ route('billing.index') }}#plans" class="mt-3 inline-flex items-center gap-1 text-sm font-bold text-white hover:underline">Upgrade <x-lucide-arrow-right class="size-4" /></a>
                @else
                    <a href="{{ route('billing.index') }}#webinar-time" class="mt-3 inline-flex items-center gap-1 text-sm font-bold text-white hover:underline">Buy webinar time <x-lucide-arrow-right class="size-4" /></a>
                @endif
            </div>
        </aside>

        <div class="lg:pl-64">
            {{-- Top bar --}}
            <header class="sticky top-0 z-20 border-b border-ink-100 bg-white/85 backdrop-blur-xl">
                <div class="flex h-16 items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
                    <a href="{{ route('dashboard') }}" class="rounded-lg lg:hidden" aria-label="Meetly dashboard"><x-brand.logo size="size-8" text="text-xl" /></a>
                    <div class="hidden min-w-0 lg:block">
                        <p class="truncate text-sm font-semibold text-ink-500">{{ $title }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <a href="{{ route('join') }}" class="btn btn-ghost hidden sm:inline-flex"><x-lucide-log-in class="size-4" /> Join</a>
                        <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                            <button type="button" class="flex items-center gap-2 rounded-full p-0.5 pr-2 hover:bg-ink-100" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="menu" aria-label="Account menu">
                                @if ($user->avatarUrl())
                                    <img src="{{ $user->avatarUrl() }}" alt="" class="size-9 rounded-full object-cover">
                                @else
                                    <span class="grid size-9 place-items-center rounded-full bg-brand-100 text-sm font-bold text-brand-700">{{ $initials }}</span>
                                @endif
                                <x-lucide-chevron-down class="hidden size-4 text-ink-500 sm:block" />
                            </button>
                            <div x-show="open" x-cloak x-transition.origin.top.right role="menu"
                                class="absolute right-0 mt-2 w-64 rounded-2xl bg-white p-2 shadow-lift ring-1 ring-ink-100">
                                <div class="px-3 py-2">
                                    <p class="truncate text-sm font-bold text-ink-900">{{ $user->name }}</p>
                                    <p class="truncate text-xs text-ink-500">{{ $user->email }}</p>
                                </div>
                                <div class="my-1 border-t border-ink-100"></div>
                                <a href="{{ route('settings.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50" role="menuitem"><x-lucide-user class="size-4" /> Profile & settings</a>
                                <a href="{{ route('bookings.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50 lg:hidden" role="menuitem"><x-lucide-calendar-check class="size-4" /> Bookings</a>
                                <a href="{{ route('posts.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50 lg:hidden" role="menuitem"><x-lucide-calendar-days class="size-4" /> Post calendar</a>
                                <a href="{{ route('decks.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50 lg:hidden" role="menuitem"><x-lucide-gallery-horizontal-end class="size-4" /> Decks</a>
                                <a href="{{ route('certificates.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50 lg:hidden" role="menuitem"><x-lucide-award class="size-4" /> Certificates</a>
                                <a href="{{ route('billing.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50" role="menuitem"><x-lucide-credit-card class="size-4" /> Plan & billing</a>
                                <a href="{{ route('support.index') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50" role="menuitem"><x-lucide-life-buoy class="size-4" /> Help & support</a>
                                @if ($user->isAdmin())
                                    <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50" role="menuitem"><x-lucide-shield-check class="size-4" /> Admin</a>
                                @endif
                                <a href="{{ route('home') }}" class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-ink-700 hover:bg-ink-50" role="menuitem"><x-lucide-globe class="size-4" /> Meetly website</a>
                                <div class="my-1 border-t border-ink-100"></div>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-red-600 hover:bg-red-50" role="menuitem"><x-lucide-log-out class="size-4" /> Log out</button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </header>

            <main class="px-4 pt-6 pb-28 sm:px-6 lg:px-8 lg:pt-8 lg:pb-12">
                @if ($heading || isset($actions))
                    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between lg:mb-8">
                        <div class="min-w-0">
                            @if ($heading)<h1 class="text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">{{ $heading }}</h1>@endif
                            @if ($subheading)<p class="mt-1 text-sm text-ink-600 sm:text-base">{{ $subheading }}</p>@endif
                        </div>
                        @isset($actions)<div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>@endisset
                    </div>
                @endif
                @if ($user->isSuspended())
                    <div class="mb-6 flex items-start gap-3 rounded-2xl bg-red-50 p-4 text-sm text-red-800 ring-1 ring-red-200">
                        <x-lucide-shield-alert class="mt-0.5 size-5 shrink-0" />
                        <p><strong>Your account is on hold.</strong> You can't host meetings right now. Please <a href="{{ route('support.index') }}" class="font-bold underline">contact support</a>.</p>
                    </div>
                @endif
                {{ $slot }}
            </main>
        </div>

        {{-- Phone bottom bar --}}
        <nav class="fixed inset-x-0 bottom-0 z-30 border-t border-ink-100 bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur-xl lg:hidden" aria-label="App">
            <div class="mx-auto grid max-w-lg grid-cols-5 items-end px-2">
                @foreach ([['Meetings', 'meetings.index', 'video', 'meetings.*'], ['Webinars', 'webinars.index', 'presentation', 'webinars.*']] as [$label, $route, $icon, $pattern])
                    <a href="{{ route($route) }}" class="flex flex-col items-center gap-1 py-2.5 text-[11px] font-semibold {{ $isIn($pattern) ? 'text-brand-700' : 'text-ink-500' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-6" />{{ $label }}
                    </a>
                @endforeach
                <form method="POST" action="{{ route('meetings.instant') }}" class="flex justify-center">
                    @csrf
                    <button type="submit" class="-mt-5 grid size-14 place-items-center rounded-2xl bg-brand-600 text-white shadow-glow" aria-label="New meeting"><x-lucide-plus class="size-7" /></button>
                </form>
                @foreach ([['Recordings', 'recordings.index', 'clapperboard', 'recordings.*'], ['Account', 'settings.index', 'circle-user-round', 'settings.*|streaming.*|cloud.*|billing.*|support.*|bookings.*|products.*|posts.*|certificates.*|decks.*']] as [$label, $route, $icon, $pattern])
                    <a href="{{ route($route) }}" class="flex flex-col items-center gap-1 py-2.5 text-[11px] font-semibold {{ $isIn($pattern) ? 'text-brand-700' : 'text-ink-500' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-6" />{{ $label }}
                    </a>
                @endforeach
            </div>
        </nav>
    </div>
    <x-ui.toasts />
    <x-ui.confirm />
    {{ $scripts ?? '' }}
</body>
</html>
