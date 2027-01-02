{{-- Admin › Subscriptions (Admin\SubscriptionsController@index), 30 a page. The tabs, the search and the plan load
     only the list, in place (App\Support\LiveList, fragment "subscriptions"); Filter sends them without the script.
     Free periods are only in the History tab: its plan choice offers Free there only. --}}
@php
    use App\Http\Controllers\Admin\SubscriptionsController;
    use App\Support\Plans;
@endphp
<x-layouts.admin title="Subscriptions" heading="Subscriptions" subheading="Paid plans running now, ending soon or lapsed, and every plan period ever given.">
    <x-ui.live-list name="subscriptions">
        <form method="GET" action="{{ route('admin.subscriptions') }}" class="mb-6 space-y-3" role="search" data-live-form>
            <x-admin.list-tabs name="view" :options="SubscriptionsController::VIEWS" :value="$view" :counts="$counts" label="Subscriptions to show" class="-m-1" />
            <x-ui.card>
                <div class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] sm:items-end">
                    <div><label for="q" class="field-label">Search</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name or e-mail" autocomplete="off" maxlength="{{ \App\Support\LiveList::MAX_SEARCH }}" data-live-search></div>
                    <div>
                        <label for="plan" class="field-label">Plan</label>
                        <select id="plan" name="plan" class="field" x-data="{ history: @js($view === 'history') }"
                            x-on:list-tab.window="if ($event.detail.name === 'view') { history = $event.detail.value === 'history'; if (! history && $el.value === 'free') $el.value = '' }">
                            <option value="">Any plan</option>
                            @foreach ($plans as $key => $plan)
                                <option value="{{ $key }}" @selected($filters['plan'] === $key) @if ($key === 'free') x-bind:hidden="! history" @if ($view !== 'history') hidden @endif @endif>{{ $plan['name'] }}{{ $plan['active'] || $key === 'free' ? '' : ' (retired)' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
                </div>
            </x-ui.card>
        </form>

        <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
            @fragment('subscriptions')
            <x-ui.card padding="p-0">
                @if ($rows->isEmpty())
                    <p class="px-5 py-8 text-sm text-ink-500 sm:px-6" data-no-match>{{ $filters['q'] !== '' || $filters['plan'] !== '' ? 'Nobody matches.' : 'Nothing here.' }}</p>
                @elseif ($view === 'history')
                    <div class="relative overflow-x-auto">
                        <table class="w-full min-w-[720px] text-left text-sm">
                            <thead class="border-b border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="px-6 py-2.5">Account</th><th class="px-3 py-2.5">Plan</th><th class="px-3 py-2.5">From</th><th class="px-3 py-2.5">Until</th><th class="px-3 py-2.5">How</th><th class="px-6 py-2.5">Note</th></tr></thead>
                            <tbody class="divide-y divide-ink-100">
                                @foreach ($rows as $sub)
                                    <tr>
                                        <td class="px-6 py-3">@if ($sub->user)<a href="{{ route('admin.clients.show', $sub->user) }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $sub->user->name }}</a><p class="text-xs text-ink-500">{{ $sub->user->email }}</p>@else — @endif</td>
                                        <td class="px-3 py-3 font-semibold text-ink-800">{{ Plans::get($sub->plan)['name'] }}</td>
                                        <td class="px-3 py-3 text-ink-600">{{ $sub->starts_at->format('M j, Y') }}</td>
                                        <td class="px-3 py-3 text-ink-600">{{ $sub->ends_at?->format('M j, Y') ?? '—' }}</td>
                                        <td class="px-3 py-3"><x-ui.badge :color="['payment' => 'success', 'refund' => 'gray'][$sub->source] ?? 'brand'">{{ ['payment' => 'Paid', 'refund' => 'Refunded'][$sub->source] ?? 'Support' }}</x-ui.badge></td>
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
                                        <x-ui.badge :color="$ends->isPast() ? 'gray' : ($ends->lt(now()->addDays(7)) ? 'amber' : 'success')">
                                            {{ $ends->isPast() ? 'Ended ' . $ends->format('M j, Y') : 'Until ' . $ends->format('M j, Y') }}
                                        </x-ui.badge>
                                    </div>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <x-ui.pager :items="$rows" :noun="$view === 'history' ? 'plan period' : 'account'" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
            </x-ui.card>
            @endfragment
        </div>
    </x-ui.live-list>
</x-layouts.admin>
