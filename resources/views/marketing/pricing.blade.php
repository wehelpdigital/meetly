@use('App\Services\Meet\WebinarStage')
@use('App\Support\Currency')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
    $offer = WebinarTime::offer();
    $packMinutes = WebinarTime::packMinutes();
    $examples = collect([
        ['presentation', 'One webinar', 1, 90],
        ['users', 'A class every week for a month', 4, 60],
        ['church', 'A long event', 1, 180],
    ])->map(function (array $e) use ($packMinutes): array {
        $minutes = $e[2] * $e[3];
        $packs = WebinarTime::packsFor($minutes);
        $left = $packs * $packMinutes - $minutes;

        return [
            'icon' => $e[0],
            'label' => $e[1],
            'length' => ($e[2] > 1 ? $e[2] . ' × ' : '') . Plans::minutesLabel($e[3]),
            'cost' => WebinarTime::priceFor($packs),
            'left' => $left > 0 ? Plans::minutesLabel($left) . ' left over' : 'nothing left over',
        ];
    });
    $check = '<svg class="mx-auto size-5 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-label="Included" role="img"><path d="M20 6 9 17l-5-5"/></svg>';
    $paidOnly = fn (array $p) => $p['price'] > 0 ? $check : '<span class="text-ink-400" role="img" aria-label="Not included">—</span>';
    $rows = [
        'Price' => [
            ['Monthly', fn ($p) => $p['price'] > 0 ? Currency::price($p) : 'Free'],
            ['Yearly', fn ($p) => $p['yearlyPrice'] > 0 ? Currency::price($p, 'yearlyPrice') : 'Free'],
        ],
        'Meetings' => [
            ['People in a meeting', fn ($p) => $p['maxParticipants'] <= 2 ? '1-on-1: you and one guest' : Plans::peopleLabel($p['maxParticipants'])],
            ['Meetings a month', fn ($p) => $p['monthlyMinutes'] > 0 ? number_format($p['monthlyMinutes']) . ' minutes' : 'Unlimited'],
            ['How long one meeting can be', fn ($p) => Plans::meetingLengthLabel($p['maxMeetingMinutes'])],
            ['Screen share, slides, chat, reactions, waiting room', fn ($p) => $check],
            ['Whiteboard and file sharing in the chat', fn ($p) => $check],
            ['Control a shared screen, once its owner allows it', fn ($p) => $check],
            ['Breakout rooms: up to ' . \App\Services\Meet\MeetBreakouts::MAX_ROOMS . ' smaller rooms', fn ($p) => $p['maxParticipants'] > 2 ? $check : '<span class="text-ink-400" role="img" aria-label="Not included">—</span>'],
            ['AI meeting notes: summary, decisions and action items', fn ($p) => ! empty($p['aiClips']) ? 'With AI credits' : '<span class="text-ink-400" role="img" aria-label="Not included">—</span>'],
            ['Mini window on top of other apps, and one-click lock', fn ($p) => $check],
        ],
        'Webinars' => [
            ['Webinars with a stage, raised hands and audience chat', fn ($p) => $check],
            ['People with no webinar time', fn ($p) => 'Up to ' . $p['maxParticipants']],
            ['People with webinar time', fn ($p) => 'Up to ' . $webinar['maxPeople']],
            ['Longest webinar', fn ($p) => Plans::minutesLabel($webinar['maxSessionMinutes'])],
            ['Pre-recorded webinars: your video plays by itself at the set time', $paidOnly],
        ],
        'Studio, recording & live streaming' => [
            ['Live Studio: scenes, sources, layers, audio mixer', fn ($p) => $check],
            ['Recording in the browser, saved on your computer', fn ($p) => $check],
            ['Video editor: cut, titles, music, filters, layers', fn ($p) => $check],
            ['Video converter: smaller files, any format, in your browser', fn ($p) => $check],
            ['Sound editor: record, edit and add effects', fn ($p) => $check],
            ['AI clips: the best moments, cut for Reels, Shorts and TikTok', fn ($p) => ! empty($p['aiClips']) ? number_format($p['transcriptionMinutes']) . ' AI credits a month' : '<span class="text-ink-400" role="img" aria-label="Not included">—</span>'],
            ['Videos online: a link and an embed code for your recordings', fn ($p) => $check],
            ['Live streaming to Facebook, YouTube, TikTok and more', $paidOnly],
            ['Live video comments on screen, with banned words kept off', $paidOnly],
            ['Products on screen with a link, and codes people type in the chat', $paidOnly],
            ['LemonJuice mark on meetings, recordings, edited videos and live streams', fn ($p) => $p['watermark'] ? 'Small mark' : 'No mark'],
            ['Storage (Studio library and shared files)', fn ($p) => Plans::storageLabel($p['storageMb'])],
        ],
        'Your brand, sign-ups & bookings' => [
            ['Your logo and colours on join pages and e-mails', fn ($p) => $check],
            ['Join forms with your own questions', fn ($p) => $check],
            ['E-mail reminders and your thank-you link', fn ($p) => $check],
            ['Who registered and joined, with CSV export', fn ($p) => $check],
            ['Webhooks to Zapier, Make or your app', fn ($p) => $check],
            ['Booking pages, in each visitor’s time zone', fn ($p) => $check],
            ...(\App\Services\Calendar\CalendarLinks::app() ? [['Booking pages check your Google Calendar and add each booking to it', fn ($p) => $check]] : []),
        ],
        'Contacts & customer analytics' => [
            ['Contacts saved from join forms, bookings and meetings', fn ($p) => $check],
            ['Tags by meeting by themselves, your own tags and fields', fn ($p) => $check],
            ['Each person’s timeline: joined, left, clicked, answered', fn ($p) => $check],
            ['Contacts import and export as CSV', fn ($p) => $check],
            ['Customer analytics', $paidOnly],
        ],
        ...(\App\Support\TeamPack::pricing()['enabled'] ? ['Teams' => [
            ['Team accounts: up to ' . \App\Support\TeamPack::seatsLabel() . ' in your account, each with what you allow', fn ($p) => 'Add-on: ' . \App\Support\TeamPack::offer()],
        ]] : []),
    ];
@endphp
<x-layouts.marketing
    title="Pricing: Free, or {{ Currency::price($starter) }}/Month for {{ $starter['maxParticipants'] }} People · LemonJuice.io"
    description="LemonJuice in {{ Currency::words() }}: Free for 1-on-1 calls, {{ $starter['name'] }} {{ Currency::price($starter) }}/month for {{ $starter['maxParticipants'] }} people, webinars for {{ $webinar['maxPeople'] }} at {{ $offer }}. Nothing renews by itself."
    :canonical="route('pricing')"
    :schema="$schema">

    <x-marketing.page-hero crumb="Pricing" eyebrow="Pricing"
        title="Simple prices, <span class='text-zest'>in {{ Currency::words() }}</span>"
        lead="Start free, with meetings, webinars, the studio and recording. Get {{ $starter['name'] }} for {{ Currency::price($starter) }} a month when you meet with more people. Running a webinar? Buy webinar time only when you need it.">
        <x-slot:below>
            <div class="mt-12">
                <x-marketing.plan-cards :plans="$plans" />
            </div>
            <p class="mt-8 text-center text-sm text-ink-500">{{ Currency::usd() ? 'Prices in US dollars (US$), paid with PayPal.' : 'Prices in Philippine pesos (₱).' }} Only the host needs a plan; guests join free. <a href="#webinar-time" class="font-semibold text-brand-700 hover:underline">An audience of more than {{ $starter['maxParticipants'] }}? See webinar time ↓</a></p>
        </x-slot:below>
    </x-marketing.page-hero>

    {{-- Webinar time explained + calculator --}}
    <section id="webinar-time" class="scroll-mt-20 py-16 sm:py-24" aria-labelledby="webinar-time-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Webinar time" id="webinar-time-title"
                title="Webinars for up to {{ $webinar['maxPeople'] }} people: {{ $offer }}"
                lead="Buy it on any plan, {{ $free['name'] }} too, and only when you need it. There is no monthly webinar fee." />

            <div class="reveal-group mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 md:grid-cols-3">
                <div class="rounded-3xl bg-ink-950 p-7 text-white shadow-lift">
                    <span class="grid size-11 place-items-center rounded-2xl bg-brand-600 text-white"><x-lucide-users class="size-5" /></span>
                    <h3 class="mt-4 font-extrabold">One price, any audience</h3>
                    <p class="mt-2 text-sm leading-6 text-ink-300">You pay the same for 20 people or {{ $webinar['maxPeople'] }}. {{ WebinarStage::SEATS }} at a time are on the stage and can talk. The rest watch a few seconds behind, chat, react and raise a hand. No LemonJuice mark, on either plan.</p>
                </div>
                <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                    <span class="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-lucide-hourglass class="size-5" /></span>
                    <h3 class="mt-4 font-extrabold text-ink-900">What you don't use stays</h3>
                    <p class="mt-2 text-sm leading-6 text-ink-600">Webinar time is a balance. A 90-minute webinar uses 90 minutes, and the rest waits for next time. It is valid for {{ WebinarTime::validityLabel() }}.</p>
                </div>
                <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100">
                    <span class="grid size-11 place-items-center rounded-2xl bg-accent-50 text-accent-600 ring-1 ring-accent-100"><x-lucide-timer class="size-5" /></span>
                    <h3 class="mt-4 font-extrabold text-ink-900">Counts only on air</h3>
                    <p class="mt-2 text-sm leading-6 text-ink-600">Practise with your speakers for free. Time counts only while you are on air with more people than your plan holds.</p>
                </div>
            </div>

            <x-webinar-time.calculator class="mx-auto mt-10 max-w-5xl" id-prefix="pricing-calc">
                @guest
                    <a href="{{ route('register') }}" class="btn btn-lg btn-primary mt-7 w-full">Start free, buy it when you need it</a>
                @else
                    <a href="{{ route('billing.index') }}#webinar-time" :href="'{{ route('billing.index') }}?packs=' + packs + '#webinar-time'" class="btn btn-lg btn-primary mt-7 w-full">
                        <span x-text="'Buy ' + time(packs * pack)">Buy webinar time</span>
                    </a>
                @endguest
                <p class="mt-3 text-xs text-ink-400">Sold in packs of {{ Plans::minutesLabel($packMinutes) }}, on any plan. Valid for {{ WebinarTime::validityLabel() }}.</p>
            </x-webinar-time.calculator>

            <div class="reveal-group mx-auto mt-10 grid max-w-5xl grid-cols-1 gap-4 sm:grid-cols-3">
                @foreach ($examples as $example)
                    <div class="flex items-center gap-4 rounded-2xl bg-white p-5 shadow-soft ring-1 ring-ink-100">
                        <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-lemon-100 text-ink-900 ring-1 ring-lemon-200"><x-dynamic-component :component="'lucide-' . $example['icon']" class="size-5" /></span>
                        <div>
                            <p class="text-sm font-bold text-ink-900">{{ $example['label'] }}, {{ $example['length'] }}</p>
                            <p class="text-sm text-ink-600"><strong class="text-ink-900">{{ Currency::money($example['cost']) }}</strong> · {{ $example['left'] }}</p>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Meeting or webinar? --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="rooms-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Meeting or webinar?" id="rooms-title"
                title="Two kinds of rooms, each with its own page"
                lead="Meetings are for talking together. Webinars are for speaking to an audience. You find them side by side in your LemonJuice menu." />
            <x-marketing.meeting-or-webinar class="mx-auto mt-12 max-w-5xl" />
            <p class="mx-auto mt-6 max-w-3xl text-center text-sm leading-6 text-ink-500">Streaming to Facebook, YouTube, TikTok and other platforms is included in both plans and needs no webinar time. It works through LemonJuice Streamer, our small app for Windows computers.</p>
        </div>
    </section>

    {{-- How webinar time works --}}
    <section class="py-16 sm:py-24" aria-labelledby="how-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="How it works" id="how-title" title="Your first webinar, step by step" />
            <ol class="reveal-group mx-auto mt-12 grid max-w-5xl grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['calendar-plus', 'Schedule it', 'Open Webinars in your menu, pick a date and say how many people may come, up to ' . $webinar['maxPeople'] . '. You get one link to share.'],
                    ['wallet', 'Buy webinar time', $offer . '. Any time before you start is fine, on any plan.'],
                    ['mic', 'Practise for free', 'Get your speakers on the stage and set up the studio. Nothing counts until you go on air.'],
                    ['radio', 'Go on air', 'You see the time you have left while you host. What you don’t use stays for your next webinar.'],
                ] as $i => [$icon, $title, $text])
                    <li class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
                        <span class="relative grid size-12 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">
                            <x-dynamic-component :component="'lucide-' . $icon" class="size-6" />
                            <span class="absolute -top-2 -right-2 grid size-6 place-items-center rounded-full bg-accent-500 text-xs font-extrabold text-ink-950 ring-4 ring-(--lj-surface)">{{ $i + 1 }}</span>
                        </span>
                        <h3 class="mt-5 font-extrabold text-ink-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    {{-- Extra storage --}}
    @if ($storagePacks)
        <section id="storage" class="scroll-mt-20 bg-ink-50/70 py-16 sm:py-24" aria-labelledby="storage-title">
            <div class="container-page">
                <x-marketing.section-heading eyebrow="Extra storage" id="storage-title"
                    title="Need more room for your files?"
                    lead="{{ $free['name'] }} comes with {{ Plans::storageLabel($free['storageMb']) }} and {{ $starter['name'] }} with {{ Plans::storageLabel($starter['storageMb']) }} for your pictures, videos, music, logos, slides and shared files. Add a pack on any plan when you need more." />
                <div @class(['mx-auto mt-12 grid max-w-4xl grid-cols-1 gap-5', 'sm:grid-cols-2' => count($storagePacks) === 2, 'sm:grid-cols-3' => count($storagePacks) >= 3])>
                    @foreach ($storagePacks as $pack)
                        <div class="rounded-3xl bg-white p-7 text-center shadow-soft ring-1 ring-ink-100">
                            <p class="text-sm font-bold text-ink-500">{{ $pack['label'] }} more</p>
                            <p class="mt-3 text-4xl font-extrabold tracking-tight text-ink-900">{{ Currency::price($pack) }}</p>
                            <p class="mt-1 text-sm text-ink-500">for {{ $pack['days'] }} days{{ $pack['gcashOnly'] ? ', GCash only' : '' }}</p>
                        </div>
                    @endforeach
                </div>
                <p class="mx-auto mt-6 max-w-3xl text-center text-sm leading-6 text-ink-500">Packs do not renew by themselves. When one ends, nothing is deleted; you just can't add new files until there is room again. Recordings never count: they are saved on your own computer.</p>
            </div>
        </section>
    @endif

    {{-- No surprises --}}
    <section class="py-16 sm:py-24">
        <div class="container-page">
            <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-600 to-brand-800 p-7 text-white shadow-glow sm:p-10 lg:flex lg:items-center lg:gap-12">
                <div aria-hidden="true" class="absolute -right-10 -bottom-16 size-48 rounded-full bg-white/10 blur-2xl"></div>
                <div class="relative shrink-0">
                    <p class="text-xs font-bold tracking-wide text-lemon-100 uppercase">No surprises</p>
                    <p class="mt-3 text-3xl font-extrabold tracking-tight">Nothing renews by itself</p>
                </div>
                <p class="relative mt-4 leading-7 text-lemon-50 lg:mt-0">Pay for a month or a year, and buy webinar time or storage when you need it. When a plan ends, your account goes back to {{ $free['name'] }}. Your webinar time stays until it expires.</p>
            </div>
        </div>
    </section>

    {{-- Full comparison --}}
    <section class="bg-ink-50/70 py-16 sm:py-24" aria-labelledby="table-title">
        <div class="container-page">
            <x-marketing.section-heading eyebrow="Compare plans" id="table-title" title="{{ $free['name'] }} and {{ $starter['name'] }}, side by side"
                lead="Most features are on both plans. They differ in people, minutes, the LemonJuice mark and storage, and {{ $starter['name'] }} adds live streaming, products on screen and pre-recorded webinars." />
            <div class="relative mx-auto mt-12 max-w-4xl overflow-x-auto rounded-3xl bg-white shadow-soft ring-1 ring-ink-100">
                {{-- on a phone the two plans fit side by side, with no sideways scrolling --}}
                <table class="w-full text-[13px] sm:min-w-[32rem] sm:text-sm">
                    <caption class="sr-only">LemonJuice plan comparison</caption>
                    <thead>
                        <tr class="border-b border-ink-100">
                            <th scope="col" class="w-[44%] bg-white px-3 py-5 text-left text-xs font-bold tracking-wide text-ink-500 uppercase sm:w-1/2 sm:px-5">Plan</th>
                            @foreach ($plans as $plan)
                                <th scope="col" class="px-2 py-5 text-center sm:px-4 {{ $plan['key'] === 'starter' ? 'bg-lemon-50' : '' }}">
                                    <span class="block text-base font-extrabold text-ink-900">{{ $plan['name'] }}</span>
                                    <span class="mt-0.5 block text-xs font-semibold text-ink-500">{{ $plan['price'] > 0 ? Currency::price($plan) . '/month' : 'Free' }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($rows as $group => $groupRows)
                        <tbody class="divide-y divide-ink-100">
                            <tr class="bg-ink-50/80">
                                <th scope="colgroup" colspan="{{ count($plans) + 1 }}" class="px-3 py-2.5 sm:px-5 text-left text-xs font-extrabold tracking-wide text-ink-600 uppercase">{{ $group }}</th>
                            </tr>
                            @foreach ($groupRows as [$label, $value])
                                <tr>
                                    <th scope="row" class="bg-white px-3 py-3.5 text-left font-semibold text-ink-800 sm:px-5">{{ $label }}</th>
                                    @foreach ($plans as $plan)
                                        <td class="px-2 py-3.5 text-center text-ink-700 sm:px-4 {{ $plan['key'] === 'starter' ? 'bg-lemon-50/60' : '' }}">{!! $value($plan) !!}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
            <p class="mt-4 text-center text-xs text-ink-500">Webinar time: {{ $offer }}, on either plan, for webinars with more people than the plan holds; they show no LemonJuice mark. Live streaming needs a Windows computer with LemonJuice Streamer.</p>
        </div>
    </section>

    <x-marketing.faq :items="$faqs" title="Pricing questions" />

    <x-marketing.cta title="Start free today. Grow when you need to." />
</x-layouts.marketing>
