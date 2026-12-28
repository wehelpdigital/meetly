@props(['rows', 'series', 'name', 'unit' => 'day', 'height' => 'h-52', 'table' => null, 'every' => null])
{{-- A column chart drawn like Products › Reports: one column per row, its series stacked from the bottom in the
     order given, a 2px gap between them, tick lines, a tooltip on pointing (or focus), and "Show as a table".
       rows    list of [title (tooltip, table), label (under the axis), values: [series key => n]]
       series  [key => [name, colour class]]: a fixed order, so a series keeps its colour whatever is shown
       name    what the chart shows, for screen readers ("New contacts by day")
       unit    the first column of the table ("Day")
       table   false: no table (the caller shows its own)
       every   a label under every so many columns (else about 7 show) --}}
@php
    use App\Services\Selling\ProductReports;
    $sums = array_map(fn (array $r) => array_sum($r['values']), $rows);
    $ticks = ProductReports::ticks(max(1, ...($sums ?: [0])));
    $top = (int) end($ticks);
    $labelEvery = $every ?: max(1, (int) ceil(count($rows) / 7));
    $keys = array_keys($series);
    $many = count($series) > 1;
@endphp
<div {{ $attributes }} x-data="{ tip: null, rows: @js(array_map(fn (array $r) => ['title' => $r['title'], 'values' => array_map(fn ($k) => (int) ($r['values'][$k] ?? 0), $keys)], $rows)), names: @js(array_values(array_map(fn ($s) => $s[0], $series))) }">
    @if ($many)
        <div class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-xs font-semibold text-ink-700" data-legend>
            @foreach ($series as [$label, $colour])
                <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm {{ $colour }}"></span> {{ $label }}</span>
            @endforeach
        </div>
    @endif
    <div class="flex gap-2">
        <div class="relative {{ $height }} w-8 shrink-0 text-right text-[11px] text-ink-500 tabular-nums" aria-hidden="true">
            @foreach ($ticks as $tick)
                <span class="absolute right-0 translate-y-1/2 leading-none" style="bottom: {{ round($tick / $top * 100, 2) }}%">{{ number_format($tick) }}</span>
            @endforeach
        </div>
        <div class="relative {{ $height }} min-w-0 flex-1">
            @foreach ($ticks as $tick)
                <div class="absolute inset-x-0 border-t {{ $tick === 0 ? 'border-ink-300' : 'border-ink-100' }}" style="bottom: {{ round($tick / $top * 100, 2) }}%" aria-hidden="true"></div>
            @endforeach
            <div class="absolute inset-0 flex items-end" role="list" aria-label="{{ $name }}">
                @foreach ($rows as $i => $r)
                    @php($sum = $sums[$i])
                    @php($parts = array_values(array_filter($keys, fn ($k) => ($r['values'][$k] ?? 0) > 0)))
                    <div role="listitem" tabindex="0" class="group relative flex h-full min-w-0 flex-1 items-end justify-center rounded-md outline-none hover:bg-ink-50 focus-visible:bg-ink-50 focus-visible:ring-2 focus-visible:ring-brand-500"
                        x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null"
                        aria-label="{{ $r['title'] }}: {{ implode(', ', array_map(fn ($k) => number_format((int) ($r['values'][$k] ?? 0)) . ' ' . mb_strtolower($series[$k][0]), $many ? $keys : ($parts ?: $keys))) }}" data-column>
                        @if ($sum > 0)
                            <div class="flex w-[72%] max-w-7 flex-col-reverse gap-0.5 transition group-hover:opacity-85" style="height: {{ round($sum / $top * 100, 2) }}%; min-height: 3px">
                                @foreach ($parts as $n => $k)
                                    <div class="min-h-0.5 {{ $series[$k][1] }} {{ $n === count($parts) - 1 ? 'rounded-t' : '' }}" style="flex: {{ (int) $r['values'][$k] }} 1 0%"></div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <template x-if="tip !== null">
                <div class="pointer-events-none absolute bottom-full z-10 mb-2 w-max max-w-64 -translate-x-1/2 rounded-xl bg-ink-900 px-3 py-2 text-xs text-white shadow-lift stay-dark" :style="'left: clamp(5rem, ' + ((tip + 0.5) / rows.length * 100) + '%, calc(100% - 5rem))'" role="status">
                    <p class="font-semibold text-ink-200" x-text="rows[tip].title"></p>
                    <template x-for="(value, s) in rows[tip].values" :key="s">
                        <p class="mt-0.5 flex items-center gap-2" x-show="value > 0 || rows[tip].values.length === 1"><b class="tabular-nums" x-text="value.toLocaleString()"></b> <span class="text-ink-300" x-text="names[s]"></span></p>
                    </template>
                    <p class="mt-0.5 text-ink-300" x-show="rows[tip].values.length > 1 && rows[tip].values.every((v) => v === 0)">None</p>
                </div>
            </template>
        </div>
    </div>
    <div class="mt-2 ml-10 flex h-4 text-[11px] text-ink-500" aria-hidden="true">
        @foreach ($rows as $i => $r)
            <span class="relative min-w-0 flex-1">@if ($i % $labelEvery === 0)<span class="absolute left-1/2 -translate-x-1/2 whitespace-nowrap">{{ $r['label'] }}</span>@endif</span>
        @endforeach
    </div>
    {{ $slot }}
    @if ($table !== false)
        <details class="mt-5 border-t border-ink-100 pt-4">
            <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
            <div class="mt-3 max-h-80 overflow-auto">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 bg-white text-xs font-bold tracking-wide text-ink-500 uppercase">
                        <tr>
                            <th class="py-2 pr-3">{{ $unit }}</th>
                            @foreach ($series as [$label])
                                <th class="px-3 py-2 text-right">{{ $label }}</th>
                            @endforeach
                            @if ($many)<th class="py-2 pl-3 text-right">All</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100 tabular-nums">
                        @foreach ($rows as $i => $r)
                            @continue($sums[$i] === 0 && count($rows) > 31)
                            <tr>
                                <td class="py-1.5 pr-3 text-ink-800">{{ $r['title'] }}</td>
                                @foreach ($keys as $k)
                                    <td class="px-3 py-1.5 text-right">{{ number_format((int) ($r['values'][$k] ?? 0)) }}</td>
                                @endforeach
                                @if ($many)<td class="py-1.5 pl-3 text-right font-semibold">{{ number_format($sums[$i]) }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (count($rows) > 31)<p class="mt-2 text-xs text-ink-500">Rows with nothing are left out.</p>@endif
            </div>
        </details>
    @endif
</div>
