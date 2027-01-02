{{-- Contacts › Analytics (Contacts\ContactAnalyticsController, App\Services\Crm\CustomerAnalytics): how the host's
     contacts behave across their meetings and webinars. One period, tag, meeting and source for everything on the
     page; each choice opens as a window (meet-choices.js). Starter: on the free plan, a locked preview.
     Charts are drawn like Products › Reports. Colours (validated for colour blindness, light and dark: the 500–600
     steps stay the same in the dark look): one series brand-600; sources in a fixed order, brand-600, sky-600,
     lemon-500, violet-500, accent-600, ink-500; product codes sky-600 beside clicks brand-600. Every chart has a
     table view, and its numbers are written beside it. --}}
@php
    use App\Models\CrmContact;
    use App\Services\Crm\ContactSearch;
    use App\Services\Crm\CustomerAnalytics;
    use App\Services\Crm\Engagement;
    use App\Services\Selling\ProductReports;
    $keep = array_filter(['tag' => $filters['tag'], 'meeting' => $filters['meeting'], 'source' => $filters['source']]);
    $here = fn (array $change) => route('contacts.analytics', array_filter(['range' => $filters['range']] + $keep) + $change);
    $sourceColours = ['form' => 'bg-brand-600', 'webinar' => 'bg-sky-600', 'booking' => 'bg-lemon-500', 'join' => 'bg-violet-500', 'import' => 'bg-accent-600', 'manual' => 'bg-ink-500'];
    $percent = fn (int $n, int $of) => $of > 0 ? (int) round($n * 100 / $of) : 0;
    $chosenTag = $filters['tag'] ? $tags->firstWhere('id', $filters['tag']) : null;
    $chosenRoom = $filters['meeting'] ? $meetings->firstWhere('id', $filters['meeting']) : null;
@endphp
<x-layouts.app title="Customer analytics" heading="Contacts" subheading="How your people behave: who comes, how long they stay, what they click.">
    <div class="space-y-6" data-analytics>
        @include('contacts.partials.tabs', ['current' => 'analytics'])

        @unless ($paid)
            <x-ui.card class="border border-amber-200 bg-amber-50" data-analytics-upgrade>
                <div class="flex flex-wrap items-center gap-4">
                    <x-lucide-chart-no-axes-combined class="size-8 shrink-0 text-amber-600" />
                    <div class="min-w-0 flex-[1_1_14rem]">
                        <h2 class="text-base font-bold text-ink-900">Customer analytics is on the Starter plan</h2>
                        <p class="mt-1 text-sm text-ink-700">See who comes back, how long people stay, when they arrive and leave, who clicks your products, and an engagement score for every contact. Your contacts and what they did are kept on every plan: upgrade and it is all here.</p>
                    </div>
                    <x-ui.button :href="route('billing.index').'#plans'" icon="sparkles">See plans</x-ui.button>
                </div>
            </x-ui.card>

            {{-- what the page shows, locked: shapes only, no numbers --}}
            <div class="relative" data-analytics-locked>
                <div class="pointer-events-none space-y-6 opacity-60 blur-[3px] select-none" aria-hidden="true">
                    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
                        @foreach (['Contacts', 'Came at least once', 'Showed up', 'Average stay'] as $label)
                            <div class="card p-5"><p class="text-sm font-semibold text-ink-600">{{ $label }}</p><div class="mt-3 h-8 w-20 rounded-lg bg-ink-100"></div></div>
                        @endforeach
                    </div>
                    <div class="card p-5">
                        <p class="text-base font-bold text-ink-900">New contacts by day</p>
                        <div class="mt-4 flex h-40 items-end gap-1.5">
                            @foreach ([30, 55, 40, 70, 35, 80, 60, 45, 90, 50, 65, 75, 40, 85] as $h)
                                <div class="flex-1 rounded-t bg-brand-600/50" style="height: {{ $h }}%"></div>
                            @endforeach
                        </div>
                    </div>
                    <div class="grid gap-6 lg:grid-cols-2">
                        <div class="card space-y-3 p-5">
                            <p class="text-base font-bold text-ink-900">From registering to buying</p>
                            @foreach ([100, 72, 51, 24, 11] as $w)
                                <div class="h-6 rounded bg-brand-600/50" style="width: {{ $w }}%"></div>
                            @endforeach
                        </div>
                        <div class="card p-5">
                            <p class="text-base font-bold text-ink-900">Engagement scores</p>
                            <div class="mt-4 flex h-32 items-end gap-1">
                                @foreach ([20, 35, 50, 70, 60, 45, 30, 25, 15, 10] as $h)
                                    <div class="flex-1 rounded-t bg-brand-600/50" style="height: {{ $h }}%"></div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
                <div class="absolute inset-0 grid place-items-center">
                    <span class="inline-flex items-center gap-2 rounded-2xl bg-white px-4 py-3 text-sm font-bold text-ink-900 shadow-lift ring-1 ring-ink-100"><x-lucide-lock class="size-4" /> On the Starter plan</span>
                </div>
            </div>
        @else
            @php
                $t = $report['totals'];
                $period = $report['period'];
                $unit = ['day' => 'day', 'week' => 'week', 'month' => 'month'][$period['group']];
                $nobody = $t['contacts'] === 0;
                $inPeriod = $filters['range'] === 'all' ? 'so far' : 'in the ' . mb_strtolower($period['label']);
            @endphp

            {{-- One row of filters, above everything they change --}}
            <form method="GET" action="{{ route('contacts.analytics') }}" class="flex flex-wrap items-center gap-3" data-analytics-filters>
                <input type="hidden" name="range" value="{{ $filters['range'] }}">
                <nav class="flex flex-wrap gap-1 rounded-xl bg-white p-1 shadow-soft ring-1 ring-ink-100" aria-label="Time">
                    @foreach (CustomerAnalytics::RANGES as $key => $label)
                        <a href="{{ route('contacts.analytics', ['range' => $key] + $keep) }}" @if ($filters['range'] === (string) $key) aria-current="true" @endif
                            class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-semibold transition {{ $filters['range'] === (string) $key ? 'bg-ink-900 text-white' : 'text-ink-600 hover:bg-ink-50 hover:text-ink-900' }}">
                            @if ($filters['range'] === (string) $key)<x-lucide-check class="size-3.5" />@endif {{ $label }}
                        </a>
                    @endforeach
                </nav>
                <label class="sr-only" for="anTag">Tag</label>
                <select id="anTag" name="tag" class="field w-auto max-w-52 py-2" onchange="this.form.submit()">
                    <option value="">Every tag</option>
                    @foreach ($tags as $tag)
                        <option value="{{ $tag->id }}" @selected($filters['tag'] === $tag->id)>{{ $tag->name }}</option>
                    @endforeach
                </select>
                <label class="sr-only" for="anMeeting">Meeting or webinar</label>
                <select id="anMeeting" name="meeting" class="field w-auto max-w-56 py-2" onchange="this.form.submit()">
                    <option value="">Every meeting and webinar</option>
                    @foreach ($meetings as $m)
                        <option value="{{ $m->id }}" @selected($filters['meeting'] === $m->id)>{{ $m->title }}{{ $m->scheduledAt ? ' · ' . $m->scheduledAt->format('M j') : '' }}{{ $m->delete_status !== 'active' ? ' (deleted)' : '' }}</option>
                    @endforeach
                </select>
                <label class="sr-only" for="anSource">Came from</label>
                <select id="anSource" name="source" class="field w-auto max-w-52 py-2" onchange="this.form.submit()">
                    <option value="">Came from anywhere</option>
                    @foreach (CrmContact::SOURCES as $key => $label)
                        <option value="{{ $key }}" @selected($filters['source'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <noscript><button type="submit" class="btn btn-light btn-sm">Show</button></noscript>
                @if ($keep)
                    <a href="{{ route('contacts.analytics', ['range' => $filters['range']]) }}" class="btn btn-ghost btn-sm"><x-lucide-x class="size-3.5" /> Everyone</a>
                @endif
                <p class="w-full text-xs text-ink-500 sm:ml-auto sm:w-auto">{{ $period['from']->format('M j, Y') }} to today · Philippine time</p>
            </form>

            @if ($nobody)
                <x-ui.card class="text-center" data-analytics-empty>
                    <x-lucide-chart-no-axes-combined class="mx-auto size-10 text-ink-300" aria-hidden="true" />
                    <h2 class="mt-3 text-base font-bold text-ink-900">{{ $keep ? 'Nobody in your contacts matches these filters' : 'No contacts yet' }}</h2>
                    <p class="mx-auto mt-1 max-w-xl text-sm text-ink-600">Everyone who registers on a join form, books a time or joins signed in is saved to your contacts with what they did. Their numbers show here.</p>
                    <a href="{{ $keep ? route('contacts.analytics', ['range' => $filters['range']]) : route('contacts.index') }}" class="btn btn-light btn-sm mt-4">{{ $keep ? 'Show everyone' : 'Go to Contacts' }}</a>
                </x-ui.card>
            @else
                {{-- Key numbers --}}
                @php
                    $tiles = [
                        ['Contacts', number_format($t['contacts']), 'contact-round', $keep ? 'With these filters' : 'Everyone in your contacts'],
                        ['New', number_format($t['new']), 'user-plus', $filters['range'] === 'all' ? 'All time' : 'First seen in the ' . mb_strtolower($period['label'])],
                        ['Came at least once', number_format($t['came']), 'log-in', 'To a meeting or webinar'],
                        ['Showed up', $t['showRate'] !== null ? $t['showRate'] . '%' : '—', 'calendar-check', $t['showBase'] ? 'Of ' . ProductReports::plural($t['showBase'], 'registration', 'registrations') . ' for meetings that ran' : 'No registrations for meetings that ran'],
                        ['Average stay', $t['stay'] !== null ? $t['stay'] . '%' : '—', 'hourglass', 'Of each event they came to'],
                        ['Clicked a product', number_format($t['clicked']), 'mouse-pointer-click', $t['came'] ? $percent($t['clicked'], $t['came']) . '% of those who came' : 'In your meetings and webinars'],
                        ['Typed a code', number_format($t['coded']), 'message-square-text', 'A product’s code, in the chat'],
                        ['Came back', number_format($t['repeat']), 'repeat', 'Came to 2 or more events'],
                    ];
                @endphp
                <div class="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4" data-analytics-tiles>
                    @foreach ($tiles as [$label, $value, $icon, $hint])
                        <div class="card p-4 sm:p-5" data-tile="{{ \Illuminate\Support\Str::slug($label) }}">
                            <div class="flex items-center gap-2 text-sm font-semibold text-ink-600"><x-dynamic-component :component="'lucide-' . $icon" class="size-4 shrink-0 text-ink-400" /> {{ $label }}</div>
                            <p class="mt-2 text-2xl font-extrabold tracking-tight text-ink-900 tabular-nums sm:text-3xl" data-tile-value>{{ $value }}</p>
                            <p class="mt-1 text-xs text-ink-500">{{ $hint }}</p>
                        </div>
                    @endforeach
                </div>

                {{-- Groups to reach: each opens the Contacts list with the same people --}}
                <x-ui.card data-analytics-segments>
                    <h2 class="text-base font-bold text-ink-900">Groups to reach</h2>
                    <p class="text-sm text-ink-600">Each opens your contacts with just these people, to tag, e-mail or export.</p>
                    <ul class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($report['segments'] as $seg)
                            <li>
                                <a href="{{ route('contacts.index', $seg['list']) }}" class="flex h-full items-start gap-3 rounded-2xl p-3 ring-1 ring-ink-100 transition hover:bg-ink-50 hover:ring-ink-200" data-segment="{{ $seg['key'] }}" data-segment-count="{{ $seg['count'] }}">
                                    <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-dynamic-component :component="'lucide-' . $seg['icon']" class="size-4" /></span>
                                    <span class="min-w-0 flex-1">
                                        <span class="flex items-baseline justify-between gap-2"><span class="font-semibold text-ink-900">{{ $seg['label'] }}</span><span class="text-lg font-extrabold text-ink-900 tabular-nums">{{ number_format($seg['count']) }}</span></span>
                                        <span class="block text-xs text-ink-600">{{ $seg['hint'] }}</span>
                                        @if ($seg['count'])
                                            <span class="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-brand-700">Open {{ $seg['count'] === 1 ? 'this contact' : 'these ' . number_format($seg['count']) . ' contacts' }} <x-lucide-arrow-right class="size-3" /></span>
                                        @else
                                            <span class="mt-1 block text-xs font-semibold text-ink-500">Nobody right now</span>
                                        @endif
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>

                {{-- New contacts over time, by where they came from --}}
                @php($nc = $report['newContacts'])
                <x-ui.card data-analytics-new>
                    <h2 class="text-base font-bold text-ink-900">New contacts by {{ $unit }}</h2>
                    <p class="text-sm text-ink-600">{{ ProductReports::plural($nc['total'], 'new contact', 'new contacts') }}, by where they first came from. Point at a {{ $unit }} to see its numbers.</p>
                    @if ($nc['total'] === 0)
                        <p class="mt-4 rounded-xl bg-ink-50 px-4 py-6 text-center text-sm text-ink-500">Nobody new {{ $inPeriod }}.</p>
                    @else
                        <x-crm.columns class="mt-4" :name="'New contacts by ' . $unit" :unit="ucfirst($unit)"
                            :rows="array_map(fn ($b) => ['title' => $b['title'], 'label' => $b['label'], 'values' => $b['sources']], $nc['buckets'])"
                            :series="collect($nc['sources'])->mapWithKeys(fn ($s) => [$s => [CrmContact::SOURCES[$s], $sourceColours[$s]]])->all()" />
                    @endif
                </x-ui.card>

                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    {{-- The funnel --}}
                    <x-ui.card data-analytics-funnel>
                        <h2 class="text-base font-bold text-ink-900">From registering to buying</h2>
                        <p class="text-sm text-ink-600">Each step counts people who also did every step before it.</p>
                        <ol class="mt-4 space-y-3">
                            @foreach ($report['funnel'] as $i => $step)
                                <li data-funnel-step="{{ $step['key'] }}">
                                    <div class="flex items-baseline justify-between gap-3 text-sm">
                                        <a href="{{ route('contacts.index', $step['list']) }}" class="min-w-0 truncate font-semibold text-ink-900 hover:text-brand-700">{{ $step['label'] }}</a>
                                        <span class="shrink-0 text-ink-700 tabular-nums"><b class="text-ink-900">{{ number_format($step['count']) }}</b> · {{ $step['percent'] }}%</span>
                                    </div>
                                    <div class="mt-1 h-3 w-full rounded bg-ink-100" role="img" aria-label="{{ $step['label'] }}: {{ number_format($step['count']) }}, {{ $step['percent'] }}% of the first step">
                                        <div class="h-full rounded bg-brand-600" style="width: {{ max($step['count'] ? 1 : 0, $step['percent']) }}%"></div>
                                    </div>
                                    @if ($i > 0 && $report['funnel'][$i - 1]['count'] > 0)
                                        <p class="mt-0.5 text-xs text-ink-500">{{ $percent($step['count'], $report['funnel'][$i - 1]['count']) }}% of the step before</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                        <details class="mt-5 border-t border-ink-100 pt-4">
                            <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                            <table class="mt-3 w-full text-left text-sm">
                                <thead class="text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Step</th><th class="px-3 py-2 text-right">People</th><th class="py-2 pl-3 text-right">Of the first</th></tr></thead>
                                <tbody class="divide-y divide-ink-100 tabular-nums">
                                    @foreach ($report['funnel'] as $step)
                                        <tr><td class="py-1.5 pr-3 text-ink-800">{{ $step['label'] }}</td><td class="px-3 py-1.5 text-right">{{ number_format($step['count']) }}</td><td class="py-1.5 pl-3 text-right">{{ $step['percent'] }}%</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </details>
                    </x-ui.card>

                    {{-- When people arrive --}}
                    @php($ar = $report['arrivals'])
                    <x-ui.card data-analytics-arrivals>
                        <h2 class="text-base font-bold text-ink-900">When people arrive</h2>
                        @if ($ar['total'] === 0)
                            <p class="text-sm text-ink-600">When each person first came in, against the start.</p>
                            <p class="mt-4 rounded-xl bg-ink-50 px-4 py-6 text-center text-sm text-ink-500">Nobody came in {{ $filters['range'] === 'all' ? 'so far' : 'during the ' . mb_strtolower($period['label']) }}.</p>
                        @else
                            <p class="text-sm text-ink-600"><b class="text-ink-900">{{ $percent($ar['early'], $ar['total']) }}%</b> came early, <b class="text-ink-900">{{ $percent($ar['onTime'], $ar['total']) }}%</b> on time and <b class="text-ink-900">{{ $percent($ar['late'], $ar['total']) }}%</b> late, of {{ ProductReports::plural($ar['total'], 'arrival', 'arrivals') }}.</p>
                            @php($arMax = max(1, ...array_column($ar['bands'], 'count')))
                            <ul class="mt-4 space-y-3">
                                @foreach ($ar['bands'] as $band)
                                    <li data-arrival="{{ $band['key'] }}">
                                        <div class="flex items-baseline justify-between gap-3 text-sm"><span class="text-ink-800">{{ $band['label'] }}</span><span class="text-ink-700 tabular-nums"><b class="text-ink-900">{{ number_format($band['count']) }}</b> · {{ $percent($band['count'], $ar['total']) }}%</span></div>
                                        <div class="mt-1 h-3 w-full" role="img" aria-label="{{ $band['label'] }}: {{ number_format($band['count']) }}"><div class="h-full rounded bg-brand-600" style="width: {{ round($band['count'] / $arMax * 100, 2) }}%; {{ $band['count'] ? 'min-width: 3px' : '' }}"></div></div>
                                    </li>
                                @endforeach
                            </ul>
                            <details class="mt-5 border-t border-ink-100 pt-4">
                                <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                                <table class="mt-3 w-full text-left text-sm">
                                    <thead class="text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Came in</th><th class="py-2 pl-3 text-right">People</th></tr></thead>
                                    <tbody class="divide-y divide-ink-100 tabular-nums">
                                        @foreach ($ar['bands'] as $band)
                                            <tr><td class="py-1.5 pr-3 text-ink-800">{{ $band['label'] }}</td><td class="py-1.5 pl-3 text-right">{{ number_format($band['count']) }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </details>
                        @endif
                    </x-ui.card>
                </div>

                {{-- When they leave: the audience over the latest run --}}
                @if ($tl = $report['timeline'])
                    <x-ui.card data-analytics-timeline>
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h2 class="text-base font-bold text-ink-900">How the audience went</h2>
                                <p class="text-sm text-ink-600">{{ $chosenRoom ? 'Its latest run' : 'The latest run' }}: <a href="{{ $tl['room']['url'] }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $tl['room']['title'] }}</a>, {{ $tl['day'] }}{{ $tl['start'] ? ', from ' . $tl['start'] : '' }}{{ $tl['end'] ? ' to ' . $tl['end'] : ($tl['running'] ? ', on now' : '') }}.</p>
                            </div>
                            <a href="{{ $tl['room']['url'] }}" class="btn btn-light btn-sm"><x-lucide-users-round class="size-3.5" /> Each person</a>
                        </div>
                        <p class="mt-3 text-sm text-ink-700">
                            {{ ProductReports::plural($tl['people'], 'person', 'people') }} came in · at most <b class="text-ink-900">{{ rtrim(rtrim(number_format($tl['peak'], 1), '0'), '.') }}</b> at once
                            @if ($tl['end'] && $tl['people']) · <b class="text-ink-900">{{ $percent($tl['stayedToEnd'], $tl['people']) }}%</b> stayed to the end @endif
                        </p>
                        <x-crm.audience class="mt-8" :timeline="$tl" />
                    </x-ui.card>
                @endif

                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    {{-- The spread of scores --}}
                    @php($sc = $report['scores'])
                    <x-ui.card data-analytics-scores>
                        <h2 class="text-base font-bold text-ink-900">Engagement scores</h2>
                        <p class="text-sm text-ink-600">
                            @if ($sc['people'])
                                {{ ProductReports::plural($sc['people'], 'person', 'people') }} who registered, came or did something {{ $inPeriod }}; {{ $sc['average'] }} on average.
                            @else
                                Nobody registered, came or did something {{ $inPeriod }}.
                            @endif
                        </p>
                        @if ($sc['people'])
                            <x-crm.columns class="mt-4" name="Engagement scores, in steps of 5" unit="Score" height="h-40" :every="5"
                                :rows="array_map(fn ($b) => ['title' => 'Score ' . $b['from'] . '–' . $b['to'], 'label' => (string) $b['from'], 'values' => ['people' => $b['count']]], $sc['bins'])"
                                :series="['people' => ['People', 'bg-brand-600']]" />
                            <ul class="mt-4 grid grid-cols-2 gap-2 text-sm">
                                @foreach (Engagement::BANDS as $key => [$label, $from, $colour])
                                    @php([$lo, $hi] = Engagement::bandRange($key))
                                    <li>
                                        <a href="{{ route('contacts.index', array_filter($report['list'] + ['score' => $key])) }}" class="flex items-center justify-between gap-2 rounded-xl px-3 py-2 ring-1 ring-ink-100 hover:bg-ink-50" data-band="{{ $key }}">
                                            <span class="min-w-0"><x-ui.badge :color="$colour">{{ $label }}</x-ui.badge> <span class="text-xs whitespace-nowrap text-ink-500">{{ $lo }}–{{ $hi }}</span></span>
                                            <b class="text-ink-900 tabular-nums">{{ number_format($sc['bands'][$key]) }}</b>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <details class="mt-4 rounded-xl bg-ink-50 px-4 py-3" data-score-explained>
                            <summary class="cursor-pointer text-sm font-semibold text-ink-800">How the score works</summary>
                            <p class="mt-2 text-sm text-ink-700">Every contact gets 0 to 100 from what they did in the period and meeting you picked (on their own page: everything):</p>
                            <ul class="mt-2 space-y-1 text-sm text-ink-700">
                                @foreach (Engagement::explained() as [$points, $words])
                                    <li class="flex gap-2"><b class="w-20 shrink-0 text-ink-900 tabular-nums">{{ $points }}</b><span>{{ $words }}</span></li>
                                @endforeach
                            </ul>
                            <p class="mt-2 text-xs text-ink-500">An event is one run of a meeting or webinar. When its length isn’t known, {{ Engagement::UNKNOWN_LENGTH / 60 }} minutes counts as all of it.</p>
                        </details>
                    </x-ui.card>

                    {{-- Coming back --}}
                    @php($back = $report['returning'])
                    @php($backMax = max(1, ...array_column($back, 'count')))
                    @php($backAll = array_sum(array_column($back, 'count')))
                    <x-ui.card data-analytics-returning>
                        <h2 class="text-base font-bold text-ink-900">Coming back</h2>
                        <p class="text-sm text-ink-600">How many events each person who came went to{{ $filters['range'] === 'all' ? '' : ' in the ' . mb_strtolower($period['label']) }}.</p>
                        @if ($backAll === 0)
                            <p class="mt-4 rounded-xl bg-ink-50 px-4 py-6 text-center text-sm text-ink-500">Nobody came in yet.</p>
                        @else
                            <ul class="mt-4 space-y-4">
                                @foreach ($back as $row)
                                    <li data-returning="{{ $row['times'] }}">
                                        <div class="flex items-baseline justify-between gap-3 text-sm">
                                            <a href="{{ route('contacts.index', $row['list']) }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $row['label'] }}</a>
                                            <span class="text-ink-700 tabular-nums"><b class="text-ink-900">{{ number_format($row['count']) }}</b> · {{ $percent($row['count'], $backAll) }}%</span>
                                        </div>
                                        <div class="mt-1 h-3 w-full" role="img" aria-label="{{ $row['label'] }}: {{ number_format($row['count']) }}"><div class="h-full rounded bg-brand-600" style="width: {{ round($row['count'] / $backMax * 100, 2) }}%; {{ $row['count'] ? 'min-width: 3px' : '' }}"></div></div>
                                    </li>
                                @endforeach
                            </ul>
                            <details class="mt-5 border-t border-ink-100 pt-4">
                                <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                                <table class="mt-3 w-full text-left text-sm">
                                    <thead class="text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Events</th><th class="py-2 pl-3 text-right">People</th></tr></thead>
                                    <tbody class="divide-y divide-ink-100 tabular-nums">
                                        @foreach ($back as $row)
                                            <tr><td class="py-1.5 pr-3 text-ink-800">{{ $row['label'] }}</td><td class="py-1.5 pl-3 text-right">{{ number_format($row['count']) }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </details>
                        @endif
                    </x-ui.card>
                </div>

                {{-- The most engaged --}}
                <x-ui.card padding="p-0" data-analytics-top>
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-ink-100 px-5 py-4">
                        <div>
                            <h2 class="text-base font-bold text-ink-900">Most engaged</h2>
                            <p class="text-sm text-ink-600">The highest scores {{ $inPeriod }}.</p>
                        </div>
                        @if ($report['top'])
                            <a href="{{ route('contacts.index', array_filter($report['list'] + ['sort' => 'score'])) }}" class="btn btn-light btn-sm"><x-lucide-arrow-down-wide-narrow class="size-3.5" /> All, most engaged first</a>
                        @endif
                    </div>
                    @if (! $report['top'])
                        <p class="px-5 py-8 text-center text-sm text-ink-500">Nobody yet.</p>
                    @else
                        <div class="relative overflow-x-auto">
                            <table class="w-full min-w-[40rem] text-left text-sm">
                                <thead class="bg-ink-50 text-xs font-semibold text-ink-500"><tr><th class="px-5 py-2.5">Contact</th><th class="px-3 py-2.5">Score</th><th class="px-3 py-2.5 text-right">Events</th><th class="px-3 py-2.5 text-right">Stayed</th><th class="px-3 py-2.5 text-right">Took part</th><th class="px-3 py-2.5 text-right">Clicks</th><th class="px-5 py-2.5 text-right">Codes</th></tr></thead>
                                <tbody class="divide-y divide-ink-100">
                                    @foreach ($report['top'] as $p)
                                        <tr data-top="{{ $p['id'] }}">
                                            <td class="px-5 py-3"><a href="{{ $p['url'] }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $p['name'] }}</a>@if ($p['email'] !== $p['name'])<p class="text-xs text-ink-500">{{ $p['email'] }}</p>@endif</td>
                                            <td class="px-3 py-3"><x-crm.score :stats="$p" /></td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($p['events']) }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ $p['stay'] !== null ? $p['stay'] . '%' : '—' }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($p['actions']) }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($p['clicks']) }}</td>
                                            <td class="px-5 py-3 text-right tabular-nums text-ink-700">{{ number_format($p['codes']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-ui.card>

                {{-- The best meetings and webinars --}}
                <x-ui.card padding="p-0" data-analytics-meetings>
                    <div class="border-b border-ink-100 px-5 py-4">
                        <h2 class="text-base font-bold text-ink-900">Best meetings and webinars</h2>
                        <p class="text-sm text-ink-600">The most people who came first. Took part: chat messages, poll answers, questions and raised hands.</p>
                    </div>
                    @if (! $report['meetings'])
                        <p class="px-5 py-8 text-center text-sm text-ink-500">Nobody came to one {{ $inPeriod }}.</p>
                    @else
                        <div class="relative overflow-x-auto">
                            <table class="w-full min-w-[40rem] text-left text-sm">
                                <thead class="bg-ink-50 text-xs font-semibold text-ink-500"><tr><th class="px-5 py-2.5">Meeting or webinar</th><th class="px-3 py-2.5 text-right">Came</th><th class="px-3 py-2.5 text-right">Showed up</th><th class="px-3 py-2.5 text-right">Stayed</th><th class="px-3 py-2.5 text-right">Took part</th><th class="px-3 py-2.5 text-right">Clicks</th><th class="px-5 py-2.5 text-right">Codes</th></tr></thead>
                                <tbody class="divide-y divide-ink-100">
                                    @foreach ($report['meetings'] as $m)
                                        <tr data-best="{{ $m['id'] }}">
                                            <td class="px-5 py-3"><a href="{{ $m['url'] }}" class="inline-flex items-center gap-2 font-semibold text-ink-900 hover:text-brand-700"><x-dynamic-component :component="'lucide-' . ($m['webinar'] ? 'presentation' : 'video')" class="size-4 shrink-0 text-ink-400" /> {{ $m['title'] }}</a></td>
                                            <td class="px-3 py-3 text-right font-semibold tabular-nums text-ink-900">{{ number_format($m['came']) }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ $m['showRate'] !== null ? $m['showRate'] . '%' : '—' }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ $m['stay'] !== null ? $m['stay'] . '%' : '—' }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($m['actions']) }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($m['clicks']) }}</td>
                                            <td class="px-5 py-3 text-right tabular-nums text-ink-700">{{ number_format($m['codes']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-ui.card>

                {{-- Product interest --}}
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    @php($pr = $report['products'])
                    <x-ui.card data-analytics-products>
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h2 class="text-base font-bold text-ink-900">Product interest</h2>
                                <p class="text-sm text-ink-600">Clicks and codes typed, by product.</p>
                            </div>
                            @if ($pr['rows'])
                                <div class="flex items-center gap-3 text-xs font-semibold text-ink-700" data-legend>
                                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand-600"></span> Clicks</span>
                                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-sky-600"></span> Codes</span>
                                </div>
                            @endif
                        </div>
                        @if (! $pr['rows'])
                            <p class="mt-4 rounded-xl bg-ink-50 px-4 py-6 text-center text-sm text-ink-500">No clicks or codes {{ $inPeriod }}. <a href="{{ route('products.index') }}" class="font-semibold text-brand-700 hover:underline">Products</a></p>
                        @else
                            <ul class="mt-4 space-y-4">
                                @foreach ($pr['rows'] as $row)
                                    <li data-product-interest>
                                        <div class="flex items-baseline justify-between gap-3 text-sm">
                                            <span class="min-w-0 truncate font-semibold text-ink-900">{{ $row['name'] }}</span>
                                            <span class="shrink-0 text-xs text-ink-600 tabular-nums"><b class="text-ink-900">{{ number_format($row['clicks']) }}</b> {{ $row['clicks'] === 1 ? 'click' : 'clicks' }} · <b class="text-ink-900">{{ number_format($row['codes']) }}</b> {{ $row['codes'] === 1 ? 'code' : 'codes' }} · {{ ProductReports::plural($row['people'], 'person', 'people') }}</span>
                                        </div>
                                        <div class="mt-1 flex h-3 w-full gap-0.5" role="img" aria-label="{{ $row['name'] }}: {{ $row['clicks'] }} clicks, {{ $row['codes'] }} codes">
                                            @if ($row['clicks'])<div class="h-full rounded-l bg-brand-600 {{ $row['codes'] ? '' : 'rounded-r' }}" style="width: {{ round($row['clicks'] / max(1, $pr['max']) * 100, 2) }}%; min-width: 3px"></div>@endif
                                            @if ($row['codes'])<div class="h-full rounded-r bg-sky-600 {{ $row['clicks'] ? '' : 'rounded-l' }}" style="width: {{ round($row['codes'] / max(1, $pr['max']) * 100, 2) }}%; min-width: 3px"></div>@endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                            <details class="mt-5 border-t border-ink-100 pt-4">
                                <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                                <table class="mt-3 w-full text-left text-sm">
                                    <thead class="text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Product</th><th class="px-3 py-2 text-right">Clicks</th><th class="px-3 py-2 text-right">Codes</th><th class="py-2 pl-3 text-right">People</th></tr></thead>
                                    <tbody class="divide-y divide-ink-100 tabular-nums">
                                        @foreach ($pr['rows'] as $row)
                                            <tr><td class="py-1.5 pr-3 text-ink-800">{{ $row['name'] }}</td><td class="px-3 py-1.5 text-right">{{ number_format($row['clicks']) }}</td><td class="px-3 py-1.5 text-right">{{ number_format($row['codes']) }}</td><td class="py-1.5 pl-3 text-right">{{ number_format($row['people']) }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </details>
                        @endif
                    </x-ui.card>

                    <x-ui.card data-analytics-product-tags>
                        <h2 class="text-base font-bold text-ink-900">Product interest by tag</h2>
                        <p class="text-sm text-ink-600">Of the people with each tag, how many clicked a product or typed a code.</p>
                        @if (! $report['productTags'])
                            <p class="mt-4 rounded-xl bg-ink-50 px-4 py-6 text-center text-sm text-ink-500">Nobody with a tag clicked or typed a code{{ $filters['range'] === 'all' ? '' : ' in the ' . mb_strtolower($period['label']) }}.</p>
                        @else
                            <ul class="mt-4 space-y-4">
                                @foreach ($report['productTags'] as $row)
                                    <li data-tag-interest="{{ $row['id'] }}">
                                        <div class="flex items-center justify-between gap-3 text-sm">
                                            <a href="{{ route('contacts.index', array_filter(['tag' => $row['id'], 'did' => 'clicked', 'meeting' => $filters['meeting'], 'source' => $filters['source'], 'days' => $report['list']['days']])) }}" class="min-w-0"><x-crm.tag :tag="['name' => $row['name'], 'color' => $row['color']]" /></a>
                                            <span class="shrink-0 text-xs text-ink-600 tabular-nums"><b class="text-ink-900">{{ number_format($row['people']) }}</b> of {{ number_format($row['tagged']) }} · {{ $row['percent'] }}%</span>
                                        </div>
                                        <div class="mt-1 h-3 w-full rounded bg-ink-100" role="img" aria-label="{{ $row['name'] }}: {{ $row['people'] }} of {{ $row['tagged'] }}"><div class="h-full rounded bg-brand-600" style="width: {{ $row['percent'] }}%; min-width: 3px"></div></div>
                                    </li>
                                @endforeach
                            </ul>
                            <details class="mt-5 border-t border-ink-100 pt-4">
                                <summary class="cursor-pointer text-sm font-semibold text-brand-700">Show as a table</summary>
                                <table class="mt-3 w-full text-left text-sm">
                                    <thead class="text-xs font-bold tracking-wide text-ink-500 uppercase"><tr><th class="py-2 pr-3">Tag</th><th class="px-3 py-2 text-right">Clicked or typed</th><th class="px-3 py-2 text-right">With the tag</th><th class="py-2 pl-3 text-right">Share</th></tr></thead>
                                    <tbody class="divide-y divide-ink-100 tabular-nums">
                                        @foreach ($report['productTags'] as $row)
                                            <tr><td class="py-1.5 pr-3 text-ink-800">{{ $row['name'] }}</td><td class="px-3 py-1.5 text-right">{{ number_format($row['people']) }}</td><td class="px-3 py-1.5 text-right">{{ number_format($row['tagged']) }}</td><td class="py-1.5 pl-3 text-right">{{ $row['percent'] }}%</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </details>
                        @endif
                    </x-ui.card>
                </div>
            @endif
        @endunless
    </div>
</x-layouts.app>
