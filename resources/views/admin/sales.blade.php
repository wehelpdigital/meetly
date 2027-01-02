@php
    use App\Support\Plans;
    $totals = $report['totals'] ?? [];
    $rows = $report['rows'] ?? [];
    $max = max(1, ...array_map(fn ($row) => (float) ($row['amount'] ?? 0), $rows ?: [['amount' => 0]]));
@endphp
<x-layouts.admin title="Sales report" heading="Sales report" subheading="Paid checkouts from DS AXIS, by day or month, by item and by payment method.">
    <x-slot:actions>
        <x-ui.button :href="route('admin.sales.export', $range)" variant="light" icon="download">Download CSV</x-ui.button>
    </x-slot:actions>

    <x-ui.card class="mb-6">
        <form method="GET" action="{{ route('admin.sales') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[repeat(3,minmax(0,1fr))_auto] lg:items-end">
            <div><label for="from" class="field-label">From</label><input id="from" name="from" type="date" value="{{ $range['from'] }}" class="field" required></div>
            <div><label for="to" class="field-label">To</label><input id="to" name="to" type="date" value="{{ $range['to'] }}" class="field" required></div>
            <div>
                <label for="group" class="field-label">Group by</label>
                <select id="group" name="group" class="field"><option value="day" @selected($range['group'] === 'day')>Day</option><option value="month" @selected($range['group'] === 'month')>Month</option></select>
            </div>
            <x-ui.button type="submit" icon="chart-column">Show</x-ui.button>
        </form>
    </x-ui.card>

    @if ($axisMessage)
        <x-admin.axis-notice :message="$axisMessage" />
    @elseif ($report)
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-admin.stat label="Sales" :value="Plans::money($totals['paidAmount'] ?? 0)" :hint="number_format($totals['paidCount'] ?? 0) . ' paid ' . Str::plural('order', (int) ($totals['paidCount'] ?? 0))" icon="wallet" tone="success" />
            <x-admin.stat label="Average order" :value="Plans::money($totals['averageOrder'] ?? 0)" icon="receipt" />
            <x-admin.stat label="Rejected" :value="Plans::money($totals['rejectedAmount'] ?? 0)" :hint="number_format($totals['rejectedCount'] ?? 0) . ' turned down'" icon="circle-x" tone="accent" />
            <x-admin.stat label="Refunded" :value="Plans::money($totals['refundedAmount'] ?? 0)" :hint="number_format($totals['refundedCount'] ?? 0) . ' refunded'" icon="refresh-cw" tone="ink" />
        </div>

        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            @foreach ([['By item', $report['byItem'] ?? []], ['By payment method', $report['byMethod'] ?? []]] as [$title, $groups])
                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">{{ $title }}</h2>
                    @if (empty($groups))
                        <p class="mt-3 text-sm text-ink-500">No sales in this range.</p>
                    @else
                        <ul class="mt-4 space-y-3">
                            @foreach ($groups as $group)
                                @php($share = ($totals['paidAmount'] ?? 0) > 0 ? round(100 * (float) $group['amount'] / (float) $totals['paidAmount']) : 0)
                                <li class="text-sm">
                                    <div class="flex justify-between gap-3"><span class="font-semibold text-ink-800">{{ $group['label'] }} <span class="font-normal text-ink-500">· {{ number_format($group['count']) }}</span></span><span class="font-bold text-ink-900">{{ Plans::money($group['amount']) }}</span></div>
                                    <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-ink-100"><div class="h-full rounded-full bg-brand-500" style="width: {{ $share }}%"></div></div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            @endforeach
        </div>

        <x-ui.card padding="p-0" class="mt-6">
            <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">By {{ $range['group'] }}</h2>
            @if (empty($rows))
                <p class="px-5 py-6 text-sm text-ink-500 sm:px-6">No sales from {{ \Illuminate\Support\Carbon::parse($range['from'])->format('M j, Y') }} to {{ \Illuminate\Support\Carbon::parse($range['to'])->format('M j, Y') }}.</p>
            @else
                <div class="relative mt-3 overflow-x-auto">
                    <table class="w-full min-w-[640px] text-left text-sm">
                        <thead class="border-y border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                            <tr><th class="px-6 py-2.5">{{ $range['group'] === 'month' ? 'Month' : 'Day' }}</th><th class="px-3 py-2.5 text-right">Orders</th><th class="px-3 py-2.5 text-right">Plans</th><th class="px-3 py-2.5 text-right">Webinar time &amp; storage</th><th class="px-3 py-2.5 text-right">GCash</th><th class="px-3 py-2.5 text-right">PayPal</th><th class="px-6 py-2.5 text-right">Total</th></tr>
                        </thead>
                        <tbody class="divide-y divide-ink-100">
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="px-6 py-2.5">
                                        <span class="font-semibold text-ink-900">{{ $row['label'] }}</span>
                                        <div class="mt-1 h-1.5 w-full max-w-40 overflow-hidden rounded-full bg-ink-100"><div class="h-full rounded-full bg-accent-400" style="width: {{ round(100 * (float) $row['amount'] / $max) }}%"></div></div>
                                    </td>
                                    <td class="px-3 py-2.5 text-right text-ink-700">{{ number_format($row['count']) }}</td>
                                    <td class="px-3 py-2.5 text-right text-ink-700">{{ Plans::money($row['plans'] ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right text-ink-700">{{ Plans::money($row['extras'] ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right text-ink-700">{{ Plans::money($row['gcash'] ?? 0) }}</td>
                                    <td class="px-3 py-2.5 text-right text-ink-700">{{ Plans::money($row['paypal'] ?? 0) }}</td>
                                    <td class="px-6 py-2.5 text-right font-bold text-ink-900">{{ Plans::money($row['amount']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-t-2 border-ink-200 bg-ink-50 font-bold text-ink-900">
                            <tr>
                                <td class="px-6 py-2.5">Total</td>
                                <td class="px-3 py-2.5 text-right">{{ number_format($totals['paidCount'] ?? 0) }}</td>
                                @foreach (['plans', 'extras', 'gcash', 'paypal'] as $column)
                                    <td class="px-3 py-2.5 text-right">{{ Plans::money(collect($rows)->sum($column)) }}</td>
                                @endforeach
                                <td class="px-6 py-2.5 text-right">{{ Plans::money($totals['paidAmount'] ?? 0) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-ui.card>
        <p class="mt-3 text-xs text-ink-500">Sales count on the day a payment was confirmed (Philippine time). Credits (retired) are counted with webinar time and storage.</p>
    @endif
</x-layouts.admin>
