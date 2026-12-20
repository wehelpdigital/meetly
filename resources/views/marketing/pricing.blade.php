@use('App\Support\Credits')
@use('App\Support\Plans')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
    $lowest = min(array_column($tiers, 'price'));
    $examples = collect([
        ['users', 'A class of 25', 25, 120, false],
        ['church', 'A meeting of 60', 60, 60, false],
        ['presentation', 'A webinar for ' . $pricing['maxWebinarPeople'], $pricing['maxWebinarPeople'], 60, true],
    ])->map(fn ($e) => [
        'icon' => $e[0], 'label' => $e[1], 'people' => $e[2], 'minutes' => $e[3],
        'credits' => Credits::estimate($e[2], $e[3], $e[4]),
        'cost' => Credits::priceFor(Credits::estimate($e[2], $e[3], $e[4])),
    ]);
    $webinarExample = Credits::estimate(200, 60, webinar: true);
    $check = '<svg class="mx-auto size-5 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-label="Included" role="img"><path d="M20 6 9 17l-5-5"/></svg>';
    $dash = '<span class="text-ink-300" aria-label="Not included">—</span>';
    $rows = [
        'Price' => [
            ['Monthly', fn ($p) => $p['price'] > 0 ? Plans::money($p['price']) : 'Free'],
            ['Yearly', fn ($p) => $p['yearlyPrice'] > 0 ? Plans::money($p['yearlyPrice']) : 'Free'],
        ],
        'Meetings & webinars' => [
            ['People per meeting', fn ($p) => 'Up to ' . $p['maxParticipants']],
            ['Longest meeting', fn ($p) => Plans::minutesLabel($p['maxMeetingMinutes'])],
            ['Meetings of up to ' . $standardMax . ' people', fn ($p) => $p['price'] > 0 ? 'Unlimited' : 'Up to ' . $p['maxParticipants'] . ' people'],
            ['Webinars (stage, raised hands, audience chat)', fn ($p) => $p['price'] > 0 ? $check : $dash],
            ['Meetings of ' . ($standardMax + 1) . '–' . $pricing['maxPeople'] . ' people', fn ($p) => $p['price'] > 0 ? 'With credits' : $dash],
            ['Webinars of ' . ($standardMax + 1) . '–' . $pricing['maxWebinarPeople'] . ' people', fn ($p) => $p['price'] > 0 ? 'With credits, ' . $pricing['viewersPerCredit'] . ' viewers to one' : $dash],
            ['Screen share, slides, chat, reactions, waiting room', fn ($p) => $check],
            ['Whiteboard and file sharing in the chat', fn ($p) => $check],
        ],
        'Studio & recording' => [
            ['Live Studio: scenes, sources, layers, audio mixer', fn ($p) => $check],
            ['Recording in the browser, saved on your computer', fn ($p) => $check],
            ['Meetly mark on recordings', fn ($p) => $p['watermark'] ? 'Yes' : 'No mark'],
            ['Storage (Studio library and shared files)', fn ($p) => Plans::storageLabel($p['storageMb']) . ($p['price'] > 0 ? ', more with credits' : '')],
        ],
        'Your brand, sign-ups & bookings' => [
            ['Your logo and colours on join pages and e-mails', fn ($p) => $p['price'] > 0 ? $check : $dash],
            ['Join forms with your own questions', fn ($p) => $p['price'] > 0 ? $check : $dash],
            ['E-mail reminders and your thank-you link', fn ($p) => $p['price'] > 0 ? $check : $dash],
            ['Who registered and joined, with CSV export', fn ($p) => $p['price'] > 0 ? $check : $dash],
            ['Webhooks to Zapier, Make or your app', fn ($p) => $p['price'] > 0 ? $check : $dash],
            ['Booking pages, in each visitor’s time zone', fn ($p) => $p['price'] > 0 ? $check : $dash],
        ],
    ];
@endphp
<x-layouts.marketing
    title="Pricing: Free, {{ Plans::money($starter['price']) }}/Month Starter & Credits · Meetly"
    description="Meetly in pesos: Free for {{ $free['maxParticipants'] }} people, {{ $starter['name'] }} {{ Plans::money($starter['price']) }}/month for {{ $starter['maxParticipants'] }}, and credits from {{ Plans::money($lowest) }} for big meetings and webinars. GCash or PayPal."
    :canonical="route('pricing')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Pricing" eyebrow="Pricing"
        title="Simple prices, <span class='text-gradient'>in pesos</span>"
        lead="Start free. Get {{ $starter['name'] }} for {{ Plans::money($starter['price']) }} a month. Need a bigger meeting or a webinar? Add credits and pay only for what you use.">
        <x-slot:below>
            <div class="mt-12">
                <x-marketing.plan-cards :plans="$plans" />
            </div>
            <p class="mt-8 text-center text-sm text-ink-500">Prices in Philippine pesos (₱). Only the host needs a plan; guests join free. <a href="#credits" class="font-semibold text-brand-700 hover:underline">More than {{ $standardMax }} people? See credits ↓</a></p>
        </x-slot:below>
    </x-marketing.page-hero>

    {{-- Credits explained + calculator --}}
    <section id="credits" class="scroll-mt-20 py-16 sm:py-24" aria-labelledby="credits-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Credits" id="credits-title"
                title="Big meetings and webinars: pay only for what you use"
                lead="Up to {{ $standardMax }} people is included in {{ $starter['name'] }}. Over {{ $standardMax }}, it uses credits, and a webinar needs a tenth of what a meeting does. No monthly webinar add-on." />

            <div class="mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 md:grid-cols-3">
                <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                    <span class="grid size-11 place-items-center rounded-2xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100"><x-lucide-users class="size-5" /></span>
                    <h3 class="mt-4 font-extrabold text-ink-900">Up to {{ $standardMax }} people: free</h3>
                    <p class="mt-2 text-sm leading-6 text-ink-600">Meetings and webinars of 2–{{ $standardMax }} people never use credits. Hold as many as you like on {{ $starter['name'] }}.</p>
                </div>
                <div class="rounded-3xl bg-ink-950 p-7 text-white shadow-lift">
                    <span class="grid size-11 place-items-center rounded-2xl bg-brand-600 text-white"><x-lucide-coins class="size-5" /></span>
                    <h3 class="mt-4 font-extrabold">1 credit = 1 person for 1 hour</h3>
                    <p class="mt-2 text-sm leading-6 text-ink-300">In a meeting, up to {{ $pricing['maxPeople'] }} people. In a webinar, up to {{ $pricing['maxWebinarPeople'] }} people, 1 credit is {{ $pricing['viewersPerCredit'] }} viewers for 1 hour: 200 people watching for an hour use {{ $webinarExample }} credits.</p>
                </div>
                <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                    <span class="grid size-11 place-items-center rounded-2xl bg-accent-50 text-accent-600 ring-1 ring-accent-100"><x-lucide-timer class="size-5" /></span>
                    <h3 class="mt-4 font-extrabold text-ink-900">Counted by the second</h3>
                    <p class="mt-2 text-sm leading-6 text-ink-600">People who join late or leave early cost less. If the room drops back to {{ $standardMax }} or fewer, it stops using credits.</p>
                </div>
            </div>

            <x-credits.calculator class="mx-auto mt-10 max-w-5xl" id-prefix="pricing-calc" :people="50" :hours="1.5">
                @guest
                    <a href="{{ route('register', ['plan' => 'starter']) }}" class="btn btn-lg btn-primary mt-7 w-full">
                        <span x-text="needsCredits ? 'Get {{ $starter['name'] }}, then add credits' : 'Start with {{ $starter['name'] }}'">Start with {{ $starter['name'] }}</span>
                    </a>
                @else
                    <a href="{{ route('billing.index') }}#credits" :href="needsCredits ? '{{ route('billing.index') }}?credits=' + buyable + '#credits' : '{{ route('billing.index') }}#plans'" class="btn btn-lg btn-primary mt-7 w-full">
                        <span x-text="needsCredits ? 'Buy ' + label(buyable) : 'Go to billing'">Go to billing</span>
                    </a>
                @endguest
                <p class="mt-3 text-xs text-ink-400">Credits need a paid plan and last {{ Credits::validityLabel() }}.</p>
            </x-credits.calculator>

            <div class="mx-auto mt-10 grid max-w-5xl grid-cols-1 gap-4 sm:grid-cols-3">
                @foreach ($examples as $example)
                    <div class="flex items-center gap-4 rounded-2xl bg-white p-5 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-dynamic-component :component="'lucide-' . $example['icon']" class="size-5" /></span>
                        <div>
                            <p class="text-sm font-bold text-ink-900">{{ $example['label'] }}, {{ Plans::minutesLabel($example['minutes']) }}</p>
                            <p class="text-sm text-ink-600">{{ Credits::label($example['credits']) }} · {{ Plans::money($example['cost']) }}</p>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Price per credit --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="tiers-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Price per credit" id="tiers-title"
                title="Buy more, pay less per credit"
                lead="Buy credits from Billing with GCash or PayPal, as many as you need, up to {{ number_format($pricing['max']) }} at a time." />
            <div @class(['mx-auto mt-12 grid max-w-4xl grid-cols-1 gap-5', 'sm:grid-cols-2' => count($tiers) === 2, 'sm:grid-cols-3' => count($tiers) >= 3])>
                @foreach ($tiers as $index => $tier)
                    <div @class([
                        'relative rounded-3xl p-7 text-center',
                        'bg-ink-950 text-white shadow-lift' => $index === count($tiers) - 1,
                        'bg-white shadow-soft ring-1 ring-ink-100' => $index !== count($tiers) - 1,
                    ])>
                        @if ($index === count($tiers) - 1 && count($tiers) > 1)
                            <span class="absolute -top-3 left-1/2 -translate-x-1/2 rounded-full bg-accent-500 px-3 py-1 text-xs font-extrabold text-white">Best price</span>
                        @endif
                        <p class="text-sm font-bold {{ $index === count($tiers) - 1 ? 'text-ink-300' : 'text-ink-500' }}">{{ number_format($tier['from']) }}{{ $tier['to'] ? '–' . number_format($tier['to']) : '+' }} credits</p>
                        <p class="mt-3 text-5xl font-extrabold tracking-tight">{{ Plans::money($tier['price']) }}</p>
                        <p class="mt-1 text-sm {{ $index === count($tiers) - 1 ? 'text-ink-300' : 'text-ink-500' }}">per credit</p>
                    </div>
                @endforeach
            </div>
            <ul class="mx-auto mt-10 grid max-w-4xl grid-cols-1 gap-3 text-sm text-ink-700 sm:grid-cols-2">
                <li class="flex gap-2.5"><x-lucide-circle-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Smallest purchase: {{ Credits::label($pricing['min']) }} ({{ Plans::money(Credits::priceFor($pricing['min'])) }})</li>
                <li class="flex gap-2.5"><x-lucide-circle-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Credits last {{ Credits::validityLabel() }}; we use the ones that expire first</li>
                <li class="flex gap-2.5"><x-lucide-circle-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Unused credits can be refunded within 7 days of buying</li>
                <li class="flex gap-2.5"><x-lucide-circle-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> For accounts with a paid plan ({{ $starter['name'] }})</li>
            </ul>
        </div>
    </section>

    {{-- How credits work --}}
    <section class="py-16 sm:py-24" aria-labelledby="how-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="How it works" id="how-title" title="How credits work" />
            <ol class="mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['badge-check', 'Get ' . $starter['name'], 'A paid plan unlocks webinars and credits. Meetings of up to ' . $standardMax . ' people stay free.'],
                    ['wallet', 'Buy credits', 'Pay with GCash or PayPal from Billing. Use the calculator to pick how many.'],
                    ['users-round', 'Let a room grow', 'Let more than ' . $standardMax . ' people in and pick how many: up to ' . $pricing['maxPeople'] . ' in a meeting, ' . $pricing['maxWebinarPeople'] . ' in a webinar.'],
                    ['gauge', 'Pay for real use', 'Credits are used only while more than ' . $standardMax . ' people are in. You see what is left during the meeting.'],
                ] as $i => [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="relative grid size-12 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">
                            <x-dynamic-component :component="'lucide-' . $icon" class="size-6" />
                            <span class="absolute -top-2 -right-2 grid size-6 place-items-center rounded-full bg-accent-500 text-xs font-extrabold text-white ring-4 ring-white">{{ $i + 1 }}</span>
                        </span>
                        <h3 class="mt-5 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    {{-- Payments --}}
    <section class="pb-16 sm:pb-24">
        <div class="container-page grid grid-cols-1 gap-5 lg:grid-cols-3">
            <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-600 to-brand-800 p-7 text-white shadow-glow sm:p-8">
                <div aria-hidden="true" class="absolute -right-10 -bottom-16 size-48 rounded-full bg-white/10 blur-2xl"></div>
                <p class="relative text-xs font-bold tracking-wide text-brand-100 uppercase">No surprises</p>
                <p class="relative mt-3 text-3xl font-extrabold tracking-tight">Nothing renews by itself</p>
                <p class="relative mt-4 text-sm leading-6 text-brand-100">Pay for a month or a year, and buy credits when you need them. When a plan ends, your account goes back to Free. Unused credits stay until they expire.</p>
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
            <x-marketing.section-heading eyebrow="Compare plans" id="table-title" title="{{ $free['name'] }} and {{ $starter['name'] }}, side by side" />
            <div class="mx-auto mt-12 max-w-4xl overflow-x-auto rounded-3xl bg-white shadow-soft ring-1 ring-ink-100">
                <table class="w-full min-w-[32rem] text-sm">
                    <caption class="sr-only">Meetly plan comparison</caption>
                    <thead>
                        <tr class="border-b border-ink-100">
                            <th scope="col" class="w-1/2 bg-white px-5 py-5 text-left text-xs font-bold tracking-wide text-ink-500 uppercase">Plan</th>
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
                                <th scope="colgroup" colspan="{{ count($plans) + 1 }}" class="px-5 py-2.5 text-left text-xs font-extrabold tracking-wide text-ink-600 uppercase">{{ $group }}</th>
                            </tr>
                            @foreach ($groupRows as [$label, $value])
                                <tr>
                                    <th scope="row" class="bg-white px-5 py-3.5 text-left font-semibold text-ink-800">{{ $label }}</th>
                                    @foreach ($plans as $plan)
                                        <td class="px-4 py-3.5 text-center text-ink-700 {{ $plan['key'] === 'starter' ? 'bg-brand-50/40' : '' }}">{!! $value($plan) !!}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
            <p class="mt-4 text-center text-xs text-ink-500">Credits: {{ collect($tiers)->map(fn ($t) => Plans::money($t['price']) . ' each from ' . number_format($t['from']))->implode(', ') }}. 1 credit = 1 person for 1 hour in a room of more than {{ $standardMax }} people.</p>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" title="Pricing questions" />

    <x-marketing.cta title="Start free today. Grow when you need to." />
</x-layouts.marketing>
