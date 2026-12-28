@php
    use App\Support\Plans;
    $colors = ['review' => 'amber', 'pending' => 'brand', 'paid' => 'green', 'rejected' => 'red'];
    $items = $result['items'] ?? [];
    $counts = $result['counts'] ?? [];
@endphp
<x-layouts.admin title="Orders" heading="Orders" subheading="Checkouts in DS AXIS. GCash and bank transfer receipts the AI wasn't sure about wait here for a person.">
    @if ($axisMessage)
        <x-admin.axis-notice :message="$axisMessage" class="mb-6" />
    @endif

    <div class="mb-4 flex gap-2 overflow-x-auto pb-1">
        <a href="{{ route('admin.orders.index', array_filter(['q' => $filters['q'], 'method' => $filters['method']])) }}"
            class="inline-flex shrink-0 items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold ring-1 {{ $filters['status'] === '' ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300' }}">All</a>
        @foreach ($statuses as $key => $label)
            <a href="{{ route('admin.orders.index', array_filter(['status' => $key, 'q' => $filters['q'], 'method' => $filters['method']])) }}"
                class="inline-flex shrink-0 items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold ring-1 {{ $filters['status'] === $key ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300' }}">
                {{ $label }}
                @if (isset($counts[$key]))<span class="rounded-full px-2 py-0.5 text-xs {{ $filters['status'] === $key ? 'bg-white/20' : ($key === 'review' && $counts[$key] > 0 ? 'bg-amber-200 text-amber-900' : 'bg-ink-100') }}">{{ number_format($counts[$key]) }}</span>@endif
            </a>
        @endforeach
    </div>

    <x-ui.card class="mb-6">
        <form method="GET" action="{{ route('admin.orders.index') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))_auto] lg:items-end">
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
            <div><label for="q" class="field-label">Search</label><input id="q" name="q" type="search" value="{{ $filters['q'] }}" class="field" placeholder="Name, e-mail, Ref No., token"></div>
            <div>
                <label for="method" class="field-label">Method</label>
                <select id="method" name="method" class="field"><option value="">Any</option>@foreach (\App\Models\Payment::METHODS as $key => $name)<option value="{{ $key }}" @selected($filters['method'] === $key)>{{ $name }}</option>@endforeach</select>
            </div>
            <div><label for="from" class="field-label">From</label><input id="from" name="from" type="date" value="{{ $filters['from'] }}" class="field"></div>
            <div><label for="to" class="field-label">To</label><input id="to" name="to" type="date" value="{{ $filters['to'] }}" class="field"></div>
            <x-ui.button type="submit" icon="filter">Filter</x-ui.button>
        </form>
    </x-ui.card>

    @if ($result !== null)
        <x-ui.card padding="p-0">
            @if (empty($items))
                <p class="px-5 py-8 text-sm text-ink-500 sm:px-6">No orders match.</p>
            @else
                <ul class="divide-y divide-ink-100">
                    @foreach ($items as $order)
                        <li>
                            <a href="{{ route('admin.orders.show', $order['token']) }}" class="flex flex-col gap-2 px-5 py-3 hover:bg-ink-50 sm:flex-row sm:items-center sm:justify-between sm:px-6 {{ ($order['status'] ?? '') === 'review' ? 'bg-amber-50/60' : '' }}">
                                <div class="min-w-0">
                                    <p class="truncate font-semibold text-ink-900">{{ $order['title'] ?? 'Order' }}</p>
                                    <p class="truncate text-xs text-ink-500">{{ $order['name'] ?? '' }} · {{ $order['email'] ?? '' }} · {{ \Illuminate\Support\Carbon::parse($order['createdAt'])->format('M j, Y g:i A') }}</p>
                                </div>
                                <div class="flex shrink-0 items-center gap-3 text-sm">
                                    <span class="font-bold text-ink-900">{{ Plans::money($order['amount'] ?? 0) }}</span>
                                    <span class="text-ink-500">{{ \App\Models\Payment::methodName($order['method'] ?? null) ?? '—' }}</span>
                                    <x-ui.badge :color="$colors[$order['status'] ?? ''] ?? 'gray'">{{ $statuses[$order['status'] ?? ''] ?? ucfirst((string) ($order['status'] ?? '')) }}</x-ui.badge>
                                </div>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
            <x-admin.pager :page="(int) ($result['page'] ?? 1)" :pages="(int) ($result['pages'] ?? 1)" :total="$result['total'] ?? null" />
        </x-ui.card>
    @endif
</x-layouts.admin>
