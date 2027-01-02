{{-- Products › Reports (ProductReportsController, App\Services\Selling\ProductReports): clicks on the products'
     buttons and codes typed in a chat or a comment, by day, product, where they came from and meeting, and who did
     it when LemonJuice knows them. One time range, product and meeting for everything on the page.
     Colours: clicks brand-800 (#783a00, dark zest), codes accent-600 (#ec3b2c): told apart by lightness too, for colour blindness.
     In the dark look brand-800 turns light zest (resources/css/dark.css), so the bars still differ in lightness. --}}
@php
    use App\Services\Selling\ProductReports;
    $period = $report['period'];
    $totals = $report['totals'];
    $before = $report['before'];
    $series = $report['series'];
    $keep = array_filter(['product' => $filters['product'], 'room' => $filters['room']]);
    $here = fn (array $change) => route('products.reports', array_filter(['range' => $filters['range']] + $keep) + $change);
    $peak = max(1, ...array_map(fn (array $s) => $s['clicks'] + $s['codes'], $series));
    $ticks = ProductReports::ticks($peak);
    $top = (int) end($ticks);
    $labelEvery = max(1, (int) ceil(count($series) / 7));
    $unit = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$period['group']];
    $nothing = $totals['clicks'] + $totals['codes'] === 0;
    $productMax = max(1, ...array_map(fn (array $p) => max($p['clicks'], $p['codes']), $report['products'] ?: [['clicks' => 0, 'codes' => 0]]));
    $roomMax = max(1, ...array_map(fn (array $r) => max($r['clicks'], $r['codes']), $report['rooms'] ?: [['clicks' => 0, 'codes' => 0]]));
    $tiles = [
        ['Clicks', $totals['clicks'], $before['clicks'] ?? null, 'mouse-pointer-click', 'On a product’s button, wherever it was'],
        ['People who clicked', $totals['people'], $before['people'] ?? null, 'users-round', 'One browser counted once a day'],
        ['Typed the code', $totals['codes'], $before['codes'] ?? null, 'message-square-text', 'In the chat or a Facebook or YouTube comment'],
        ['People LemonJuice knows', $totals['known'], $before['known'] ?? null, 'id-card', 'Who clicked or asked, by name'],
    ];
    $chosenProduct = $filters['product'] ? $productChoices->firstWhere('id', $filters['product']) : null;
    $chosenRoom = $filters['room'] ? $roomChoices->firstWhere('id', $filters['room']) : null;
@endphp
<x-layouts.app title="Product reports" heading="Products" subheading="Who clicked your products and typed their codes, and when.">
    <div class="space-y-6">
        @include('app.partials.selling-tabs', ['current' => 'reports'])

        @unless ($paid)
            <x-ui.card class="border border-amber-200 bg-amber-50">
                <div class="flex flex-wrap items-center gap-4">
                    <x-lucide-shopping-bag class="size-8 shrink-0 text-amber-600" />
                    <div class="min-w-0 flex-[1_1_14rem]">
                        <h2 class="text-base font-bold text-ink-900">Selling is on the Starter plan</h2>
                        <p class="mt-1 text-sm text-ink-700">On a paid plan, every click on a product and every code typed in your chat or a Facebook or YouTube comment is counted here. What you already have stays.</p>
                    </div>
                    <x-ui.button :href="route('billing.index').'#plans'" icon="sparkles">See plans</x-ui.button>
                </div>
            </x-ui.card>
        @endunless

        {{-- One row of filters, above everything they change --}}
        <form method="GET" action="{{ route('products.reports') }}" class="flex flex-wrap items-center gap-3" data-report-filters>
            <input type="hidden" name="range" value="{{ $filters['range'] }}">
            <nav class="flex flex-wrap gap-1 rounded-xl bg-white p-1 shadow-soft ring-1 ring-ink-100" aria-label="Time">
                @foreach (ProductReports::RANGES as $key => $label)
                    <a href="{{ route('products.reports', ['range' => $key] + $keep) }}" @if ($filters['range'] === (string) $key) aria-current="true" @endif
                        class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $filters['range'] === (string) $key ? 'bg-ink-900 text-white' : 'text-ink-600 hover:bg-ink-50 hover:text-ink-900' }}">
                        @if ($filters['range'] === (string) $key)<x-lucide-check class="size-3.5" />@endif {{ $label }}
                    </a>
                @endforeach
            </nav>
            <label class="sr-only" for="reportProduct">Product</label>
            <select id="reportProduct" name="product" class="field w-auto max-w-56 py-2" onchange="this.form.submit()">
                <option value="">Every product</option>
                @foreach ($productChoices as $choice)
                    <option value="{{ $choice->id }}" @selected($filters['product'] === $choice->id)>{{ $choice->name }}{{ $choice->code ? ' · ' . $choice->code : '' }}{{ $choice->trashed() ? ' (deleted)' : '' }}</option>
                @endforeach
            </select>
            <label class="sr-only" for="reportRoom">Meeting</label>
            <select id="reportRoom" name="room" class="field w-auto max-w-56 py-2" onchange="this.form.submit()">
                <option value="">Every meeting and webinar</option>
                @foreach ($roomChoices as $choice)
                    <option value="{{ $choice->id }}" @selected($filters['room'] === $choice->id)>{{ $choice->title }}</option>
                @endforeach
            </select>
            <noscript><button type="submit" class="btn btn-light btn-sm">Show</button></noscript>
            @if ($keep)
                <a href="{{ route('products.reports', ['range' => $filters['range']]) }}" class="btn btn-ghost btn-sm"><x-lucide-x class="size-3.5" /> Every product and meeting</a>
            @endif
            <p class="w-full text-xs text-ink-500 sm:ml-auto sm:w-auto">{{ $period['from']->format('M j, Y') }} to today · Philippine time</p>
        </form>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" data-report-tiles>
            @foreach ($tiles as [$label, $value, $was, $icon, $hint])
                @php($change = ProductReports::change($value, $was, (string) $period['compare']))
                <div class="card p-5" data-tile>
                    <div class="flex items-center gap-2 text-sm font-semibold text-ink-600"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 text-ink-400" /> {{ $label }}</div>
                    <p class="mt-2 text-3xl font-extrabold tracking-tight text-ink-900">{{ number_format($value) }}</p>
                    @if ($change)
                        <p class="mt-1 flex items-center gap-1 text-xs font-semibold {{ ['up' => 'text-brand-700', 'down' => 'text-red-700', 'same' => 'text-ink-500'][$change['tone']] }}">
                            <x-dynamic-component :component="'lucide-' . ['up' => 'trending-up', 'down' => 'trending-down', 'same' => 'minus'][$change['tone']]" class="size-3.5" /> {{ $change['text'] }}
                        </p>
                    @endif
                    <p class="mt-1 text-xs text-ink-500">{{ $hint }}</p>
                </div>
            @endforeach
        </div>

        @if ($nothing)
            <x-ui.card class="text-center" data-report-empty>
                <x-lucide-chart-column class="mx-auto size-10 text-ink-300" aria-hidden="true" />
                <h2 class="mt-3 text-base font-bold text-ink-900">No clicks or codes {{ $filters['range'] === 'all' ? 'yet' : 'in the ' . mb_strtolower($period['label']) }}{{ $chosenProduct ? ' for ' . $chosenProduct->name : '' }}{{ $chosenRoom ? ' in ' . $chosenRoom->title : '' }}</h2>
                <p class="mx-auto mt-1 max-w-xl text-sm text-ink-600">Show a product in a meeting or webinar (<b>Studio › Sell</b>), or copy its link from <a href="{{ route('products.index') }}" class="font-semibold text-brand-700 hover:underline">Products</a> and share it. Every click on its button and every code people type shows up here.</p>
                @if ($filters['range'] !== 'all')<a href="{{ $here(['range' => 'all']) }}" class="btn btn-light btn-sm mt-4">See all time</a>@endif
            </x-ui.card>
        @else
            {{-- Over time: stacked columns, clicks at the bottom, codes on top --}}
            <x-ui.card data-report-trend>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold text-ink-900">Clicks and codes by {{ $unit }}</h2>
                        <p class="text-sm text-ink-600">Point at a {{ $unit }} to see its numbers.</p>
                    </div>
                    <div class="flex items-center gap-4 text-xs font-semibold text-ink-700" aria-hidden="true">
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand-800"></span> Clicks</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-accent-600"></span> Typed the code</span>
                    </div>
                </div>

                <div class="mt-6" x-data="{ tip: null, rows: @js(array_map(fn ($s) => ['title' => $s['title'], 'clicks' => $s['clicks'], 'codes' => $s['codes']], $series)) }">
                    <div class="flex gap-2">
                        <div class="relative h-56 w-9 shrink-0 text-right text-[11px] text-ink-500 tabular-nums" aria-hidden="true">
                            @foreach ($ticks as $tick)
                                <span class="absolute right-0 translate-y-1/2 leading-none" style="bottom: {{ round($tick / $top * 100, 2) }}%">{{ $tick >= 10000 ? number_format($tick / 1000) . 'K' : number_format($tick) }}</span>
                            @endforeach
                        </div>
                        <div class="relative h-56 min-w-0 flex-1">
                            @foreach ($ticks as $tick)
                                <div class="absolute inset-x-0 border-t {{ $tick === 0 ? 'border-ink-300' : 'border-ink-100' }}" style="bottom: {{ round($tick / $top * 100, 2) }}%" aria-hidden="true"></div>
                            @endforeach
                            <div class="absolute inset-0 flex items-end" role="list" aria-label="Clicks and codes by {{ $unit }}">
                                @foreach ($series as $i => $s)
                                    @php($sum = $s['clicks'] + $s['codes'])
                                    <div role="listitem" tabindex="0" class="group relative flex h-full min-w-0 flex-1 items-end justify-center rounded-md outline-none hover:bg-ink-50 focus-visible:bg-ink-50 focus-visible:ring-2 focus-visible:ring-brand-500"
                                        x-on:mouseenter="tip = {{ $i }}" x-on:mouseleave="tip = null" x-on:focus="tip = {{ $i }}" x-on:blur="tip = null"
                                        aria-label="{{ $s['title'] }}: {{ ProductReports::plural($s['clicks'], 'click', 'clicks') }}, {{ ProductReports::plural($s['codes'], 'code typed', 'codes typed') }}" data-column>
                                        @if ($sum > 0)
                                            <div class="flex w-[70%] max-w-6 flex-col transition group-hover:opacity-85" style="height: {{ round($sum / $top * 100, 2) }}%; min-height: 3px">
                                                @if ($s['codes'])
                                                    <div class="shrink-0 rounded-t bg-accent-600 {{ $s['clicks'] ? '' : 'flex-1' }}" style="{{ $s['clicks'] ? 'height: ' . round($s['codes'] / $sum * 100, 2) . '%; min-height: 2px' : '' }}"></div>
                                                @endif
                                                @if ($s['clicks'])
                                                    <div class="min-h-0.5 flex-1 bg-brand-800 {{ $s['codes'] ? 'mt-0.5' : 'rounded-t' }}"></div>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            <template x-if="tip !== null">
                                <div class="pointer-events-none absolute bottom-full z-10 mb-2 w-max -translate-x-1/2 rounded-xl bg-ink-900 px-3 py-2 text-xs text-white shadow-lift" :style="'left: clamp(4.5rem, ' + ((tip + 0.5) / rows.length * 100) + '%, calc(100% - 4.5rem))'" role="status">
                                    <p class="font-semibold text-ink-200" x-text="rows[tip].title"></p>
                                    <p class="mt-1 flex items-center gap-2"><span class="h-0.5 w-3 rounded bg-brand-300"></span><b class="tabular-nums" x-text="rows[tip].clicks.toLocaleString()"></b> <span class="text-ink-300" x-text="rows[tip].clicks === 1 ? 'click' : 'clicks'"></span></p>
                                    <p class="flex items-center gap-2"><span class="h-0.5 w-3 rounded bg-accent-400"></span><b class="tabular-nums" x-text="rows[tip].codes.toLocaleString()"></b> <span class="text-ink-300" x-text="rows[tip].codes === 1 ? 'code typed' : 'codes typed'"></span></p>
                                </div>
                            </template>
                        </div>
                    </div>
                    <div class="mt-2 ml-11 flex h-4 text-[11px] text-ink-500" aria-hidden="true">
                        @foreach ($series as $i => $s)
                            <span class="relative min-w-0 flex-1">@if ($i % $labelEvery === 0)<span class="absolute left-1/2 -translate-x-1/2 whitespace-nowrap">{{ $s['label'] }}</span>@endif</span>
                        @endforeach
                    </div>
                </div>

                <details class="mt-5 border-t border-ink-100 pt-4">
                    <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                    <div class="mt-3 max-h-80 overflow-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 bg-white text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">{{ ucfirst($unit) }}</th><th class="px-3 py-2 text-right">Clicks</th><th class="py-2 pl-3 text-right">Typed the code</th></tr></thead>
                            <tbody class="divide-y divide-ink-100 tabular-nums">
                                @foreach (array_reverse(array_filter($series, fn ($s) => $s['clicks'] + $s['codes'] > 0)) as $s)
                                    <tr><td class="py-1.5 pr-3 text-ink-800">{{ $s['title'] }}</td><td class="px-3 py-1.5 text-right">{{ number_format($s['clicks']) }}</td><td class="py-1.5 pl-3 text-right">{{ number_format($s['codes']) }}</td></tr>
                                @endforeach
                            </tbody>
                            <tfoot class="border-t-2 border-ink-200 font-bold tabular-nums"><tr><td class="py-2 pr-3">Total</td><td class="px-3 py-2 text-right">{{ number_format($totals['clicks']) }}</td><td class="py-2 pl-3 text-right">{{ number_format($totals['codes']) }}</td></tr></tfoot>
                        </table>
                        <p class="mt-2 text-xs text-ink-500">{{ ucfirst($unit) }}s with nothing are left out.</p>
                    </div>
                </details>
            </x-ui.card>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                {{-- By product: two bars each, on one scale --}}
                <x-ui.card data-report-products>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="text-base font-bold text-ink-900">By product</h2>
                            <p class="text-sm text-ink-600">Most clicked first. Pick one to see only its numbers.</p>
                        </div>
                        <div class="flex items-center gap-3 text-xs font-semibold text-ink-700" aria-hidden="true">
                            <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand-800"></span> Clicks</span>
                            <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-accent-600"></span> Codes</span>
                        </div>
                    </div>
                    <ul class="mt-4 space-y-4" x-data="{ all: false }">
                        @foreach ($report['products'] as $i => $p)
                            <li @if ($i >= 8) x-show="all" x-cloak @endif data-product-row>
                                <div class="flex items-baseline justify-between gap-3 text-sm">
                                    <a href="{{ $here(['product' => $p['id']]) }}" class="min-w-0 truncate font-semibold text-ink-900 hover:text-brand-700" title="Only {{ $p['name'] }}">{{ $p['name'] }}</a>
                                    <span class="shrink-0 text-xs text-ink-500 tabular-nums">
                                        @if ($p['code'])<span class="mr-1 rounded bg-ink-50 px-1 font-mono text-ink-600 ring-1 ring-ink-100">{{ $p['code'] }}</span>@endif
                                        @if ($p['gone'])<span class="mr-1">deleted ·</span>@endif
                                        {{ ProductReports::plural($p['people'], 'person', 'people') }}
                                    </span>
                                </div>
                                <div class="mt-1.5 space-y-0.5" role="img" aria-label="{{ $p['name'] }}: {{ ProductReports::plural($p['clicks'], 'click', 'clicks') }}, {{ ProductReports::plural($p['codes'], 'code typed', 'codes typed') }}">
                                    @foreach ([['clicks', 'bg-brand-800'], ['codes', 'bg-accent-600']] as [$key, $colour])
                                        <div class="flex h-3 items-center gap-1.5">
                                            @if ($p[$key] > 0)<div class="h-2.5 rounded-r {{ $colour }}" style="width: {{ round($p[$key] / $productMax * 85, 2) }}%; min-width: 3px"></div>@endif
                                            <span class="text-xs font-bold text-ink-800 tabular-nums">{{ number_format($p[$key]) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </li>
                        @endforeach
                        @if (count($report['products']) > 8)
                            <li><button type="button" class="text-sm font-semibold text-brand-700 hover:underline" x-on:click="all = !all" x-text="all ? 'Show fewer' : 'Show all {{ count($report['products']) }}'">Show all</button></li>
                        @endif
                    </ul>
                </x-ui.card>

                {{-- Where they came from --}}
                <x-ui.card data-report-sources>
                    <h2 class="text-base font-bold text-ink-900">Where they came from</h2>
                    <p class="text-sm text-ink-600">Where people clicked a product’s button, and where they typed its code.</p>
                    @foreach ([['clicks', 'Clicks', 'bg-brand-800', 'No clicks in this time.'], ['codes', 'Codes typed in', 'bg-accent-600', 'No codes typed in this time.']] as [$key, $title, $colour, $none])
                        @php($list = $report['sources'][$key])
                        @php($most = max(1, ...array_column($list ?: [['n' => 0]], 'n')))
                        <h3 class="mt-5 text-xs font-bold tracking-wide text-ink-500 uppercase">{{ $title }}</h3>
                        @if ($list)
                            <ul class="mt-2 space-y-2">
                                @foreach ($list as $src)
                                    <li class="grid grid-cols-[8.5rem_minmax(0,1fr)] items-center gap-3 text-sm" role="img" aria-label="{{ $src['name'] }}: {{ number_format($src['n']) }}" data-source="{{ $key }}:{{ $src['key'] }}">
                                        <span class="truncate text-ink-700">{{ $src['name'] }}</span>
                                        <span class="flex h-3 items-center gap-1.5">
                                            <span class="h-2.5 rounded-r {{ $colour }}" style="width: {{ round($src['n'] / $most * 85, 2) }}%; min-width: 3px"></span>
                                            <span class="text-xs font-bold text-ink-800 tabular-nums">{{ number_format($src['n']) }}</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="mt-2 text-sm text-ink-500">{{ $none }}</p>
                        @endif
                    @endforeach
                </x-ui.card>
            </div>

            {{-- By meeting or webinar --}}
            @if ($report['rooms'])
                <x-ui.card data-report-rooms>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="text-base font-bold text-ink-900">By meeting and webinar</h2>
                            <p class="text-sm text-ink-600">Every time a meeting ran counts together. Its own Report tab has who came and how long they stayed.</p>
                        </div>
                        <div class="flex items-center gap-3 text-xs font-semibold text-ink-700" aria-hidden="true">
                            <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand-800"></span> Clicks</span>
                            <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-accent-600"></span> Codes</span>
                        </div>
                    </div>
                    <ul class="mt-4 grid grid-cols-1 gap-x-8 gap-y-4 md:grid-cols-2">
                        @foreach (array_slice($report['rooms'], 0, 12) as $r)
                            <li data-room-row>
                                <div class="flex items-baseline justify-between gap-3 text-sm">
                                    @if ($r['id'])
                                        <a href="{{ $here(['room' => $r['id']]) }}" class="min-w-0 truncate font-semibold text-ink-900 hover:text-brand-700" title="Only this meeting">{{ $r['title'] }}</a>
                                    @else
                                        <span class="min-w-0 truncate font-semibold text-ink-900">{{ $r['title'] }}</span>
                                    @endif
                                    @if ($r['url'])<a href="{{ $r['url'] }}" class="shrink-0 text-xs font-semibold text-brand-700 hover:underline">Its report</a>@endif
                                </div>
                                <div class="mt-1.5 space-y-0.5" role="img" aria-label="{{ $r['title'] }}: {{ ProductReports::plural($r['clicks'], 'click', 'clicks') }}, {{ ProductReports::plural($r['codes'], 'code typed', 'codes typed') }}">
                                    @foreach ([['clicks', 'bg-brand-800'], ['codes', 'bg-accent-600']] as [$key, $colour])
                                        <div class="flex h-3 items-center gap-1.5">
                                            @if ($r[$key] > 0)<div class="h-2.5 rounded-r {{ $colour }}" style="width: {{ round($r[$key] / $roomMax * 85, 2) }}%; min-width: 3px"></div>@endif
                                            <span class="text-xs font-bold text-ink-800 tabular-nums">{{ number_format($r[$key]) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if (count($report['rooms']) > 12)<p class="mt-4 text-xs text-ink-500">The 12 with the most clicks. Pick another in the list at the top.</p>@endif
                </x-ui.card>
            @endif
        @endif

        {{-- Who --}}
        <x-ui.card padding="p-0" data-report-people>
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-ink-100 px-5 py-4 sm:px-6">
                <div class="min-w-0">
                    <h2 class="text-base font-bold text-ink-900">Who clicked or typed a code</h2>
                    <p class="text-sm text-ink-600">When LemonJuice knows them: a guest in your meeting, someone who registered, a commenter’s name. One row per person and product.</p>
                    @if ($report['anonymous'])
                        <p class="mt-1 text-xs text-ink-500">{{ ProductReports::plural($report['anonymous'], 'click', 'clicks') }} came from people LemonJuice can’t name (from a live video’s reply, a shared link, or a webinar viewer who didn’t register).</p>
                    @endif
                </div>
                @if ($people->total())
                    <a href="{{ route('products.reports.export', array_filter(['range' => $filters['range']] + $keep)) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Download (CSV)</a>
                @endif
            </div>
            @if ($people->total())
                <div class="relative overflow-x-auto">
                    <table class="w-full min-w-[760px] text-left text-sm">
                        <thead class="bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                            <tr><th class="px-5 py-2.5 sm:px-6">Person</th><th class="px-3 py-2.5">Product</th><th class="px-3 py-2.5 text-right">Clicks</th><th class="px-3 py-2.5 text-right">Codes</th><th class="px-3 py-2.5">Where</th><th class="px-3 py-2.5">Meeting</th><th class="px-5 py-2.5 text-right sm:px-6">Last</th></tr>
                        </thead>
                        <tbody class="divide-y divide-ink-100">
                            @foreach ($people as $row)
                                <tr data-person>
                                    <td class="px-5 py-2.5 whitespace-nowrap sm:px-6"><span class="font-semibold text-ink-900">{{ $row['name'] }}</span>@if ($row['email'] && $row['email'] !== $row['name'])<span class="block text-xs text-ink-500">{{ $row['email'] }}</span>@endif</td>
                                    <td class="px-3 py-2.5 whitespace-nowrap text-ink-800">{{ $row['product']['name'] ?? 'A deleted product' }}@if ($row['product']['code'] ?? null) <span class="font-mono text-xs text-ink-500">{{ $row['product']['code'] }}</span>@endif</td>
                                    <td class="px-3 py-2.5 text-right tabular-nums">{{ number_format($row['clicks']) }}</td>
                                    <td class="px-3 py-2.5 text-right tabular-nums">{{ number_format($row['codes']) }}</td>
                                    <td class="min-w-44 px-3 py-2.5 text-ink-700">{{ implode(', ', $row['where']) }}</td>
                                    <td class="max-w-48 truncate px-3 py-2.5 text-ink-700">{{ $row['room'] ?? '—' }}</td>
                                    <td class="px-5 py-2.5 text-right whitespace-nowrap text-ink-600 sm:px-6">{{ $row['last']?->format('M j, g:i A') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-admin.pager :page="$people->currentPage()" :pages="$people->lastPage()" :total="$people->total()" />
            @else
                <p class="px-5 py-6 text-sm text-ink-500 sm:px-6">Nobody LemonJuice knows by name yet in this time. People show up here when they click in a meeting, come from a reminder e-mail, or type a code in the chat or a comment.</p>
            @endif
        </x-ui.card>

        <p class="text-xs text-ink-500">A product’s link goes to your shop, so LemonJuice can’t see who bought. These are the clicks and codes it can see. Your own clicks count too.</p>
    </div>
</x-layouts.app>
