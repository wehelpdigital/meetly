{{-- Admin › Support tickets (Admin\TicketsController@index): DS AXIS's tickets, 25 a page. The tabs, the search and
     the filter load only the list, in place (App\Support\LiveList, fragment "tickets"); Filter sends them without the
     script. --}}
@php
    use Illuminate\Support\Carbon;
    $colors = ['open' => 'accent', 'answered' => 'brand', 'closed' => 'gray'];
@endphp
<x-layouts.admin title="Support tickets" heading="Support tickets" subheading="Messages from the Help page and the website. Replies reach the customer by e-mail and in the app.">
    <x-ui.live-list name="tickets">
        <form method="GET" action="{{ route('admin.tickets.index') }}" class="mb-6 space-y-3" role="search" data-live-form>
            <x-admin.list-tabs name="status" :options="$statuses + ['all' => 'All']" :value="$filters['status']" :counts="$counts"
                :alert="['open', 'bg-accent-100 text-accent-700']" label="Tickets to show" class="-m-1" />
            <x-ui.card>
                <div class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto] sm:items-end">
                    <div><label for="q" class="field-label">Search</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="MTL-000123, subject, name or e-mail" autocomplete="off" maxlength="{{ \App\Support\LiveList::MAX_SEARCH }}" data-live-search></div>
                    <div>
                        <label for="category" class="field-label">About</label>
                        <select id="category" name="category" class="field">
                            <option value="">Anything</option>
                            @foreach ($categories as $key => $label)<option value="{{ $key }}" @selected($filters['category'] === $key)>{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
                </div>
            </x-ui.card>
        </form>

        <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
            @fragment('tickets')
            @if ($axisMessage)
                <x-admin.axis-notice :message="$axisMessage" />
            @endif
            @if ($tickets !== null)
                <x-ui.card padding="p-0">
                    @if ($tickets->isEmpty())
                        <p class="px-5 py-8 text-sm text-ink-500 sm:px-6" data-no-match>{{ $filters['q'] !== '' || $filters['category'] !== '' ? 'No tickets match.' : 'No tickets here. Nice.' }}</p>
                    @else
                        <ul class="divide-y divide-ink-100">
                            @foreach ($tickets as $ticket)
                                <li>
                                    <a href="{{ route('admin.tickets.show', $ticket['id']) }}" class="flex flex-col gap-2 px-5 py-3 hover:bg-ink-50 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                                        <div class="min-w-0">
                                            <p class="truncate font-semibold text-ink-900">{{ $ticket['subject'] ?? '' }}</p>
                                            <p class="truncate text-xs text-ink-500"><span class="font-mono">{{ $ticket['number'] ?? '' }}</span> · {{ $ticket['name'] ?? '' }} · {{ $categories[$ticket['category'] ?? ''] ?? ($ticket['category'] ?? '') }}</p>
                                        </div>
                                        <div class="flex shrink-0 items-center gap-3 text-xs text-ink-500">
                                            <span>{{ (int) ($ticket['replies'] ?? 0) }} {{ Str::plural('reply', (int) ($ticket['replies'] ?? 0)) }}</span>
                                            <span>{{ Carbon::parse($ticket['lastActivityAt'] ?? $ticket['createdAt'])->diffForHumans() }}</span>
                                            <x-ui.badge :color="$colors[$ticket['status'] ?? ''] ?? 'gray'">{{ $statuses[$ticket['status'] ?? ''] ?? ucfirst((string) ($ticket['status'] ?? '')) }}</x-ui.badge>
                                        </div>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-ui.pager :items="$tickets" noun="ticket" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
                </x-ui.card>
            @endif
            @endfragment
        </div>
    </x-ui.live-list>
</x-layouts.admin>
