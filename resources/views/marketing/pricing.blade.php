@use('App\Support\Plans')
@php
    $starter = $plans['starter'];
    $largest = collect($plans)->max('maxParticipants');
    $longest = collect($plans)->max('maxMeetingMinutes');
    $calcPlans = collect($plans)->map(fn ($p) => [
        'key' => $p['key'],
        'name' => $p['name'],
        'price' => $p['price'],
        'max' => $p['maxParticipants'],
        'maxMinutes' => $p['maxMeetingMinutes'],
        'largeHours' => intdiv($p['largeRoomMinutes'], 60),
        'active' => $p['active'],
        'canBuyHours' => Plans::canBuyHours($p['key']),
    ])->values();
    $packPlanNames = collect($hourPackPlans)->pluck('name')->implode(' and ');
    $check = '<svg class="mx-auto size-5 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-label="Included" role="img"><path d="M20 6 9 17l-5-5"/></svg>';
    $dash = '<span class="text-ink-300" aria-label="Not included">—</span>';
    $rows = [
        'Price' => [
            ['Monthly', fn ($p) => $p['price'] > 0 ? Plans::money($p['price']) : 'Free'],
            ['Yearly', fn ($p) => $p['yearlyPrice'] > 0 ? Plans::money($p['yearlyPrice']) : 'Free'],
        ],
        'Meetings' => [
            ['People per meeting', fn ($p) => 'Up to ' . $p['maxParticipants']],
            ['Longest meeting', fn ($p) => Plans::minutesLabel($p['maxMeetingMinutes'])],
            ['Meetings of up to ' . $standardMax . ' people', fn ($p) => $p['price'] > 0 ? 'Unlimited' : 'Up to ' . $p['maxParticipants'] . ' people'],
            ['Large rooms (' . ($standardMax + 1) . '+ people)', fn ($p) => $p['maxParticipants'] > $standardMax ? ($standardMax + 1) . '–' . $p['maxParticipants'] . ' people' : $dash],
            ['Large-room hours a month', fn ($p) => $p['largeRoomMinutes'] > 0 ? number_format(intdiv($p['largeRoomMinutes'], 60)) . ' hours' : $dash],
            ['Extra hour packs', fn ($p) => Plans::canBuyHours($p['key']) ? $check : $dash],
            ['Screen share, chat, reactions, captions, lobby', fn ($p) => $check],
        ],
        'Studio & recording' => [
            ['Live Studio effects', fn ($p) => $check],
            ['Recording in the browser', fn ($p) => $check],
            ['Built-in editor', fn ($p) => $check],
            ['Recording storage', fn ($p) => Plans::storageLabel($p['storageMb'])],
            ['Meetly watermark on recordings', fn ($p) => $p['watermark'] ? 'Yes' : 'No watermark'],
            ['Share pages', fn ($p) => $check],
        ],
        'AI' => [
            ['AI transcripts a month', fn ($p) => number_format($p['transcriptionMinutes']) . ' min'],
            ['AI highlight clips', fn ($p) => $p['aiClips'] ? $check : $dash],
        ],
    ];
@endphp
<x-layouts.marketing
    title="Pricing: Free Plan, {{ Plans::money($starter['price']) }}/Month for {{ $starter['maxParticipants'] }} People · Meetly"
    description="Meetly plans in pesos: Free for {{ $plans['free']['maxParticipants'] }} people, Starter {{ Plans::money($starter['price']) }}/month for {{ $starter['maxParticipants'] }}, Pro and Business for big rooms. Pay with GCash or PayPal. No auto-renewal."
    :canonical="route('pricing')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Pricing" eyebrow="Pricing"
        title="Simple prices, <span class='text-gradient'>in pesos</span>"
        lead="Start free. Pay for a month or a year with GCash or PayPal when you need more. Nothing renews by itself.">
        <x-slot:below>
            <div class="mt-12">
                <x-marketing.plan-cards :plans="$plans" />
            </div>
            <p class="mt-8 text-center text-sm text-ink-500">Prices in Philippine pesos (₱). Only the host needs a plan; guests join free.</p>
        </x-slot:below>
    </x-marketing.page-hero>

    {{-- Large rooms explained + calculator --}}
    <section id="large-rooms" class="py-16 sm:py-24" aria-labelledby="large-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Large-room hours" id="large-title"
                title="Small meetings are unlimited. Big ones use hours."
                lead="Every meeting runs in one of two kinds of room, picked for you automatically." />

            <div class="mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 md:grid-cols-2">
                <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                    <div class="flex items-center gap-3">
                        <span class="grid size-11 place-items-center rounded-2xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100"><x-lucide-users class="size-5" /></span>
                        <div>
                            <h3 class="font-extrabold text-ink-900">Standard room</h3>
                            <p class="text-sm text-ink-500">2–{{ $standardMax }} people</p>
                        </div>
                    </div>
                    <p class="mt-4 text-sm leading-6 text-ink-600">Everyone connects browser to browser. On every paid plan these meetings are <strong class="text-ink-900">unlimited</strong> and never use large-room hours.</p>
                </div>
                <div class="rounded-3xl bg-ink-950 p-7 text-white shadow-lift">
                    <div class="flex items-center gap-3">
                        <span class="grid size-11 place-items-center rounded-2xl bg-brand-600 text-white"><x-lucide-building-2 class="size-5" /></span>
                        <div>
                            <h3 class="font-extrabold">Large room</h3>
                            <p class="text-sm text-ink-400">{{ $standardMax + 1 }}–{{ $largest }} people · {{ $packPlanNames }}</p>
                        </div>
                    </div>
                    <p class="mt-4 text-sm leading-6 text-ink-300">Runs on our media servers so big groups stay smooth. Measured in <strong class="text-white">attendee-hours</strong>: people × hours. A 2-hour class with 30 students uses 60 large-room hours.</p>
                </div>
            </div>

            {{-- Calculator --}}
            <div class="mx-auto mt-10 max-w-5xl overflow-hidden rounded-[2rem] bg-white shadow-lift ring-1 ring-ink-100"
                x-data="{
                    people: 25, hours: 1.5, meetings: 8,
                    plans: @js($calcPlans),
                    pack: @js(['hours' => (int) $hourPack['hours'], 'price' => (float) $hourPack['price'], 'validDays' => (int) $hourPack['validDays']]),
                    standardMax: {{ $standardMax }},
                    peso(n) { return '₱' + Math.round(n).toLocaleString('en-PH'); },
                    get large() { return this.people > this.standardMax; },
                    get attendeeHours() { return this.large ? Math.round(this.people * this.hours * this.meetings * 10) / 10 : 0; },
                    get result() {
                        let best = null;
                        for (const p of this.plans) {
                            if (!p.active || p.max < this.people || p.maxMinutes < this.hours * 60) continue;
                            let packs = 0;
                            if (this.large) {
                                const missing = this.attendeeHours - p.largeHours;
                                if (missing > 0) {
                                    if (!p.canBuyHours) continue;
                                    packs = Math.ceil(missing / this.pack.hours);
                                }
                            }
                            const cost = p.price + packs * this.pack.price;
                            if (!best || cost < best.cost) best = { plan: p, packs, cost };
                        }
                        return best;
                    },
                }">
                <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]">
                    <div class="p-6 sm:p-9">
                        <h3 class="flex items-center gap-2 text-lg font-extrabold text-ink-900"><x-lucide-calculator class="size-5 text-brand-600" /> Which plan do I need?</h3>
                        <p class="mt-1 text-sm text-ink-500">Move the sliders to match a typical month.</p>

                        <div class="mt-8 space-y-7">
                            <div>
                                <div class="flex items-baseline justify-between">
                                    <label for="calc-people" class="text-sm font-bold text-ink-800">People in a meeting</label>
                                    <span class="text-2xl font-extrabold text-ink-900 tabular-nums" x-text="people">25</span>
                                </div>
                                <input id="calc-people" type="range" min="2" max="{{ $largest }}" step="1" x-model.number="people" class="mt-3 w-full accent-brand-600">
                            </div>
                            <div>
                                <div class="flex items-baseline justify-between">
                                    <label for="calc-hours" class="text-sm font-bold text-ink-800">Hours per meeting</label>
                                    <span class="text-2xl font-extrabold text-ink-900 tabular-nums" x-text="hours">1.5</span>
                                </div>
                                <input id="calc-hours" type="range" min="0.5" max="{{ $longest / 60 }}" step="0.5" x-model.number="hours" class="mt-3 w-full accent-brand-600">
                            </div>
                            <div>
                                <div class="flex items-baseline justify-between">
                                    <label for="calc-meetings" class="text-sm font-bold text-ink-800">Meetings per month</label>
                                    <span class="text-2xl font-extrabold text-ink-900 tabular-nums" x-text="meetings">8</span>
                                </div>
                                <input id="calc-meetings" type="range" min="1" max="40" step="1" x-model.number="meetings" class="mt-3 w-full accent-brand-600">
                            </div>
                        </div>
                    </div>

                    <div class="relative bg-ink-950 p-6 text-white sm:p-9" aria-live="polite">
                        <div aria-hidden="true" class="absolute -top-16 -right-16 size-56 rounded-full bg-brand-600/40 blur-3xl"></div>
                        <template x-if="result">
                            <div class="relative">
                                <p class="text-xs font-bold tracking-wide text-ink-400 uppercase">We recommend</p>
                                <p class="mt-2 text-4xl font-extrabold tracking-tight" x-text="result.plan.name"></p>
                                <p class="mt-1 text-ink-300"><span class="text-2xl font-extrabold text-white" x-text="peso(result.cost)"></span> <span x-text="result.cost > 0 ? 'a month' : 'forever'"></span></p>

                                <dl class="mt-6 space-y-3 border-t border-white/10 pt-6 text-sm">
                                    <div class="flex justify-between gap-4">
                                        <dt class="text-ink-400">Room type</dt>
                                        <dd class="font-semibold" x-text="large ? 'Large room' : 'Standard room'"></dd>
                                    </div>
                                    <div class="flex justify-between gap-4">
                                        <dt class="text-ink-400">Large-room hours used</dt>
                                        <dd class="font-semibold tabular-nums" x-text="large ? attendeeHours.toLocaleString('en-PH') + ' of ' + result.plan.largeHours.toLocaleString('en-PH') + ' included' : 'None, unlimited'"></dd>
                                    </div>
                                    <div class="flex justify-between gap-4" x-show="result.packs > 0">
                                        <dt class="text-ink-400">Hour packs</dt>
                                        <dd class="font-semibold tabular-nums" x-text="result.packs + ' × ' + peso(pack.price)"></dd>
                                    </div>
                                    <div class="flex justify-between gap-4">
                                        <dt class="text-ink-400">Plan price</dt>
                                        <dd class="font-semibold tabular-nums" x-text="result.plan.price > 0 ? peso(result.plan.price) + '/month' : 'Free'"></dd>
                                    </div>
                                </dl>
                                @guest
                                    <a href="{{ route('register') }}" :href="'{{ route('register') }}?plan=' + result.plan.key" class="btn btn-lg btn-primary mt-7 w-full"><span x-text="'Start with ' + result.plan.name">Start free</span></a>
                                @else
                                    <a href="{{ route('billing.index') }}" class="btn btn-lg btn-primary mt-7 w-full">Go to billing</a>
                                @endguest
                                <p class="mt-3 text-xs text-ink-400" x-show="result.packs > 0">Hour packs last {{ $hourPack['validDays'] }} days, so unused hours carry over.</p>
                            </div>
                        </template>
                        <template x-if="!result">
                            <div class="relative">
                                <p class="text-xs font-bold tracking-wide text-ink-400 uppercase">Bigger than our plans</p>
                                <p class="mt-2 text-2xl font-extrabold">Let's talk</p>
                                <p class="mt-2 text-sm leading-6 text-ink-300">That's more than one plan covers. Tell us about your events and we'll help you plan it.</p>
                                <a href="{{ route('contact') }}" class="btn btn-lg btn-white mt-6 w-full">Contact sales</a>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- Hour pack + payments --}}
    <section class="pb-16 sm:pb-24">
        <div class="container-page grid grid-cols-1 gap-5 lg:grid-cols-3">
            <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-600 to-brand-800 p-7 text-white shadow-glow sm:p-8">
                <div aria-hidden="true" class="absolute -right-10 -bottom-16 size-48 rounded-full bg-white/10 blur-2xl"></div>
                <p class="relative text-xs font-bold tracking-wide text-brand-100 uppercase">Hour pack · {{ $packPlanNames }}</p>
                <p class="relative mt-3 text-4xl font-extrabold tracking-tight">+{{ $hourPack['hours'] }} hours</p>
                <p class="relative mt-1 text-lg font-semibold text-brand-100">{{ Plans::money($hourPack['price']) }} · valid {{ $hourPack['validDays'] }} days</p>
                <p class="relative mt-4 text-sm leading-6 text-brand-100">Extra large-room hours for a busy month: a conference, a recital, an enrollment week. Buy as many packs as you need from Billing.</p>
            </div>
            <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
                <p class="text-2xl font-extrabold text-[#0b6cff]">GCash</p>
                <p class="mt-3 text-sm leading-6 text-ink-600">Send the amount to our GCash account, then upload your receipt and reference number. Most payments are confirmed automatically; some are checked by a person.</p>
            </div>
            <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
                <p class="text-2xl font-extrabold text-[#003087]">Pay<span class="text-[#009cde]">Pal</span></p>
                <p class="mt-3 text-sm leading-6 text-ink-600">Pay with your PayPal balance or a card through PayPal's secure checkout. You're sent back to Meetly as soon as it's done.</p>
            </div>
        </div>
    </section>

    {{-- Full comparison --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="table-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Compare plans" id="table-title" title="Every plan, side by side" />
            <p class="mt-6 text-center text-xs font-semibold text-ink-500 md:hidden">Swipe the table sideways to see every plan <x-lucide-arrow-right class="inline size-3.5" /></p>
            <div class="mt-6 overflow-x-auto rounded-3xl bg-white shadow-soft ring-1 ring-ink-100 md:mt-12">
                <table class="w-full min-w-[46rem] text-sm">
                    <caption class="sr-only">Meetly plan comparison</caption>
                    <thead>
                        <tr class="border-b border-ink-100">
                            <th scope="col" class="sticky left-0 z-10 w-1/4 bg-white px-5 py-5 text-left text-xs font-bold tracking-wide text-ink-500 uppercase">Plan</th>
                            @foreach ($plans as $plan)
                                <th scope="col" class="px-4 py-5 text-center {{ $plan['key'] === 'starter' ? 'bg-brand-50/70' : '' }}">
                                    <span class="block text-base font-extrabold text-ink-900">{{ $plan['name'] }}</span>
                                    <span class="mt-0.5 block text-xs font-semibold text-ink-500">{{ $plan['price'] > 0 ? Plans::money($plan['price']) . '/month' : 'Free' }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($rows as $group => $groupRows)
                        <tbody class="divide-y divide-ink-100">
                            <tr class="bg-ink-50/80">
                                <th scope="colgroup" colspan="{{ count($plans) + 1 }}" class="sticky left-0 px-5 py-2.5 text-left text-xs font-extrabold tracking-wide text-ink-600 uppercase">{{ $group }}</th>
                            </tr>
                            @foreach ($groupRows as [$label, $value])
                                <tr>
                                    <th scope="row" class="sticky left-0 z-10 bg-white px-5 py-3.5 text-left font-semibold text-ink-800">{{ $label }}</th>
                                    @foreach ($plans as $plan)
                                        <td class="px-4 py-3.5 text-center text-ink-700 {{ $plan['key'] === 'starter' ? 'bg-brand-50/40' : '' }}">{!! $value($plan) !!}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
            <p class="mt-4 text-center text-xs text-ink-500">Large-room hours are attendee-hours (people × hours) and refill every monthly cycle. Hour packs are for {{ $packPlanNames }}.</p>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" title="Pricing questions" />

    <x-marketing.cta title="Start free today. Upgrade when you grow." />
</x-layouts.marketing>
