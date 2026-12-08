@php
    use App\Http\Controllers\Admin\SubscriptionsController;
    use App\Support\Plans;
@endphp
<x-layouts.admin title="Subscriptions" heading="Subscriptions" subheading="Paid plans running now, ending soon or lapsed, and every plan period ever given.">
    <div class="mb-4 flex gap-2 overflow-x-auto pb-1" role="tablist">
        @foreach (SubscriptionsController::VIEWS as $key => $label)
            <a href="{{ route('admin.subscriptions', array_filter(['view' => $key] + $filters)) }}" role="tab" @if ($view === $key) aria-selected="true" @endif
                class="inline-flex shrink-0 items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold ring-1 transition {{ $view === $key ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300' }}">
                {{ $label }} <span class="rounded-full px-2 py-0.5 text-xs {{ $view === $key ? 'bg-white/20' : 'bg-ink-100' }}">{{ number_format($counts[$key]) }}</span>
            </a>
        @endforeach
    </div>

    <x-ui.card class="mb-6">
        <form method="GET" action="{{ route('admin.subscriptions') }}" class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] sm:items-end">
            <input type="hidden" name="view" value="{{ $view }}">
            <div><label for="q" class="field-label">Search</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name or e-mail"></div>
            <div>
                <label for="plan" class="field-label">Plan</label>
                <select id="plan" name="plan" class="field">
                    <option value="">Any plan</option>
                    @foreach ($plans as $key => $plan)
                        @continue($key === 'free' && $view !== 'history')
                        <option value="{{ $key }}" @selected($filters['plan'] === $key)>{{ $plan['name'] }}{{ $plan['active'] || $key === 'free' ? '' : ' (retired)' }}</option>
                    @endforeach
                </select>
            </div>
            <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
        </form>
    </x-ui.card>

    <x-ui.card padding="p-0">
        @if ($rows->isEmpty())
            <p class="px-5 py-8 text-sm text-ink-500 sm:px-6">Nothing here.</p>
        @elseif ($view === 'history')
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-left text-sm">
                    <thead class="border-b border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="px-6 py-2.5">Account</th><th class="px-3 py-2.5">Plan</th><th class="px-3 py-2.5">From</th><th class="px-3 py-2.5">Until</th><th class="px-3 py-2.5">How</th><th class="px-6 py-2.5">Note</th></tr></thead>
                    <tbody class="divide-y divide-ink-100">
                        @foreach ($rows as $sub)
                            <tr>
                                <td class="px-6 py-3">@if ($sub->user)<a href="{{ route('admin.clients.show', $sub->user) }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $sub->user->name }}</a><p class="text-xs text-ink-500">{{ $sub->user->email }}</p>@else — @endif</td>
                                <td class="px-3 py-3 font-semibold text-ink-800">{{ Plans::get($sub->plan)['name'] }}</td>
                                <td class="px-3 py-3 text-ink-600">{{ $sub->starts_at->format('M j, Y') }}</td>
                                <td class="px-3 py-3 text-ink-600">{{ $sub->ends_at?->format('M j, Y') ?? '—' }}</td>
                                <td class="px-3 py-3"><x-ui.badge :color="$sub->source === 'payment' ? 'green' : 'brand'">{{ $sub->source === 'payment' ? 'Paid' : 'Support' }}</x-ui.badge></td>
                                <td class="px-6 py-3 text-ink-600">{{ $sub->note }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <ul class="divide-y divide-ink-100">
                @foreach ($rows as $client)
                    @php($ends = $client->plan_ends_at)
                    <li>
                        <a href="{{ route('admin.clients.show', $client) }}" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 hover:bg-ink-50 sm:px-6">
                            <div class="min-w-0">
                                <p class="truncate font-semibold text-ink-900">{{ $client->name }}</p>
                                <p class="truncate text-xs text-ink-500">{{ $client->email }}</p>
                            </div>
                            <div class="flex items-center gap-3 text-sm">
                                <span class="font-semibold text-ink-800">{{ Plans::get($client->plan)['name'] }}</span>
                                <x-ui.badge :color="$ends->isPast() ? 'gray' : ($ends->lt(now()->addDays(7)) ? 'amber' : 'green')">
                                    {{ $ends->isPast() ? 'Ended ' . $ends->format('M j, Y') : 'Until ' . $ends->format('M j, Y') }}
                                </x-ui.badge>
                            </div>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($rows->hasPages())
            <div class="border-t border-ink-100 px-5 py-3 sm:px-6">{{ $rows->links() }}</div>
        @endif
    </x-ui.card>
</x-layouts.admin>
