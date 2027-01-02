@props(['title' => 'Dashboard', 'heading' => null, 'subheading' => null, 'area' => null, 'fill' => false, 'bare' => false])
{{-- area: the menu item a page belongs to when its route name doesn't say so (a webinar's own page is meetings.show) --}}
{{-- fill: the page is one thing filling the space beside the menu and under the top bar, with no padding and no
     page scroll (app/editor-frame: an editor) --}}
{{-- bare: the page alone, without the menu, the top bar or its heading (a step of setting a meeting up, in the
     window over its start screen: meet.manage with ?frame=1) --}}
{{-- importmap (slot): a page's <script type="importmap">, put before the bundle's modules (the converter's) --}}
@php
    // team accounts: $person is who is signed in; while they work in a team ($team), the account (its plan, its
    // meetings…) is the team owner's and the menu shows only what the owner gave them (App\Http\Middleware\ActInTeam)
    $teamContext = app(\App\Services\Teams\TeamContext::class);
    $person = $teamContext->person();
    $team = $teamContext->team();
    $user = $team ? $team->owner : auth()->user();
    $plan = $user->currentPlan();
    $workspaces = app(\App\Services\Teams\Teams::class)->workspaces($person);
    // label, route, icon, active pattern, the team section it needs (own: the owner's alone; null: everyone)
    $nav = array_values(array_filter([
        ['Dashboard', 'dashboard', 'layout-dashboard', 'dashboard', null],
        ['Meetings', 'meetings.index', 'video', 'meetings.*', 'meetings'],
        ['Webinars', 'webinars.index', 'presentation', 'webinars.*', 'meetings'],
        ['Bookings', 'bookings.index', 'calendar-check', 'bookings.*', 'bookings'],
        ['Contacts', 'contacts.index', 'contact-round', 'contacts.*', 'contacts'],
        ['Recordings', 'recordings.index', 'clapperboard', 'recordings.*', 'recordings'],
        ['Video editor', 'editor', 'scissors', 'editor', 'editor'],
        ['Video converter', 'converter', 'file-video', 'converter', 'editor'],
        ['Sound editor', 'sounds.editor', 'audio-waveform', 'sounds.*', 'editor'],
        ['Post calendar', 'posts.index', 'calendar-days', 'posts.*', 'posts'],
        ['Decks', 'decks.index', 'gallery-horizontal-end', 'decks.*', 'decks'],
        ['Products', 'products.index', 'shopping-bag', 'products.*', 'products'],
        ['Certificates', 'certificates.index', 'award', 'certificates.*', 'certificates'],
        ['Team', 'team.index', 'users-round', 'team.*', 'own'],
        ['Billing', 'billing.index', 'credit-card', 'billing.*', 'own'],
        ['Settings', 'settings.index', 'settings', 'settings.*|streaming.*|cloud.*', 'own'],
        ['Help & support', 'support.index', 'life-buoy', 'support.*', null],
    ], fn (array $item) => $item[4] === null || ($team ? $item[4] !== 'own' && $teamContext->may($item[4]) : true)));
    $may = fn (?string $section) => $section === null || ($team ? $section !== 'own' && $teamContext->may($section) : true);
    $isIn = fn (string $pattern) => $area ? $pattern === $area . '.*' : request()->routeIs(...explode('|', $pattern));
    $initialsOf = fn (string $name) => collect(explode(' ', trim($name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');
    $initials = $initialsOf($person->name);
@endphp
<!DOCTYPE html>
<html lang="en-PH" @class(['h-full bg-cream', 'dark' => \App\Support\Theme::isDark()]) data-theme="{{ \App\Support\Theme::choice() }}">
<head>
    @include('partials.head', ['importMap' => $importmap ?? null])
    <x-seo :title="$title" noindex />
    {{ $head ?? '' }}
</head>
<body class="min-h-full bg-cream" x-data>
    @if ($bare)
    <main class="px-3 pt-4 pb-8 sm:px-6 sm:pt-6">
        {{ $slot }}
    </main>
    @else
    <div class="min-h-full">
        {{-- Desktop sidebar: a dark rail floating beside the page, the lemon marking where you are --}}
        <aside class="fixed inset-y-3 left-3 z-30 hidden w-64 flex-col overflow-hidden rounded-[1.75rem] bg-ink-900 text-ink-100 shadow-lift lg:flex">
            <div class="flex h-16 items-center px-5">
                <a href="{{ route('dashboard') }}" class="rounded-lg" aria-label="LemonJuice.io dashboard"><x-brand.logo dark size="size-8" text="text-xl" /></a>
            </div>
            @if ($team || $workspaces->isNotEmpty())
                {{-- which account they work in: their own or a team's (the switch opens in the account's window) --}}
                <div class="px-4 pt-1">
                    <button type="button" class="flex w-full items-center gap-3 rounded-2xl bg-white/6 px-3 py-2.5 text-left ring-1 ring-white/10 hover:bg-white/10" x-on:click="$dispatch('open-modal', 'account-menu')" data-workspace-switcher>
                        <span @class(['grid size-8 shrink-0 place-items-center rounded-xl text-xs font-bold', 'bg-lemon-400 text-ink-950' => $team, 'bg-white/10 text-lemon-300' => ! $team])>{{ $initialsOf($team ? $team->name : $person->name) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[11px] font-semibold tracking-wide text-ink-400 uppercase">{{ $team ? 'Working in' : 'Your own account' }}</span>
                            <span class="block truncate text-sm font-bold text-white">{{ $team ? $team->name : $person->name }}</span>
                        </span>
                        <x-lucide-chevrons-up-down class="size-4 shrink-0 text-ink-400" />
                    </button>
                </div>
            @endif
            @if ($may('meetings'))
                <div class="px-4 pt-2 pb-4">
                    <form method="POST" action="{{ route('meetings.instant') }}">
                        @csrf
                        <button type="submit" class="btn btn-primary w-full py-3"><x-lucide-video class="size-4" /> New meeting</button>
                    </form>
                </div>
            @else
                <div class="pb-3"></div>
            @endif
            {{-- on a short screen the list scrolls: it starts with the page you are on in sight --}}
            <nav class="flex-1 space-y-0.5 overflow-y-auto px-3 [scrollbar-color:var(--color-ink-700)_transparent]" aria-label="App" x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' })">
                @foreach ($nav as $item)
                    @php([$label, $route, $icon, $pattern] = $item)
                    @php($active = $isIn($pattern))
                    <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif
                        class="group flex items-center gap-3 rounded-2xl px-3 py-2.5 text-sm font-semibold transition {{ $active ? 'bg-lemon-400 text-ink-950' : 'text-ink-200 hover:bg-white/6 hover:text-white' }}">
                        <x-dynamic-component :component="'lucide-' . $icon" class="size-5 {{ $active ? 'text-ink-950' : 'text-ink-400 group-hover:text-lemon-300' }}" />
                        {{ $label }}
                    </a>
                @endforeach
            </nav>
            <div class="m-3 rounded-3xl bg-white/6 p-4 ring-1 ring-white/10">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold tracking-wide text-lemon-300 uppercase">{{ $team ? 'The team’s plan' : 'Your plan' }}</span>
                    <span class="rounded-full bg-lemon-400 px-2 py-0.5 text-xs font-bold text-ink-950">{{ $plan['name'] }}</span>
                </div>
                <p class="mt-2 text-sm text-ink-100">{{ \App\Support\Plans::peopleLabel((int) $plan['maxParticipants']) }}<br>{{ \App\Support\Plans::monthlyLabel((int) $plan['monthlyMinutes']) }}</p>
                @if ($user->planEndsAt() && ! $team)
                    <p class="mt-1 text-xs text-ink-300">Renews by {{ $user->planEndsAt()->format('M j, Y') }}</p>
                @endif
                @if ($team)
                    <p class="mt-1 text-xs text-ink-300">{{ $team->owner->name }}’s account</p>
                @elseif ($plan['key'] === 'free')
                    <a href="{{ route('billing.index') }}#plans" class="mt-3 inline-flex items-center gap-1 text-sm font-bold text-lemon-300 hover:underline">Upgrade <x-lucide-arrow-right class="size-4" /></a>
                @else
                    <a href="{{ route('billing.index') }}#webinar-time" class="mt-3 inline-flex items-center gap-1 text-sm font-bold text-lemon-300 hover:underline">Buy webinar time <x-lucide-arrow-right class="size-4" /></a>
                @endif
            </div>
        </aside>

        <div @class(['lg:pl-[17.5rem]', 'flex h-dvh flex-col' => $fill])>
            {{-- Top bar --}}
            <header class="sticky top-0 z-20 border-b border-ink-100/80 bg-cream/85 backdrop-blur-xl lg:border-transparent">
                <div class="flex h-16 items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
                    <a href="{{ route('dashboard') }}" class="rounded-lg lg:hidden" aria-label="LemonJuice.io dashboard"><x-brand.logo size="size-8" text="text-xl" /></a>
                    <div class="hidden min-w-0 lg:block">
                        <p class="truncate text-sm font-semibold text-ink-500">{{ $title }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <a href="{{ route('join') }}" class="btn btn-ghost hidden sm:inline-flex"><x-lucide-log-in class="size-4" /> Join</a>
                        {{-- the account's menu opens as a window (account-menu, at the end of the page: the blurred top bar would hold it in) --}}
                        <button type="button" class="flex items-center gap-2 rounded-full bg-white p-0.5 pr-2 ring-1 ring-ink-100 hover:ring-ink-200" x-on:click="$dispatch('open-modal', 'account-menu')" aria-haspopup="dialog" aria-label="Account menu">
                            @if ($person->avatarUrl())
                                <img src="{{ $person->avatarUrl() }}" alt="" class="size-9 rounded-full object-cover">
                            @else
                                <span class="grid size-9 place-items-center rounded-full bg-lemon-300 text-sm font-bold text-ink-950">{{ $initials }}</span>
                            @endif
                            <x-lucide-chevron-down class="hidden size-4 text-ink-500 sm:block" />
                        </button>
                    </div>
                </div>
            </header>

            {{-- with fill, room for the phone's bottom bar (65.5px tall: the page ends just under its top edge, never a gap) --}}
            <main @class([
                'px-4 pt-6 pb-28 sm:px-6 lg:px-8 lg:pt-8 lg:pb-12' => ! $fill,
                'flex min-h-0 flex-1 flex-col pb-[calc(4rem+env(safe-area-inset-bottom))] lg:pb-0' => $fill,
            ])>
                @if ($heading || isset($actions))
                    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between lg:mb-8">
                        <div class="min-w-0">
                            @if ($heading)<h1 class="text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">{{ $heading }}</h1>@endif
                            @if ($subheading)<p class="mt-1 text-sm text-ink-600 sm:text-base">{{ $subheading }}</p>@endif
                        </div>
                        @isset($actions)<div class="flex flex-wrap items-center gap-2 sm:max-w-[65%] sm:shrink-0 sm:justify-end">{{ $actions }}</div>@endisset
                    </div>
                @endif
                @if ($team)
                    <div class="mb-6 flex flex-wrap items-center gap-3 rounded-2xl bg-lemon-50 px-4 py-3 text-sm text-ink-800 ring-1 ring-lemon-200" data-team-banner>
                        <x-lucide-users-round class="size-5 shrink-0 text-ink-700" />
                        <p class="min-w-0 flex-[1_1_12rem]">You’re working in <strong>{{ $team->name }}</strong>, {{ $team->owner->name }}’s account.</p>
                        <button type="button" class="btn btn-light btn-sm" x-on:click="$dispatch('open-modal', 'account-menu')">Switch</button>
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
        <nav class="fixed inset-x-0 bottom-0 z-30 rounded-t-3xl border-t border-ink-100 bg-white/95 pb-[env(safe-area-inset-bottom)] shadow-[0_-8px_24px_-12px_rgb(28_29_22/0.15)] backdrop-blur-xl lg:hidden" aria-label="App">
            <div class="mx-auto grid max-w-lg grid-cols-5 items-end px-2">
                @foreach ([['Meetings', 'meetings.index', 'video', 'meetings.*'], ['Webinars', 'webinars.index', 'presentation', 'webinars.*']] as [$label, $route, $icon, $pattern])
                    <a href="{{ route($route) }}" @class(['flex flex-col items-center gap-1 py-2.5 text-[11px] font-semibold', $isIn($pattern) ? 'text-ink-950' : 'text-ink-500', 'pointer-events-none opacity-40' => ! $may('meetings')])>
                        <span class="grid h-7 w-12 place-items-center rounded-full {{ $isIn($pattern) ? 'bg-lemon-300' : '' }}"><x-dynamic-component :component="'lucide-' . $icon" class="size-6" /></span>{{ $label }}
                    </a>
                @endforeach
                <form method="POST" action="{{ route('meetings.instant') }}" @class(['flex justify-center', 'pointer-events-none opacity-40' => ! $may('meetings')])>
                    @csrf
                    <button type="submit" class="-mt-5 grid size-14 place-items-center rounded-2xl bg-lemon-400 text-ink-950 shadow-pop ring-4 ring-(--lj-page)" aria-label="New meeting"><x-lucide-plus class="size-7" /></button>
                </form>
                @foreach ([['Recordings', 'recordings.index', 'clapperboard', 'recordings.*', 'recordings'], ['Account', $team ? 'dashboard' : 'settings.index', 'circle-user-round', 'settings.*|streaming.*|cloud.*|billing.*|support.*|bookings.*|contacts.*|products.*|posts.*|certificates.*|decks.*|converter|team.*', null]] as [$label, $route, $icon, $pattern, $section])
                    <a href="{{ route($route) }}" @if ($label === 'Account' && $team) x-on:click.prevent="$dispatch('open-modal', 'account-menu')" @endif @class(['flex flex-col items-center gap-1 py-2.5 text-[11px] font-semibold', $isIn($pattern) ? 'text-ink-950' : 'text-ink-500', 'pointer-events-none opacity-40' => ! $may($section)])>
                        <span class="grid h-7 w-12 place-items-center rounded-full {{ $isIn($pattern) ? 'bg-lemon-300' : '' }}"><x-dynamic-component :component="'lucide-' . $icon" class="size-6" /></span>{{ $label }}
                    </a>
                @endforeach
            </div>
        </nav>
    </div>
    {{-- the account's menu: a window of its choices (a sheet from the bottom on a phone), opened by the picture in the top bar --}}
    @php($accountLink = 'flex min-h-12 items-center gap-3 rounded-2xl px-3 py-2.5 text-[15px] font-semibold text-ink-700 hover:bg-ink-50')
    <x-ui.modal name="account-menu" title="Your account" max-width="sm:max-w-sm">
        <div class="-mt-2 mb-3 flex items-center gap-3 rounded-2xl bg-ink-50 p-3">
            @if ($person->avatarUrl())
                <img src="{{ $person->avatarUrl() }}" alt="" class="size-10 rounded-full object-cover">
            @else
                <span class="grid size-10 shrink-0 place-items-center rounded-full bg-lemon-300 text-sm font-bold text-ink-950">{{ $initials }}</span>
            @endif
            <div class="min-w-0">
                <p class="truncate text-sm font-bold text-ink-900">{{ $person->name }}</p>
                <p class="truncate text-xs text-ink-500">{{ $person->email }}</p>
            </div>
        </div>
        @if ($team || $workspaces->isNotEmpty())
            {{-- switch between their own account and each team they may work in --}}
            <div class="mb-3" data-workspace-list>
                <p class="mb-1.5 px-1 text-xs font-bold tracking-wide text-ink-500 uppercase">Work in</p>
                <div class="grid gap-1">
                    @foreach ([['own', 'Your own account', $person->name, ! $team], ...$workspaces->map(fn ($m) => [(string) $m->id, $m->team->name, $m->team->owner->name.'’s account', $team && $teamContext->membership()?->id === $m->id])->all()] as [$key, $label, $sub, $here])
                        <form method="POST" action="{{ route('workspaces.switch') }}">
                            @csrf
                            <input type="hidden" name="workspace" value="{{ $key }}">
                            <button type="submit" @class(['flex min-h-12 w-full items-center gap-3 rounded-2xl px-3 py-2 text-left hover:bg-ink-50', 'bg-lemon-50 ring-1 ring-lemon-200' => $here])>
                                <span @class(['grid size-9 shrink-0 place-items-center rounded-xl text-xs font-bold', 'bg-lemon-300 text-ink-950' => $key === 'own', 'bg-ink-900 text-lemon-300' => $key !== 'own'])>{{ $initialsOf($label === 'Your own account' ? $person->name : $label) }}</span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-bold text-ink-900">{{ $label }}</span>
                                    <span class="block truncate text-xs text-ink-500">{{ $sub }}</span>
                                </span>
                                @if ($here)<x-lucide-check class="size-4 text-ink-700" />@endif
                            </button>
                        </form>
                    @endforeach
                </div>
            </div>
        @endif
        <div class="mb-3">
            <p class="mb-1.5 px-1 text-xs font-bold tracking-wide text-ink-500 uppercase">Appearance</p>
            <x-ui.theme-picker />
        </div>
        <nav class="grid gap-0.5" aria-label="Account">
            @if (! $team)
                <a href="{{ route('settings.index') }}" class="{{ $accountLink }}"><x-lucide-user class="size-5 text-ink-400" /> Profile & settings</a>
            @endif
            @foreach ([['Bookings', 'bookings.index', 'calendar-check', 'bookings'], ['Video editor', 'editor', 'scissors', 'editor'], ['Video converter', 'converter', 'file-video', 'editor'], ['Sound editor', 'sounds.editor', 'audio-waveform', 'editor'], ['Contacts', 'contacts.index', 'contact-round', 'contacts'], ['Post calendar', 'posts.index', 'calendar-days', 'posts'], ['Decks', 'decks.index', 'gallery-horizontal-end', 'decks'], ['Products', 'products.index', 'shopping-bag', 'products'], ['Certificates', 'certificates.index', 'award', 'certificates'], ['Team', 'team.index', 'users-round', 'own']] as [$label, $route, $icon, $section])
                @if ($may($section))
                    <a href="{{ route($route) }}" class="{{ $accountLink }} lg:hidden"><x-dynamic-component :component="'lucide-' . $icon" class="size-5 text-ink-400" /> {{ $label }}</a>
                @endif
            @endforeach
            @if (! $team)
                <a href="{{ route('billing.index') }}" class="{{ $accountLink }}"><x-lucide-credit-card class="size-5 text-ink-400" /> Plan & billing</a>
            @endif
            <a href="{{ route('support.index') }}" class="{{ $accountLink }}"><x-lucide-life-buoy class="size-5 text-ink-400" /> Help & support</a>
            @if ($person->isAdmin())
                <a href="{{ route('admin.dashboard') }}" class="{{ $accountLink }}"><x-lucide-shield-check class="size-5 text-ink-400" /> Admin</a>
            @endif
            <a href="{{ route('home') }}" class="{{ $accountLink }}"><x-lucide-globe class="size-5 text-ink-400" /> LemonJuice.io website</a>
        </nav>
        <form method="POST" action="{{ route('logout') }}" class="mt-2 border-t border-ink-100 pt-2">
            @csrf
            <button type="submit" class="flex min-h-12 w-full items-center gap-3 rounded-2xl px-3 py-2.5 text-[15px] font-semibold text-red-600 hover:bg-red-50"><x-lucide-log-out class="size-5" /> Log out</button>
        </form>
    </x-ui.modal>
    @endif
    <x-ui.toasts />
    <x-ui.confirm />
    {{ $scripts ?? '' }}
</body>
</html>
