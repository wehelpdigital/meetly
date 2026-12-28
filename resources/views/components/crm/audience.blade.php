@props(['timeline', 'height' => 'h-48'])
{{-- How many were in over one run (App\Services\Crm\SessionTimeline): the average audience of each slice of time as
     a stepped area with a 2px line, dashed lines where it started and ended, clock times under it, a tooltip on
     pointing, and "Show as a table". Colour: brand-600, the same in the light and dark looks. --}}
@php
    use App\Services\Selling\ProductReports;
    $t = $timeline;
    $ticks = ProductReports::ticks(max(1, (int) ceil($t['peak'])));
    $top = max(1, (int) end($ticks));
    $y = fn (float $v) => round(100 - $v / $top * 100, 3);
    $line = [];
    foreach ($t['audience'] as $s) {
        $line[] = $s['at'] . ',' . $y($s['average']);
        $line[] = round($s['at'] + $s['width'], 3) . ',' . $y($s['average']);
    }
    $area = '0,100 ' . implode(' ', $line) . ' 100,100';
@endphp
<div {{ $attributes }} x-data="{ tip: null, rows: @js(array_map(fn ($s) => ['label' => $s['label'], 'average' => $s['average'], 'at' => $s['at'] + $s['width'] / 2], $t['audience'])) }">
    <div class="flex gap-2">
        <div class="relative {{ $height }} w-8 shrink-0 text-right text-[11px] text-ink-500 tabular-nums" aria-hidden="true">
            @foreach ($ticks as $tick)
                <span class="absolute right-0 translate-y-1/2 leading-none" style="bottom: {{ round($tick / $top * 100, 2) }}%">{{ number_format($tick) }}</span>
            @endforeach
        </div>
        <div class="relative {{ $height }} min-w-0 flex-1" role="img" aria-label="The audience from {{ $t['from'] }} to {{ $t['to'] }}: at most {{ rtrim(rtrim(number_format($t['peak'], 1), '0'), '.') }} people at once on average{{ $t['start'] ? ', started ' . $t['start'] : '' }}{{ $t['end'] ? ', ended ' . $t['end'] : '' }}" data-audience>
            @foreach ($ticks as $tick)
                <div class="absolute inset-x-0 border-t {{ $tick === 0 ? 'border-ink-300' : 'border-ink-100' }}" style="bottom: {{ round($tick / $top * 100, 2) }}%" aria-hidden="true"></div>
            @endforeach
            <svg class="absolute inset-0 size-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                <polygon points="{{ $area }}" class="fill-brand-600/20" />
                <polyline points="{{ implode(' ', $line) }}" fill="none" class="stroke-brand-600" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
            </svg>
            @foreach (array_filter(['Start' => [$t['startAt'], $t['start']], 'End' => [$t['endAt'], $t['end']]], fn ($m) => $m[0] !== null) as $word => [$at, $time])
                <div class="pointer-events-none absolute inset-y-0 border-l-2 border-dashed border-ink-400" style="left: {{ $at }}%" aria-hidden="true">
                    <span class="absolute -top-5 {{ $at > 80 ? 'right-1' : 'left-1' }} whitespace-nowrap rounded bg-(--lj-surface) px-1 text-[11px] font-semibold text-ink-600">{{ $word }} {{ $time }}</span>
                </div>
            @endforeach
            {{-- what is under the pointer --}}
            <div class="absolute inset-0" x-on:mouseleave="tip = null" aria-hidden="true">
                @foreach ($t['audience'] as $i => $s)
                    <div class="absolute inset-y-0 hover:bg-ink-900/5" style="left: {{ $s['at'] }}%; width: {{ $s['width'] }}%" x-on:mouseenter="tip = {{ $i }}"></div>
                @endforeach
            </div>
            <template x-if="tip !== null">
                <div class="pointer-events-none absolute bottom-full z-10 mb-2 w-max -translate-x-1/2 rounded-xl bg-ink-900 px-3 py-2 text-xs text-white shadow-lift" :style="'left: clamp(4.5rem, ' + rows[tip].at + '%, calc(100% - 4.5rem))'" role="status">
                    <p class="font-semibold text-ink-200" x-text="rows[tip].label"></p>
                    <p class="mt-0.5"><b class="tabular-nums" x-text="rows[tip].average.toLocaleString()"></b> <span class="text-ink-300">in, on average</span></p>
                </div>
            </template>
        </div>
    </div>
    <div class="relative mt-2 ml-10 h-4 text-[11px] text-ink-500" aria-hidden="true">
        @foreach ($t['ticks'] as $i => $tick)
            {{-- every other time on a phone, so they don't run together --}}
            <span class="absolute -translate-x-1/2 whitespace-nowrap {{ $i % 2 && count($t['ticks']) > 4 ? 'max-sm:hidden' : '' }}" style="left: {{ $tick['at'] }}%">{{ $tick['label'] }}</span>
        @endforeach
    </div>
    {{ $slot }}
    <details class="mt-4 border-t border-ink-100 pt-4">
        <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
        <div class="mt-3 max-h-80 overflow-auto">
            <table class="w-full text-left text-sm">
                <thead class="sticky top-0 bg-white text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Time</th><th class="py-2 pl-3 text-right">In, on average</th></tr></thead>
                <tbody class="divide-y divide-ink-100 tabular-nums">
                    @foreach ($t['audience'] as $s)
                        <tr><td class="py-1.5 pr-3 text-ink-800">{{ $s['label'] }}</td><td class="py-1.5 pl-3 text-right">{{ $s['average'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
</div>
