{{-- Admin › Orders (Admin\OrdersController@index): DS AXIS's checkouts, 25 a page. The tabs, the search and the
     filters load only the list, in place (App\Support\LiveList, fragment "orders"); Filter sends them without the
     script. --}}
@php
    use App\Models\Payment;
    use App\Support\Plans;
    use Illuminate\Support\Carbon;
    $colors = ['review' => 'amber', 'pending' => 'brand', 'paid' => 'success', 'rejected' => 'red', 'refunded' => 'gray'];
@endphp
<x-layouts.admin title="Orders" heading="Orders" subheading="Checkouts in DS AXIS. GCash and bank transfer receipts the AI wasn't sure about wait here for a person.">
    <x-ui.live-list name="orders">
        <form method="GET" action="{{ route('admin.orders.index') }}" class="mb-6 space-y-3" role="search" data-live-form>
            <x-admin.list-tabs name="status" :options="['' => 'All'] + $statuses" :value="$filters['status']" :counts="$counts"
                :alert="['review', 'bg-amber-200 text-amber-900']" label="Orders to show" class="-m-1" />
            <x-ui.card>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))_auto] lg:items-end">
                    <div><label for="q" class="field-label">Search</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name, e-mail, Ref No., token" autocomplete="off" maxlength="{{ \App\Support\LiveList::MAX_SEARCH }}" data-live-search></div>
                    <div>
                        <label for="method" class="field-label">Method</label>
                        <select id="method" name="method" class="field"><option value="">Any</option>@foreach (Payment::METHODS as $key => $name)<option value="{{ $key }}" @selected($filters['method'] === $key)>{{ $name }}</option>@endforeach</select>
                    </div>
                    <div><label for="from" class="field-label">From</label><input id="from" name="from" type="date" value="{{ $filters['from'] }}" class="field"></div>
                    <div><label for="to" class="field-label">To</label><input id="to" name="to" type="date" value="{{ $filters['to'] }}" class="field"></div>
                    <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
                </div>
            </x-ui.card>
        </form>

        <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
            @fragment('orders')
            @if ($axisMessage)
                <x-admin.axis-notice :message="$axisMessage" />
            @endif
            @if ($orders !== null)
                <x-ui.card padding="p-0">
                    @if ($orders->isEmpty())
                        <p class="px-5 py-8 text-sm text-ink-500 sm:px-6" data-no-match>No orders match.</p>
                    @else
                        <ul class="divide-y divide-ink-100">
                            @foreach ($orders as $order)
                                <li>
                                    <a href="{{ route('admin.orders.show', $order['token']) }}" class="flex flex-col gap-2 px-5 py-3 hover:bg-ink-50 sm:flex-row sm:items-center sm:justify-between sm:px-6 {{ ($order['status'] ?? '') === 'review' ? 'bg-amber-50/60' : '' }}">
                                        <div class="min-w-0">
                                            <p class="truncate font-semibold text-ink-900">{{ $order['title'] ?? 'Order' }}</p>
                                            <p class="truncate text-xs text-ink-500">{{ $order['name'] ?? '' }} · {{ $order['email'] ?? '' }} · {{ Carbon::parse($order['createdAt'])->format('M j, Y g:i A') }}</p>
                                        </div>
                                        <div class="flex shrink-0 items-center gap-3 text-sm">
                                            <span class="font-bold text-ink-900">{{ Plans::money($order['amount'] ?? 0, $order['currency'] ?? 'PHP') }}</span>
                                            <span class="text-ink-500">{{ Payment::methodName($order['method'] ?? null) ?? '—' }}</span>
                                            <x-ui.badge :color="$colors[$order['status'] ?? ''] ?? 'gray'">{{ $statuses[$order['status'] ?? ''] ?? ucfirst((string) ($order['status'] ?? '')) }}</x-ui.badge>
                                        </div>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-ui.pager :items="$orders" noun="order" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
                </x-ui.card>
            @endif
            @endfragment
        </div>
    </x-ui.live-list>
</x-layouts.admin>
