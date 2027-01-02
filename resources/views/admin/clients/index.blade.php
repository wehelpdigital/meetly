{{-- Admin › Clients (Admin\ClientsController@index), 25 a page. The search and the filters load only the list, in place
     (App\Support\LiveList, fragment "clients"); Filter sends them without the script. --}}
@php
    use App\Support\Plans;
@endphp
<x-layouts.admin title="Clients" heading="Clients" subheading="Every LemonJuice account. Open one to see its plan, webinar time and usage, and to help them.">
    <x-ui.live-list name="clients">
        <x-ui.card class="mb-6">
            <form method="GET" action="{{ route('admin.clients.index') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(2,minmax(0,1fr))_auto]" role="search" data-live-form>
                <div>
                    <label for="q" class="field-label">Search</label>
                    <input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name, e-mail, phone or u_123" autocomplete="off" maxlength="{{ \App\Support\LiveList::MAX_SEARCH }}" data-live-search>
                </div>
                <div>
                    <label for="plan" class="field-label">Plan</label>
                    <select id="plan" name="plan" class="field">
                        <option value="">Any plan</option>
                        <option value="paying" @selected($filters['plan'] === 'paying')>Any paid plan</option>
                        @foreach ($plans as $key => $plan)
                            <option value="{{ $key }}" @selected($filters['plan'] === $key)>{{ $plan['name'] }}{{ $plan['active'] ? '' : ' (retired)' }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="status" class="field-label">Status</label>
                    <select id="status" name="status" class="field">
                        <option value="">Active or on hold</option>
                        <option value="active" @selected($filters['status'] === 'active')>Active</option>
                        <option value="suspended" @selected($filters['status'] === 'suspended')>On hold (suspended)</option>
                        <option value="deleted" @selected($filters['status'] === 'deleted')>Deleted</option>
                    </select>
                </div>
                <div class="flex flex-wrap items-end gap-x-4 gap-y-2 sm:col-span-2 lg:col-span-1">
                    <label class="flex items-center gap-2 py-2.5 text-sm font-semibold text-ink-700"><input type="checkbox" name="admin" value="1" class="checkbox" @checked($filters['admin'])> Admins</label>
                    <label class="flex items-center gap-2 py-2.5 text-sm font-semibold text-ink-700"><input type="checkbox" name="time" value="1" class="checkbox" @checked($filters['time'])> Has webinar time</label>
                    <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
            @fragment('clients')
            <x-ui.card padding="p-0">
                <div class="flex items-center justify-between px-5 pt-5 sm:px-6">
                    <h2 class="text-base font-bold text-ink-900">{{ number_format($clients->total()) }} {{ Str::plural('account', $clients->total()) }}</h2>
                    @if (array_filter($filters))<a href="{{ route('admin.clients.index') }}" class="text-sm font-semibold text-brand-700 hover:underline">Clear filters</a>@endif
                </div>
                @if ($clients->isEmpty())
                    <p class="px-5 py-8 text-sm text-ink-500 sm:px-6" data-no-match>No accounts match.</p>
                @else
                    {{-- Phones: cards --}}
                    <ul class="mt-3 divide-y divide-ink-100 md:hidden">
                        @foreach ($clients as $client)
                            <li>
                                <a href="{{ route('admin.clients.show', $client) }}" class="flex items-center justify-between gap-3 px-5 py-3 hover:bg-ink-50">
                                    <div class="min-w-0">
                                        <p class="truncate font-semibold text-ink-900">{{ $client->name }} @if ($client->is_admin)<x-ui.badge color="dark">Admin</x-ui.badge>@endif</p>
                                        <p class="truncate text-xs text-ink-500">{{ $client->email }}</p>
                                        <p class="mt-1 text-xs text-ink-600">{{ $client->currentPlan()['name'] }} @if ($client->webinar_minutes > 0)· {{ Plans::minutesLabel((int) $client->webinar_minutes) }} of webinar time @endif</p>
                                    </div>
                                    <x-ui.badge :color="$client->isSuspended() ? 'red' : 'success'">{{ $client->isSuspended() ? 'On hold' : 'Active' }}</x-ui.badge>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    {{-- Wider screens: a table --}}
                    <div class="relative mt-3 hidden overflow-x-auto md:block">
                        <table class="w-full text-left text-sm">
                            <thead class="border-y border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                                <tr><th class="px-6 py-2.5">Account</th><th class="px-3 py-2.5">Plan</th><th class="px-3 py-2.5">Webinar time</th><th class="px-3 py-2.5">Status</th><th class="px-3 py-2.5">Joined</th><th class="px-6 py-2.5">Last seen</th></tr>
                            </thead>
                            <tbody class="divide-y divide-ink-100">
                                @foreach ($clients as $client)
                                    <tr class="hover:bg-ink-50">
                                        <td class="px-6 py-3">
                                            <a href="{{ route('admin.clients.show', $client) }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $client->name }}</a>
                                            @if ($client->is_admin)<x-ui.badge color="dark" class="ml-1">Admin</x-ui.badge>@endif
                                            <p class="text-xs text-ink-500">{{ $client->email }} · {{ $client->axisRef() }}</p>
                                        </td>
                                        <td class="px-3 py-3">
                                            <span class="font-semibold text-ink-800">{{ $client->currentPlan()['name'] }}</span>
                                            @if ($client->planEndsAt())<p class="text-xs text-ink-500">until {{ $client->planEndsAt()->format('M j, Y') }}</p>@endif
                                        </td>
                                        <td class="px-3 py-3 text-ink-700">{{ $client->webinar_minutes > 0 ? Plans::minutesLabel((int) $client->webinar_minutes) : '—' }}</td>
                                        <td class="px-3 py-3"><x-ui.badge :color="$client->isSuspended() ? 'red' : 'success'">{{ $client->isSuspended() ? 'On hold' : 'Active' }}</x-ui.badge></td>
                                        <td class="px-3 py-3 text-ink-600">{{ $client->created_at?->format('M j, Y') }}</td>
                                        <td class="px-6 py-3 text-ink-600">{{ $client->last_seen_at?->diffForHumans() ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <x-ui.pager :items="$clients" noun="account" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
            </x-ui.card>
            @endfragment
        </div>
    </x-ui.live-list>
</x-layouts.admin>
