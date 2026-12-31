@php
    use App\Support\AiCreditPack;
    use App\Support\Currency;
    use App\Support\Plans;
    use App\Support\WebinarTime;
    use App\Services\Media\MediaStorage;
    $current = $summary['plan'];
    $webinar = $summary['webinar'];
    $meeting = $summary['meeting'];
    $gcashOn = (bool) ($methods['gcash']['enabled'] ?? false);
    $bankOn = (bool) ($methods['bank']['enabled'] ?? false);
    $paypalOn = (bool) ($methods['paypal']['enabled'] ?? false);
    // Outside the Philippines: US dollars, paid with PayPal only, so nothing can be bought while PayPal is off.
    $usd = Currency::usd();
    $paymentsOpen = $paymentsOpen && (! $usd || $paypalOn);
    $ways = Plans::waysToPay($methods);
    $starter = Plans::get('starter');
    $aiMode = \App\Services\Ai\AiConnection::mode($user);
    $aiPaid = (bool) $current['aiClips'];
@endphp
<x-layouts.app title="Plan & billing" heading="Plan & billing" subheading="Your plan, webinar time, AI credits, storage, what you've used this month, and your payments.">
    @if (session('error'))
        <div class="mb-6 flex items-start gap-3 rounded-2xl bg-red-50 p-4 text-sm font-medium text-red-800 ring-1 ring-red-200"><x-lucide-circle-alert class="mt-0.5 size-5 shrink-0" /> {{ session('error') }}</div>
    @endif

    <x-plan-notice :minutes="$meeting" />

    {{-- Current plan + usage --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-600 to-brand-900 p-6 text-white shadow-glow lg:col-span-1">
            <div class="absolute -top-12 -right-12 size-44 rounded-full bg-white/10 blur-2xl"></div>
            <p class="text-xs font-bold tracking-wide text-white/70 uppercase">Current plan</p>
            <p class="mt-2 text-3xl font-extrabold">{{ $current['name'] }}</p>
            <p class="mt-1 text-white/80">{{ $current['unlimited'] ? 'Admin account' : ($current['price'] > 0 ? Currency::price($current) . ' / month' : 'Free forever') }}</p>
            <ul class="mt-5 space-y-2 text-sm text-white/90">
                <li class="flex items-center gap-2"><x-lucide-users class="size-4 text-white/70" /> {{ Plans::peopleLabel($current['maxParticipants']) }}</li>
                <li class="flex items-center gap-2"><x-lucide-timer class="size-4 text-white/70" /> {{ Plans::monthlyLabel($current['monthlyMinutes']) }}, {{ lcfirst(Plans::meetingLengthLabel($current['maxMeetingMinutes'])) }}</li>
                <li class="flex items-center gap-2"><x-lucide-hard-drive class="size-4 text-white/70" /> {{ Plans::storageLabel($current['storageMb']) }} of storage{{ $summary['storage']['boostMb'] > 0 ? ' + ' . Plans::storageLabel($summary['storage']['boostMb']) . ' extra' : '' }}</li>
            </ul>
            @if ($user->planEndsAt())
                <div class="mt-6 rounded-2xl bg-white/10 p-3 text-sm ring-1 ring-white/15">
                    Paid until <strong>{{ $user->planEndsAt()->format('F j, Y') }}</strong>
                    <span class="text-white/70">({{ (int) max(0, now()->diffInDays($user->planEndsAt(), false)) }} days left)</span>
                </div>
            @endif
        </div>

        <x-ui.card class="lg:col-span-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-bold text-ink-900">This month's usage</h2>
                <p class="text-sm text-ink-500">{{ $summary['periodStart']->format('M j') }} – {{ $summary['periodEnd']->copy()->subDay()->format('M j, Y') }}</p>
            </div>
            <div class="mt-5 grid gap-5 sm:grid-cols-2">
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" data-meeting-minutes>
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-video class="size-4 text-brand-600" /> Meetings</p>
                    @if ($meeting['cap'] !== null)
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ number_format($meeting['left']) }} <span class="text-sm font-semibold text-ink-500">minutes left</span></p>
                        <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full {{ $meeting['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $meeting['percent']) }}%"></div></div>
                        <p class="mt-2 text-xs text-ink-500">{{ number_format($meeting['used']) }} of {{ number_format($meeting['cap']) }} used. Only time with a guest in counts.</p>
                    @else
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">Unlimited</p>
                        <p class="mt-2 text-xs text-ink-500">Meet as often and as long as you like.</p>
                    @endif
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-hourglass class="size-4 text-brand-600" /> Webinar time</p>
                    <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ $webinar['left'] > 0 ? Plans::minutesLabel($webinar['left']) : 'None' }} @if ($webinar['left'] > 0)<span class="text-sm font-semibold text-ink-500">left</span>@endif</p>
                    <p class="mt-2 text-xs text-ink-500">{{ $webinar['used'] > 0 ? Plans::minutesLabel($webinar['used']) . ' used this month' : 'For webinars with an audience inside LemonJuice' }}</p>
                    <a href="#webinar-time" class="mt-2 inline-flex items-center gap-1 text-xs font-bold text-brand-700 hover:underline">Buy webinar time <x-lucide-arrow-down class="size-3.5" /></a>
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-hard-drive class="size-4 text-brand-600" /> Storage</p>
                    <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ MediaStorage::humanBytes($summary['storage']['used']) }}</p>
                    <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full {{ $summary['storage']['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $summary['storage']['percent']) }}%"></div></div>
                    <p class="mt-2 text-xs text-ink-500">of {{ Plans::storageLabel($summary['storage']['planMb'] + $summary['storage']['boostMb']) }}</p>
                    <a href="#storage" class="mt-2 inline-flex items-center gap-1 text-xs font-bold text-brand-700 hover:underline">More storage <x-lucide-arrow-down class="size-3.5" /></a>
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" data-ai-credits>
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-sparkles class="size-4 text-brand-600" /> AI credits</p>
                    @if ($aiCredits['unlimited'])
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">No limit</p>
                        <p class="mt-2 text-xs text-ink-500">Admins use LemonJuice’s own AI.</p>
                    @elseif (! $aiPaid)
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">None</p>
                        <p class="mt-2 text-xs text-ink-500">The AI features come with a paid plan.</p>
                    @else
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ number_format($aiCredits['left']) }} <span class="text-sm font-semibold text-ink-500">left</span></p>
                        <p class="mt-2 text-xs text-ink-500">{{ number_format($aiCredits['month']) }} from your plan (back on {{ $aiCredits['renews'] }}){{ $aiCredits['bought'] > 0 ? ' + ' . number_format($aiCredits['bought']) . ' bought' : '' }}</p>
                    @endif
                    <a href="#ai-credits" class="mt-2 inline-flex items-center gap-1 text-xs font-bold text-brand-700 hover:underline">{{ $aiPaid && ! $aiCredits['unlimited'] ? 'Buy AI credits' : 'About AI credits' }} <x-lucide-arrow-down class="size-3.5" /></a>
                </div>
            </div>
        </x-ui.card>
    </div>

    @if (! $paymentsOpen)
        <div class="mt-6 flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
            <x-lucide-construction class="mt-0.5 size-5 shrink-0" />
            <p>Online payments are being switched on. To upgrade today, <a href="{{ route('support.index') }}" class="font-bold underline">message us</a> and we'll set up your plan.</p>
        </div>
    @endif

    {{-- Plans --}}
    <section id="plans" class="mt-10 scroll-mt-24" x-data="{ yearly: false }">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 class="text-xl font-extrabold text-ink-900">Plans</h2>
                <p class="mt-1 text-sm text-ink-600">Pay with {{ $ways }}. No automatic charges — renew when you're ready.</p>
            </div>
            <div class="inline-flex items-center rounded-2xl bg-white p-1 shadow-soft ring-1 ring-ink-100" role="group" aria-label="Billing period">
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-semibold transition" :class="!yearly ? 'bg-ink-900 text-white' : 'text-ink-600 hover:text-ink-900'" x-on:click="yearly = false">Monthly</button>
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-semibold transition" :class="yearly ? 'bg-ink-900 text-white' : 'text-ink-600 hover:text-ink-900'" x-on:click="yearly = true">Yearly <span class="ml-1 rounded-full bg-brand-100 px-1.5 py-0.5 text-[10px] font-bold text-brand-700">2 months free</span></button>
            </div>
        </div>

        <div @class(['mt-6 grid grid-cols-1 gap-5', 'md:grid-cols-2' => count($plans) <= 2, 'md:grid-cols-3' => count($plans) > 2])>
            @foreach ($plans as $key => $plan)
                @php
                    $isCurrent = $key === $current['key'];
                    $isHighlight = $highlight === $key || (! $highlight && $key === 'starter');
                    $rank = Plans::rank($key) <=> Plans::rank($current['key']);
                @endphp
                <div @class([
                    'relative flex flex-col rounded-3xl bg-white p-6 ring-1 transition',
                    'ring-2 ring-brand-500 shadow-lift' => $isHighlight && ! $isCurrent,
                    'ring-ink-100 shadow-soft' => ! $isHighlight || $isCurrent,
                ])>
                    @if ($isCurrent)
                        <span class="absolute -top-3 left-6 rounded-full bg-ink-900 px-3 py-1 text-xs font-bold text-white">Your plan</span>
                    @elseif ($key === 'starter')
                        <span class="absolute -top-3 left-6 rounded-full bg-brand-600 px-3 py-1 text-xs font-bold text-white">Most popular</span>
                    @endif
                    <h3 class="text-lg font-bold text-ink-900">{{ $plan['name'] }}</h3>
                    <p class="mt-1 min-h-10 text-sm text-ink-600">{{ $plan['active'] ? ($plan['tagline'] ?? '') : 'No longer sold. Yours stays until it ends; then pick Starter, and buy webinar time when you need it.' }}</p>
                    <div class="mt-4">
                        @if ($plan['price'] <= 0)
                            <p class="text-4xl font-extrabold text-ink-900">{{ Currency::money(0) }}</p>
                            <p class="text-sm text-ink-500">forever</p>
                        @else
                            <p class="text-4xl font-extrabold text-ink-900" x-text="yearly ? @js(Currency::price($plan, 'yearlyPrice')) : @js(Currency::price($plan))">{{ Currency::price($plan) }}</p>
                            <p class="text-sm text-ink-500" x-text="yearly ? 'per year (≈ {{ Currency::money(Currency::roundUp(Currency::amount($plan, 'yearlyPrice') / 12)) }}/mo)' : 'per month'">per month</p>
                        @endif
                    </div>
                    <ul class="mt-5 flex-1 space-y-2.5 text-sm text-ink-700">
                        @foreach ([
                            Plans::peopleLabel($plan['maxParticipants']),
                            Plans::monthlyLabel($plan['monthlyMinutes']),
                            Plans::meetingLengthLabel($plan['maxMeetingMinutes']) . ' per meeting',
                            'The Live Studio, recording, the video editor, join forms, booking pages, your brand',
                            'Webinars for up to ' . $pricing['maxPeople'] . ' people with webinar time',
                            ...($plan['price'] > 0 ? ['Live streaming to Facebook, YouTube, TikTok and more, products on screen, and pre-recorded webinars'] : []),
                        ] as $line)
                            <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> <span>{{ $line }}</span></li>
                        @endforeach
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> <span>{{ Plans::storageLabel($plan['storageMb']) }} storage for your library</span></li>
                        <li class="flex gap-2">
                            @if ($plan['watermark'])
                                <x-lucide-minus class="mt-0.5 size-4 shrink-0 text-ink-400" /> <span class="text-ink-500">Meetings, recordings and edited videos show a small LemonJuice mark (webinars on webinar time don’t)</span>
                            @else
                                <x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> <span>No LemonJuice mark on meetings, recordings, edited videos or live streams</span>
                            @endif
                        </li>
                    </ul>
                    <div class="mt-6">
                        @if ($key === 'free')
                            <button type="button" class="btn btn-light w-full" disabled>{{ $isCurrent ? 'Current plan' : 'Included' }}</button>
                        @elseif (! $plan['active'])
                            <button type="button" class="btn btn-light w-full" disabled>No longer sold</button>
                        @else
                            <form method="POST" action="{{ route('billing.checkout') }}">
                                @csrf
                                <input type="hidden" name="type" value="plan">
                                <input type="hidden" name="plan" value="{{ $key }}">
                                <input type="hidden" name="months" :value="yearly ? 12 : 1" value="1">
                                <button type="submit" @class(['btn w-full', 'btn-primary' => $rank >= 0, 'btn-light' => $rank < 0]) @disabled(! $paymentsOpen)>
                                    @if ($isCurrent) Renew @elseif ($rank > 0) Upgrade to {{ $plan['name'] }} @else Switch to {{ $plan['name'] }} @endif
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <p class="mt-4 text-xs text-ink-500">Switching plans before your paid time ends? We add the unused value of your current plan as extra days on the new one.</p>
    </section>

    {{-- Webinar time --}}
    <section id="webinar-time" class="mt-10 scroll-mt-24"
        x-data="{
            packs: {{ $packs }},
            max: {{ $pricing['maxPacks'] }},
            money(n) { n = Math.round(Number(n) * 100) / 100; return {{ Js::from(Currency::forScript()['symbol']) }} + n.toLocaleString('en-US', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); },
            hours(n) { const h = n * {{ $pricing['hours'] }}; return h.toLocaleString('en-PH') + (h === 1 ? ' hour' : ' hours'); },
            step(by) { this.packs = Math.min(this.max, Math.max(1, this.packs + by)); },
        }">
        <div>
            <h2 class="text-xl font-extrabold text-ink-900">Webinar time</h2>
            <p class="mt-1 max-w-3xl text-sm text-ink-600">For webinars with up to {{ $pricing['maxPeople'] }} people watching inside LemonJuice, on any plan. <strong class="text-ink-800">{{ WebinarTime::offer() }}</strong>, the same for any number of people. It counts only while you are on air with more people than your plan holds. Practising is free, and so is streaming to Facebook, YouTube and others.</p>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-3">
            <x-ui.card>
                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Webinar time left</p>
                <p class="mt-2 text-3xl font-extrabold text-ink-900 tabular-nums">{{ $webinar['left'] > 0 ? Plans::minutesLabel($webinar['left']) : 'None yet' }}</p>
                @if ($webinar['used'] > 0)
                    <p class="mt-1 text-sm text-ink-600">{{ Plans::minutesLabel($webinar['used']) }} used since {{ $summary['periodStart']->format('M j') }}</p>
                @endif
                @if (count($webinar['lots']) > 0)
                    <ul class="mt-5 space-y-3 border-t border-ink-100 pt-4 text-sm">
                        @foreach ($webinar['lots'] as $lot)
                            <li class="flex items-start gap-3">
                                <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-xl {{ $lot['source'] === 'admin' ? 'bg-accent-50 text-accent-600' : 'bg-brand-50 text-brand-600' }}">
                                    <x-dynamic-component :component="$lot['source'] === 'admin' ? 'lucide-gift' : 'lucide-hourglass'" class="size-4" />
                                </span>
                                <div class="min-w-0">
                                    <p class="font-semibold text-ink-900">{{ Plans::minutesLabel($lot['left']) }} left <span class="font-normal text-ink-500">of {{ Plans::minutesLabel($lot['minutes']) }}</span></p>
                                    <p class="text-xs text-ink-500">Use it by {{ $lot['expiresAt']->format('M j, Y') }}{{ $lot['source'] === 'admin' ? ' · added by LemonJuice' : '' }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if (count($webinar['lots']) > 1)<p class="mt-4 text-xs text-ink-500">We use the time that ends first.</p>@endif
                @else
                    <p class="mt-5 border-t border-ink-100 pt-4 text-sm text-ink-600">What you buy stays here until you use it: a 90-minute webinar leaves 30 minutes of a {{ $pricing['hours'] }}-hour pack.</p>
                @endif
            </x-ui.card>

            <x-ui.card class="lg:col-span-2">
                <h3 class="text-base font-bold text-ink-900">Buy webinar time</h3>
                @if (! $canBuyTime)
                    <p class="mt-2 text-sm text-ink-600">Webinar time is not on sale just now. Please check back soon.</p>
                @else
                    <form method="POST" action="{{ route('billing.checkout') }}" class="mt-4">
                        @csrf
                        <input type="hidden" name="type" value="hours">
                        <div class="flex flex-col gap-5 sm:flex-row sm:items-end">
                            <div>
                                <label for="buy-packs" class="field-label">How many {{ $pricing['hours'] }}-hour packs</label>
                                <div class="mt-1 flex w-fit items-center rounded-xl bg-white ring-1 ring-ink-200">
                                    <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900 disabled:opacity-40" x-on:click="step(-1)" :disabled="packs <= 1" aria-label="One fewer"><x-lucide-minus class="size-4" /></button>
                                    <input id="buy-packs" name="packs" type="text" inputmode="numeric" readonly x-model="packs" value="{{ $packs }}" class="w-16 border-0 bg-transparent p-0 text-center text-lg font-extrabold tabular-nums focus:ring-0">
                                    <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900 disabled:opacity-40" x-on:click="step(1)" :disabled="packs >= max" aria-label="One more"><x-lucide-plus class="size-4" /></button>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                @foreach ([1, 2, 3, 5] as $pick)
                                    <button type="button" class="rounded-full px-3 py-1.5 text-xs font-bold ring-1 transition" :class="packs === {{ $pick }} ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" x-on:click="packs = {{ $pick }}">{{ Plans::minutesLabel($pick * $pricing['hours'] * 60) }}</button>
                                @endforeach
                            </div>
                        </div>
                        @error('packs')<p class="field-error mt-2">{{ $message }}</p>@enderror

                        <div class="mt-5 flex flex-col gap-4 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-sm text-ink-600"><span class="font-bold text-ink-900" x-text="hours(packs)">{{ Plans::minutesLabel($packs * $pricing['hours'] * 60) }}</span> of webinar time = <span class="text-xl font-extrabold text-ink-900" x-text="money(packs * {{ Currency::amount($pricing) }})">{{ Currency::money(WebinarTime::priceFor($packs)) }}</span></p>
                            <button type="submit" class="btn btn-primary" @disabled(! $paymentsOpen)><x-lucide-shopping-cart class="size-4" /> <span x-text="'Buy ' + hours(packs)">Buy webinar time</span></button>
                        </div>
                    </form>
                @endif
                <p class="mt-4 text-xs leading-5 text-ink-500">Pay with {{ $ways }}. Webinar time lasts {{ WebinarTime::validityLabel() }} from the day you buy it. Unused time can be refunded within 7 days of buying; used time can't (see our <a href="{{ route('refunds') }}" class="font-semibold text-brand-700 hover:underline">refund policy</a>).</p>
            </x-ui.card>
        </div>
    </section>

    {{-- AI credits --}}
    <section id="ai-credits" class="mt-10 scroll-mt-24"
        x-data="{
            packs: {{ $aiPacks }},
            max: {{ $aiPack['maxPacks'] }},
            money(n) { n = Math.round(Number(n) * 100) / 100; return {{ Js::from(Currency::forScript()['symbol']) }} + n.toLocaleString('en-US', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); },
            credits(n) { const c = n * {{ $aiPack['credits'] }}; return c.toLocaleString('en-PH') + (c === 1 ? ' AI credit' : ' AI credits'); },
            step(by) { this.packs = Math.min(this.max, Math.max(1, this.packs + by)); },
        }">
        <div>
            <h2 class="text-xl font-extrabold text-ink-900">AI credits</h2>
            <p class="mt-1 max-w-3xl text-sm text-ink-600">For the AI in the video editor: <strong class="text-ink-800">AI clips use 1 credit for each minute of video</strong> the AI reads (the same video read again this month is free), and <strong class="text-ink-800">captions 1 credit for every {{ \App\Services\Ai\AiCredits::CLIPS_PER_CREDIT }} clips</strong>. {{ $starter['name'] }} gives you {{ number_format($starter['transcriptionMinutes']) }} credits every month. Need more? {{ AiCreditPack::offer() }}. Or use your own AI key, or the AI on your computer, in <a href="{{ route('settings.index') }}#ai" class="font-semibold text-brand-700 hover:underline">Settings › AI</a>, and use no credits at all.</p>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-3">
            <x-ui.card>
                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">AI credits left</p>
                @if ($aiCredits['unlimited'])
                    <p class="mt-2 text-3xl font-extrabold text-ink-900">No limit</p>
                    <p class="mt-1 text-sm text-ink-600">Admins use LemonJuice’s own AI.</p>
                @elseif (! $aiPaid)
                    <p class="mt-2 text-3xl font-extrabold text-ink-900">None</p>
                    <p class="mt-1 text-sm text-ink-600">The AI features come with a paid plan.</p>
                @else
                    <p class="mt-2 text-3xl font-extrabold text-ink-900 tabular-nums">{{ number_format($aiCredits['left']) }}</p>
                    <ul class="mt-5 space-y-3 border-t border-ink-100 pt-4 text-sm">
                        <li class="flex items-start gap-3">
                            <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-600"><x-lucide-calendar class="size-4" /></span>
                            <div class="min-w-0">
                                <p class="font-semibold text-ink-900">{{ number_format($aiCredits['month']) }} left <span class="font-normal text-ink-500">of {{ number_format($aiCredits['cap']) }} from {{ $current['name'] }}</span></p>
                                <p class="text-xs text-ink-500">Used first · back to {{ number_format($aiCredits['cap']) }} on {{ $aiCredits['renews'] }}</p>
                            </div>
                        </li>
                        @foreach ($aiLots as $lot)
                            <li class="flex items-start gap-3">
                                <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-xl {{ $lot->source === 'admin' ? 'bg-accent-50 text-accent-600' : 'bg-brand-50 text-brand-600' }}">
                                    <x-dynamic-component :component="$lot->source === 'admin' ? 'lucide-gift' : 'lucide-sparkles'" class="size-4" />
                                </span>
                                <div class="min-w-0">
                                    <p class="font-semibold text-ink-900">{{ number_format($lot->left()) }} left <span class="font-normal text-ink-500">of {{ number_format($lot->credits) }} bought</span></p>
                                    <p class="text-xs text-ink-500">Use them by {{ $lot->expires_at->format('M j, Y') }}{{ $lot->source === 'admin' ? ' · added by LemonJuice' : '' }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if ($aiMode !== 'credits')
                        <p class="mt-4 rounded-xl bg-ink-50 p-3 text-xs text-ink-600 ring-1 ring-ink-100">{{ $aiMode === 'own' ? 'You use your own AI key now' : 'You use the AI on your computer now' }}, so no credits are used. <a href="{{ route('settings.index') }}#ai" class="font-semibold text-brand-700 hover:underline">Change</a></p>
                    @endif
                @endif
            </x-ui.card>

            <x-ui.card class="lg:col-span-2">
                <h3 class="text-base font-bold text-ink-900">Buy AI credits</h3>
                @if ($aiCredits['unlimited'])
                    <p class="mt-2 text-sm text-ink-600">Admins don’t need AI credits.</p>
                @elseif (! $aiPaid)
                    <p class="mt-2 text-sm text-ink-600">AI clips and AI captions come with a paid plan, with {{ number_format($starter['transcriptionMinutes']) }} AI credits every month on {{ $starter['name'] }}.</p>
                    <a href="#plans" class="btn btn-primary mt-4"><x-lucide-arrow-up class="size-4" /> See the plans</a>
                @elseif (! $canBuyAi)
                    <p class="mt-2 text-sm text-ink-600">AI credits are not on sale just now. Please check back soon.</p>
                @else
                    <form method="POST" action="{{ route('billing.checkout') }}" class="mt-4">
                        @csrf
                        <input type="hidden" name="type" value="ai">
                        <div class="flex flex-col gap-5 sm:flex-row sm:items-end">
                            <div>
                                <label for="buy-ai-packs" class="field-label">How many packs of {{ number_format($aiPack['credits']) }}</label>
                                <div class="mt-1 flex w-fit items-center rounded-xl bg-white ring-1 ring-ink-200">
                                    <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900 disabled:opacity-40" x-on:click="step(-1)" :disabled="packs <= 1" aria-label="One fewer"><x-lucide-minus class="size-4" /></button>
                                    <input id="buy-ai-packs" name="aiPacks" type="text" inputmode="numeric" readonly x-model="packs" value="{{ $aiPacks }}" class="w-16 border-0 bg-transparent p-0 text-center text-lg font-extrabold tabular-nums focus:ring-0">
                                    <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900 disabled:opacity-40" x-on:click="step(1)" :disabled="packs >= max" aria-label="One more"><x-lucide-plus class="size-4" /></button>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                @foreach ([1, 2, 5, 10] as $pick)
                                    @continue($pick > $aiPack['maxPacks'])
                                    <button type="button" class="rounded-full px-3 py-1.5 text-xs font-bold ring-1 transition" :class="packs === {{ $pick }} ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" x-on:click="packs = {{ $pick }}">{{ number_format($pick * $aiPack['credits']) }}</button>
                                @endforeach
                            </div>
                        </div>
                        @error('aiPacks')<p class="field-error mt-2">{{ $message }}</p>@enderror

                        <div class="mt-5 flex flex-col gap-4 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-sm text-ink-600"><span class="font-bold text-ink-900" x-text="credits(packs)">{{ AiCreditPack::creditsLabel($aiPacks * $aiPack['credits']) }}</span> = <span class="text-xl font-extrabold text-ink-900" x-text="money(packs * {{ Currency::amount($aiPack) }})">{{ Currency::money(AiCreditPack::priceFor($aiPacks)) }}</span></p>
                            <button type="submit" class="btn btn-primary" @disabled(! $paymentsOpen)><x-lucide-shopping-cart class="size-4" /> <span x-text="'Buy ' + credits(packs)">Buy AI credits</span></button>
                        </div>
                    </form>
                @endif
                <p class="mt-4 text-xs leading-5 text-ink-500">Pay with {{ $ways }}. Bought credits last {{ AiCreditPack::validityLabel() }} and are used after your plan’s credits for the month, the ones that end first first. Unused credits can be refunded within 7 days of buying; used ones can’t (see our <a href="{{ route('refunds') }}" class="font-semibold text-brand-700 hover:underline">refund policy</a>).</p>
            </x-ui.card>
        </div>
    </section>

    {{-- Team accounts: sold and managed on the Team page --}}
    @php($teamRunning = $user->team_ends_at?->isFuture())
    <section id="team" class="mt-10 scroll-mt-24">
        <x-ui.card>
            <div class="flex flex-wrap items-center gap-4">
                <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-lemon-100 text-ink-900"><x-lucide-users-round class="size-5" /></span>
                <div class="min-w-0 flex-[1_1_16rem]">
                    <h2 class="text-lg font-bold text-ink-900">Team accounts</h2>
                    <p class="text-sm text-ink-600">
                        @if ($teamRunning)
                            Paid until {{ $user->team_ends_at->format('M j, Y') }}. Up to {{ \App\Support\TeamPack::seatsLabel($teamPack['seats']) }} work in your account.
                        @else
                            Let up to {{ \App\Support\TeamPack::seatsLabel($teamPack['seats']) }} work in your account, each with what you allow{{ $teamPack['enabled'] ? ': '.\App\Support\TeamPack::offer().', on any plan' : '' }}.
                        @endif
                    </p>
                </div>
                <a href="{{ route('team.index') }}" class="btn btn-light btn-sm">{{ $teamRunning ? 'Manage your team' : 'See Team' }} <x-lucide-arrow-right class="size-4" /></a>
            </div>
        </x-ui.card>
    </section>

    {{-- Storage packs --}}
    @php($storage = $summary['storage'])
    <section id="storage" class="mt-10 scroll-mt-24">
        <div>
            <h2 class="text-xl font-extrabold text-ink-900">Storage</h2>
            <p class="mt-1 max-w-3xl text-sm text-ink-600">Everything in your library counts: pictures, videos, music, logos and slides for the Studio, files shared in your meetings, and any older recordings uploaded to LemonJuice. New recordings are saved on your computer{{ \App\Services\Cloud\CloudSave::offered() ? ', or in your own Google Drive or Dropbox,' : '' }} and don't count. {{ Plans::get('free')['name'] }} has {{ Plans::storageLabel(Plans::get('free')['storageMb']) }}, {{ $starter['name'] }} {{ Plans::storageLabel($starter['storageMb']) }}. Need more? Add a pack: it works as soon as it is paid and lasts {{ collect($storagePacks)->first()['days'] ?? 30 }} days.</p>
        </div>
        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-3">
            <x-ui.card>
                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">In use</p>
                <p class="mt-2 text-3xl font-extrabold text-ink-900 tabular-nums">{{ MediaStorage::humanBytes($storage['used']) }}</p>
                <div class="mt-3 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full {{ $storage['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $storage['percent']) }}%"></div></div>
                <p class="mt-2 text-sm text-ink-600">of {{ Plans::storageLabel($storage['planMb'] + $storage['boostMb']) }}: {{ Plans::storageLabel($storage['planMb']) }} with {{ $current['name'] }}{{ $storage['boostMb'] > 0 ? ', ' . Plans::storageLabel($storage['boostMb']) . ' from packs' : '' }}</p>
                @if ($storageBoosts->isNotEmpty())
                    <ul class="mt-5 space-y-3 border-t border-ink-100 pt-4 text-sm">
                        @foreach ($storageBoosts as $boost)
                            <li class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p class="font-semibold text-ink-900">+{{ Plans::storageLabel($boost->mb) }}</p>
                                    <p class="text-xs text-ink-500">{{ $boost->starts_at->isFuture() ? 'Starts ' . $boost->starts_at->format('M j') . ', ends' : 'Until' }} {{ $boost->expires_at->format('M j, Y') }}</p>
                                </div>
                                @if (isset($storagePacks[$boost->pack]))
                                    <form method="POST" action="{{ route('billing.checkout') }}">
                                        @csrf
                                        <input type="hidden" name="type" value="storage">
                                        <button type="submit" name="pack" value="{{ $boost->pack }}" class="inline-flex items-center gap-1.5 rounded-full bg-ink-50 px-2.5 py-1 text-xs font-bold text-ink-700 ring-1 ring-ink-200 hover:ring-ink-400" title="Adds {{ $storagePacks[$boost->pack]['days'] }} days after it ends" @disabled(! $paymentsOpen)><x-lucide-refresh-cw class="size-3.5" /> Renew</button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <p class="mt-5 text-xs leading-5 text-ink-500">Over your space? Nothing is deleted: new files just can't be added to your library until you free some up or add a pack.</p>
            </x-ui.card>

            <x-ui.card class="lg:col-span-2">
                <h3 class="text-base font-bold text-ink-900">Add storage</h3>
                <form method="POST" action="{{ route('billing.checkout') }}" class="mt-4">
                    @csrf
                    <input type="hidden" name="type" value="storage">
                    <div class="grid gap-4 sm:grid-cols-3">
                        @foreach ($storagePacks as $pack)
                            <div class="flex flex-col rounded-2xl p-4 ring-1 ring-ink-200">
                                <p class="text-2xl font-extrabold text-ink-900">+{{ $pack['label'] }}</p>
                                <p class="mt-1 text-sm text-ink-600">{{ Currency::price($pack) }} for {{ $pack['days'] }} days</p>
                                @if ($pack['gcashOnly'])
                                    <p class="mt-1 text-xs font-semibold text-ink-500">{{ $bankOn ? 'GCash or bank transfer' : 'GCash only' }}</p>
                                @endif
                                <div class="mt-auto pt-4">
                                    <button type="submit" name="pack" value="{{ $pack['key'] }}" class="btn {{ $loop->index === 1 ? 'btn-primary' : 'btn-light' }} w-full" @disabled(! $paymentsOpen || ($pack['gcashOnly'] && ! $gcashOn && ! $bankOn))><x-lucide-hard-drive class="size-4" /> Add {{ $pack['label'] }}</button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    @error('pack')
                        <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </form>
                @php($gcashOnlyPacks = \App\Services\Usage\StorageBoosts::gcashOnlyLabels())
                <p class="mt-4 text-xs leading-5 text-ink-500">Pay with {{ $ways }}{{ $gcashOnlyPacks !== '' && $paypalOn ? '; ' . $gcashOnlyPacks . ' with ' . Plans::waysToPay($methods, true) . ' only, as PayPal\'s fee is more than they cost' : '' }}. A pack doesn't renew by itself: buy the same one again before it ends and it carries on from there.</p>
            </x-ui.card>
        </div>
    </section>

    {{-- Methods + history --}}
    <section class="mt-10 grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card>
            <h2 class="text-base font-bold text-ink-900">How you can pay</h2>
            <ul class="mt-4 space-y-4 text-sm">
                @if ($usd)
                    <li class="text-ink-600">Outside the Philippines you pay in US dollars, with PayPal.</li>
                @else
                <li class="flex gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#007DFE] text-xs font-extrabold text-white" aria-hidden="true">G</span>
                    <div>
                        <p class="font-semibold text-ink-900">GCash {!! $gcashOn ? '' : '<span class="text-xs font-medium text-ink-500">(not open just now)</span>' !!}</p>
                        <p class="text-ink-600">Send the amount, upload the receipt screenshot and Ref No. Our AI checks it in seconds; a person checks the rest.</p>
                    </div>
                </li>
                @if ($bankOn)
                    <li class="flex gap-3">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-600 text-white" aria-hidden="true"><x-lucide-landmark class="size-5" /></span>
                        <div>
                            <p class="font-semibold text-ink-900">Bank transfer</p>
                            <p class="text-ink-600">Send the amount from your bank app (InstaPay or PESONet), then upload a screenshot of the transfer and its reference number. We check it the same way.</p>
                        </div>
                    </li>
                @endif
                @endif
                <li class="flex gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#003087] text-xs font-extrabold text-white">P</span>
                    <div>
                        <p class="font-semibold text-ink-900">PayPal {!! $paypalOn ? '' : '<span class="text-xs font-medium text-ink-500">(not open just now)</span>' !!}</p>
                        <p class="text-ink-600">PayPal balance, or a debit/credit card. Your plan starts as soon as PayPal confirms.</p>
                    </div>
                </li>
            </ul>
        </x-ui.card>

        <x-ui.card padding="p-0" class="lg:col-span-2">
            <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Payments</h2>
            @if ($payments->isEmpty())
                <p class="px-6 pt-2 pb-6 text-sm text-ink-600">No payments yet.</p>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full min-w-[560px] text-left text-sm">
                        <thead class="border-y border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                            <tr><th class="px-6 py-2.5">Date</th><th class="px-3 py-2.5">Item</th><th class="px-3 py-2.5">Amount</th><th class="px-3 py-2.5">Method</th><th class="px-3 py-2.5">Status</th><th class="px-6 py-2.5"></th></tr>
                        </thead>
                        <tbody>
                            @foreach ($payments as $payment)
                                <tr class="border-b border-ink-100 last:border-0">
                                    <td class="px-6 py-3 whitespace-nowrap text-ink-700">{{ $payment->created_at->format('M j, Y') }}</td>
                                    <td class="px-3 py-3 font-semibold text-ink-900">{{ $payment->title }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-900">{{ Plans::money($payment->amount, $payment->currency) }}</td>
                                    <td class="px-3 py-3 text-ink-700">{{ \App\Models\Payment::methodName($payment->method) ?? '—' }}</td>
                                    <td class="px-3 py-3"><x-ui.badge :color="$payment->statusColor()">{{ $payment->statusLabel() }}</x-ui.badge></td>
                                    <td class="px-6 py-3 text-right">
                                        @if ($payment->isOpen())
                                            <a href="{{ route('pay.show', $payment->token) }}" class="font-semibold text-brand-700 hover:underline">Open</a>
                                        @elseif ($payment->status === 'paid')
                                            <a href="{{ route('billing.receipt', $payment->token) }}" class="inline-flex items-center gap-1 font-semibold text-brand-700 hover:underline" target="_blank" rel="noopener" data-receipt-link><x-lucide-receipt class="size-4" /> Receipt</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
    </section>
</x-layouts.app>
