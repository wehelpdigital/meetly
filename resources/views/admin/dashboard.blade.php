@php
    use App\Support\Credits;
    use App\Support\Plans;
    $change = $stats['revenueLastMonth'] > 0 ? round(($stats['revenueThisMonth'] - $stats['revenueLastMonth']) * 100 / $stats['revenueLastMonth']) : null;
@endphp
<x-layouts.admin title="Dashboard" heading="Admin dashboard" :subheading="now()->format('l, F j, Y')">
    @if ($axisMessage)
        <x-admin.axis-notice :message="$axisMessage . ' Payment reviews and tickets are not shown.'" class="mb-6" />
    @endif

    @if ($axis && (($axis['reviews'] ?? 0) > 0 || ($axis['openTickets'] ?? 0) > 0))
        <div class="mb-6 grid gap-3 sm:grid-cols-2">
            @if (($axis['reviews'] ?? 0) > 0)
                <a href="{{ route('admin.orders.index', ['status' => 'review']) }}" class="flex items-center justify-between gap-3 rounded-2xl bg-amber-50 p-4 ring-1 ring-amber-200 transition hover:bg-amber-100">
                    <span class="flex items-center gap-3"><x-lucide-hourglass class="size-5 text-amber-700" /><span class="font-semibold text-ink-900">{{ $axis['reviews'] }} {{ Str::plural('payment', $axis['reviews']) }} waiting for a person</span></span>
                    <x-lucide-arrow-right class="size-5 text-amber-700" />
                </a>
            @endif
            @if (($axis['openTickets'] ?? 0) > 0)
                <a href="{{ route('admin.tickets.index') }}" class="flex items-center justify-between gap-3 rounded-2xl bg-accent-50 p-4 ring-1 ring-accent-100 transition hover:bg-accent-100">
                    <span class="flex items-center gap-3"><x-lucide-life-buoy class="size-5 text-accent-600" /><span class="font-semibold text-ink-900">{{ $axis['openTickets'] }} open support {{ Str::plural('ticket', $axis['openTickets']) }}</span></span>
                    <x-lucide-arrow-right class="size-5 text-accent-600" />
                </a>
            @endif
        </div>
    @endif

    <section aria-labelledby="people-h">
        <h2 id="people-h" class="mb-3 text-sm font-bold tracking-wide text-ink-500 uppercase">People</h2>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-admin.stat label="Accounts" :value="number_format($stats['users'])" :hint="'+' . number_format($stats['new7']) . ' this week · +' . number_format($stats['new30']) . ' in 30 days'" icon="users" :href="route('admin.clients.index')" />
            <x-admin.stat label="Paying subscribers" :value="number_format($stats['paying'])" hint="Paid plan running now" icon="crown" tone="accent" :href="route('admin.subscriptions')" />
            <x-admin.stat label="Live rooms now" :value="number_format($liveRooms->count())" :hint="number_format($present->sum()) . ' people in them'" icon="radio" tone="green" />
            <x-admin.stat label="Admins" :value="number_format($stats['admins'])" hint="Can open this area" icon="shield-check" tone="ink" :href="route('admin.admins.index')" />
        </div>
    </section>

    <section aria-labelledby="money-h" class="mt-8">
        <h2 id="money-h" class="mb-3 text-sm font-bold tracking-wide text-ink-500 uppercase">Money &amp; credits</h2>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-admin.stat label="Revenue this month" :value="Plans::money($stats['revenueThisMonth'])"
                :hint="'Last month ' . Plans::money($stats['revenueLastMonth']) . ($change !== null ? ' · ' . ($change >= 0 ? '+' : '') . $change . '%' : '')"
                :icon="$change !== null && $change < 0 ? 'trending-down' : 'trending-up'" tone="green" :href="route('admin.sales')" />
            <x-admin.stat label="Credits sold this month" :value="Credits::label($stats['creditsSold'])" hint="From paid checkouts" icon="coins" tone="amber" />
            <x-admin.stat label="Credits used this month" :value="Credits::label($stats['creditsUsed'])" hint="Webinar viewers: 10 of them for an hour is 1 credit" icon="activity" />
            <x-admin.stat label="Credits outstanding" :value="Credits::label($stats['creditsOutstanding'])" hint="Sold or given, not used, not expired" icon="wallet" tone="ink" />
        </div>
        @if ($stats['livekitOn'] || $stats['livekitMinutes'] > 0)
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <x-admin.stat label="LiveKit minutes this month" :value="number_format($stats['livekitMinutes'])" hint="Person-minutes in meetings of more than 10. Webinars don't use LiveKit." icon="radio" tone="accent" />
            <x-admin.stat label="Estimated LiveKit cost" :value="Plans::money($stats['livekitCost'])"
                :hint="'$' . number_format(\App\Http\Controllers\Admin\DashboardController::LIVEKIT_MONTHLY_USD) . ' plan + $' . \App\Http\Controllers\Admin\DashboardController::LIVEKIT_USD_PER_MINUTE . ' a minute, at ₱' . number_format(\App\Http\Controllers\Admin\DashboardController::USD_TO_PHP) . ' to $1'"
                icon="receipt" tone="ink" />
        </div>
        @endif
    </section>

    <div class="mt-8 grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
        <x-ui.card padding="p-0">
            <div class="flex items-center justify-between px-5 pt-5 sm:px-6">
                <h2 class="text-base font-bold text-ink-900">Rooms live now</h2>
                <x-ui.badge :color="$liveRooms->isEmpty() ? 'gray' : 'accent'">{{ $liveRooms->count() }}</x-ui.badge>
            </div>
            @if ($liveRooms->isEmpty())
                <p class="px-5 py-6 text-sm text-ink-500 sm:px-6">No meetings are running right now.</p>
            @else
                <ul class="mt-3 divide-y divide-ink-100">
                    @foreach ($liveRooms as $room)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm sm:px-6">
                            <div class="min-w-0">
                                <p class="flex items-center gap-2 font-semibold text-ink-900"><span class="live-dot"></span> <span class="truncate">{{ $room->title }}</span></p>
                                <p class="text-xs text-ink-500">
                                    @if ($room->owner)<a href="{{ route('admin.clients.show', $room->owner) }}" class="hover:underline">{{ $room->owner->name }}</a> · @endif
                                    {{ \App\Models\MeetRoom::ENGINES[$room->engine] ?? $room->engine }}
                                </p>
                            </div>
                            <x-ui.badge color="gray">{{ (int) ($present[$room->id] ?? 0) }} in the room</x-ui.badge>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>

        <x-ui.card>
            <h2 class="text-base font-bold text-ink-900">Quick links</h2>
            <div class="mt-3 grid gap-2">
                <a href="{{ route('admin.orders.index', ['status' => 'review']) }}" class="flex items-center justify-between rounded-xl px-3 py-2.5 text-sm font-semibold text-ink-700 ring-1 ring-ink-100 hover:bg-ink-50">
                    <span class="flex items-center gap-2"><x-lucide-hourglass class="size-4 text-ink-400" /> Payments to check</span>
                    @if ($axis)<x-ui.badge :color="($axis['reviews'] ?? 0) > 0 ? 'amber' : 'gray'">{{ $axis['reviews'] ?? 0 }}</x-ui.badge>@endif
                </a>
                <a href="{{ route('admin.tickets.index') }}" class="flex items-center justify-between rounded-xl px-3 py-2.5 text-sm font-semibold text-ink-700 ring-1 ring-ink-100 hover:bg-ink-50">
                    <span class="flex items-center gap-2"><x-lucide-life-buoy class="size-4 text-ink-400" /> Open tickets</span>
                    @if ($axis)<x-ui.badge :color="($axis['openTickets'] ?? 0) > 0 ? 'accent' : 'gray'">{{ $axis['openTickets'] ?? 0 }}</x-ui.badge>@endif
                </a>
                <a href="{{ route('admin.subscriptions', ['view' => 'expiring']) }}" class="flex items-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold text-ink-700 ring-1 ring-ink-100 hover:bg-ink-50"><x-lucide-calendar-clock class="size-4 text-ink-400" /> Plans ending this week</a>
                <a href="{{ route('admin.sales') }}" class="flex items-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold text-ink-700 ring-1 ring-ink-100 hover:bg-ink-50"><x-lucide-chart-column class="size-4 text-ink-400" /> Sales this month</a>
                <a href="{{ route('admin.audit') }}" class="flex items-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold text-ink-700 ring-1 ring-ink-100 hover:bg-ink-50"><x-lucide-scroll-text class="size-4 text-ink-400" /> Audit log</a>
            </div>
        </x-ui.card>
    </div>
</x-layouts.admin>
