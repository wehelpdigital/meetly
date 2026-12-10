@php
    use App\Support\Credits;
    use App\Support\Plans;
    use App\Services\Media\MediaStorage;
    $current = $summary['plan'];
    $large = $summary['largeRoom'];
    $credits = $summary['credits'];
    $gcashOn = (bool) ($methods['gcash']['enabled'] ?? false);
    $paypalOn = (bool) ($methods['paypal']['enabled'] ?? false);
    $starter = Plans::get('starter');
    $quickPicks = collect([$pricing['min'], 50, 100, 200, 500, 1000])->filter(fn ($n) => $n >= $pricing['min'] && $n <= $pricing['max'])->unique()->sort()->values();
@endphp
<x-layouts.app title="Plan & billing" heading="Plan & billing" subheading="Your plan, your credits, what you've used this month, and your payments.">
    @if (session('error'))
        <div class="mb-6 flex items-start gap-3 rounded-2xl bg-red-50 p-4 text-sm font-medium text-red-800 ring-1 ring-red-200"><x-lucide-circle-alert class="mt-0.5 size-5 shrink-0" /> {{ session('error') }}</div>
    @endif

    {{-- Current plan + usage --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-600 to-brand-900 p-6 text-white shadow-glow lg:col-span-1">
            <div class="absolute -top-12 -right-12 size-44 rounded-full bg-white/10 blur-2xl"></div>
            <p class="text-xs font-bold tracking-wide text-white/70 uppercase">Current plan</p>
            <p class="mt-2 text-3xl font-extrabold">{{ $current['name'] }}</p>
            <p class="mt-1 text-white/80">{{ $current['unlimited'] ? 'No limits on this admin account' : ($current['price'] > 0 ? Plans::money($current['price']) . ' / month' : 'Free forever') }}</p>
            <ul class="mt-5 space-y-2 text-sm text-white/90">
                <li class="flex items-center gap-2"><x-lucide-users class="size-4 text-white/70" /> Up to {{ $current['maxParticipants'] }} people per meeting</li>
                <li class="flex items-center gap-2"><x-lucide-timer class="size-4 text-white/70" /> Meetings up to {{ Plans::minutesLabel($current['maxMeetingMinutes']) }}</li>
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
            <div class="mt-5 grid gap-5 sm:grid-cols-3">
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-coins class="size-4 text-brand-600" /> Credits</p>
                    @if ($credits['canBuy'] || $credits['left'] > 0)
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ number_format($credits['left'], 1) }} <span class="text-sm font-semibold text-ink-500">left</span></p>
                        <p class="mt-2 text-xs text-ink-500">{{ Credits::label($credits['used']) }} used this month</p>
                        @if ($current['unlimited'])
                            <p class="mt-1 text-xs text-ink-500">Not needed: big rooms on this admin account don't use credits</p>
                        @elseif ($large['cap'] > 0)
                            <p class="mt-1 text-xs text-ink-500">Plus {{ round(max(0, $large['cap'] - $large['used']) / 60, 1) }} h included with {{ $current['name'] }}</p>
                        @endif
                        <a href="#credits" class="mt-2 inline-flex items-center gap-1 text-xs font-bold text-brand-700 hover:underline">Add credits <x-lucide-arrow-down class="size-3.5" /></a>
                    @else
                        <p class="mt-2 text-sm text-ink-600">Rooms of more than {{ $pricing['freePeople'] }} people use credits. They come with {{ $starter['name'] }}.</p>
                    @endif
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-hard-drive class="size-4 text-brand-600" /> Storage</p>
                    <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ MediaStorage::humanBytes($summary['storage']['used']) }}</p>
                    <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full {{ $summary['storage']['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $summary['storage']['percent']) }}%"></div></div>
                    <p class="mt-2 text-xs text-ink-500">of {{ Plans::storageLabel($summary['storage']['planMb'] + $summary['storage']['boostMb']) }}</p>
                    <a href="#storage" class="mt-2 inline-flex items-center gap-1 text-xs font-bold text-brand-700 hover:underline">More storage <x-lucide-arrow-down class="size-3.5" /></a>
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-captions class="size-4 text-brand-600" /> AI transcripts</p>
                    <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ $summary['transcription']['used'] }} <span class="text-sm font-semibold text-ink-500">min</span></p>
                    <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full bg-emerald-500" style="width: {{ max(2, $summary['transcription']['percent']) }}%"></div></div>
                    <p class="mt-2 text-xs text-ink-500">{{ $current['unlimited'] ? 'No limit' : 'of ' . $summary['transcription']['cap'] . ' min' }}</p>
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
                <p class="mt-1 text-sm text-ink-600">Pay with GCash or PayPal. No automatic charges — renew when you're ready.</p>
            </div>
            <div class="inline-flex items-center rounded-2xl bg-white p-1 shadow-soft ring-1 ring-ink-100" role="group" aria-label="Billing period">
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-semibold transition" :class="!yearly ? 'bg-ink-900 text-white' : 'text-ink-600 hover:text-ink-900'" x-on:click="yearly = false">Monthly</button>
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-semibold transition" :class="yearly ? 'bg-ink-900 text-white' : 'text-ink-600 hover:text-ink-900'" x-on:click="yearly = true">Yearly <span class="ml-1 rounded-full bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700">2 months free</span></button>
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
                    <p class="mt-1 min-h-10 text-sm text-ink-600">{{ $plan['active'] ? ($plan['tagline'] ?? '') : 'No longer sold. Yours stays until it ends; then pick Starter and add credits for big rooms.' }}</p>
                    <div class="mt-4">
                        @if ($plan['price'] <= 0)
                            <p class="text-4xl font-extrabold text-ink-900">₱0</p>
                            <p class="text-sm text-ink-500">forever</p>
                        @else
                            <p class="text-4xl font-extrabold text-ink-900" x-text="yearly ? @js(Plans::money($plan['yearlyPrice'])) : @js(Plans::money($plan['price']))">{{ Plans::money($plan['price']) }}</p>
                            <p class="text-sm text-ink-500" x-text="yearly ? 'per year (≈ {{ Plans::money(round($plan['yearlyPrice'] / 12)) }}/mo)' : 'per month'">per month</p>
                        @endif
                    </div>
                    <ul class="mt-5 flex-1 space-y-2.5 text-sm text-ink-700">
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>Up to <strong>{{ $plan['maxParticipants'] }}</strong> people</span></li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Meetings up to {{ Plans::minutesLabel($plan['maxMeetingMinutes']) }}</li>
                        @if ($plan['price'] > 0)
                            <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>Webinars, and <strong>credits</strong> for rooms of up to {{ $pricing['maxPeople'] }}</span></li>
                        @endif
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Live Studio, recording &amp; editor</li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>{{ Plans::storageLabel($plan['storageMb']) }} storage · {{ $plan['transcriptionMinutes'] }} min AI transcripts</span></li>
                        <li class="flex gap-2">
                            @if ($plan['aiClips'])
                                <x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>AI highlight clips</span>
                            @else
                                <x-lucide-minus class="mt-0.5 size-4 shrink-0 text-ink-300" /> <span class="text-ink-500">Recordings show a small Meetly mark</span>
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

    {{-- Credits --}}
    <section id="credits" class="mt-10 scroll-mt-24"
        x-data="{
            amount: {{ (int) $creditsAmount }},
            p: @js(Credits::forCalculator()),
            peso(n) { return '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 2 }); },
            unit(n) { let price = this.p.price; for (const t of this.p.tiers) { if (n >= t.from) { price = t.price; } } return price; },
            get valid() { return Number.isInteger(this.amount) && this.amount >= this.p.min && this.amount <= this.p.max; },
            get total() { return Math.round(this.amount * this.unit(this.amount) * 100) / 100; },
            step(by) { this.amount = Math.min(this.p.max, Math.max(this.p.min, (parseInt(this.amount) || 0) + by)); },
        }"
        x-on:credits-picked.window="amount = $event.detail.credits; $nextTick(() => $refs.buy && $refs.buy.scrollIntoView({ behavior: 'smooth', block: 'center' }))"
        @if ($creditsWanted) x-init="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth' }))" @endif>
        <div>
            <h2 class="text-xl font-extrabold text-ink-900">Credits</h2>
            <p class="mt-1 max-w-3xl text-sm text-ink-600">For meetings and webinars of more than {{ $pricing['freePeople'] }} people. <strong class="text-ink-800">1 credit = 1 person for 1 hour</strong>, counted by the second, and only while your room is over {{ $pricing['freePeople'] }}. Rooms of up to {{ $pricing['freePeople'] }} never use credits.</p>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-3">
            <x-ui.card>
                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Credits left</p>
                <p class="mt-2 text-4xl font-extrabold text-ink-900 tabular-nums">{{ number_format($credits['left'], 1) }}</p>
                <p class="mt-1 text-sm text-ink-600">{{ Credits::label($credits['used']) }} used since {{ $summary['periodStart']->format('M j') }}</p>
                @if (! $user->isPaying() && $credits['left'] > 0)
                    <p class="mt-3 rounded-xl bg-amber-50 p-3 text-xs leading-5 text-amber-900 ring-1 ring-amber-200">Your credits are kept until they expire. Renew {{ $starter['name'] }} to use them again.</p>
                @endif
                @if (count($credits['lots']) > 0)
                    <ul class="mt-5 space-y-3 border-t border-ink-100 pt-4 text-sm">
                        @foreach ($credits['lots'] as $lot)
                            <li class="flex items-start gap-3">
                                <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-xl {{ $lot['source'] === 'admin' ? 'bg-accent-50 text-accent-600' : 'bg-brand-50 text-brand-600' }}">
                                    <x-dynamic-component :component="$lot['source'] === 'admin' ? 'lucide-gift' : 'lucide-package'" class="size-4" />
                                </span>
                                <div class="min-w-0">
                                    <p class="font-semibold text-ink-900">{{ Credits::label($lot['left']) }} left <span class="font-normal text-ink-500">of {{ number_format($lot['credits'], 1) }}</span></p>
                                    <p class="text-xs text-ink-500">Expires {{ $lot['expiresAt']->format('M j, Y') }}{{ $lot['source'] === 'admin' ? ' · added by Meetly' : '' }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-4 text-xs text-ink-500">We use the credits that expire first.</p>
                @else
                    <p class="mt-5 border-t border-ink-100 pt-4 text-sm text-ink-600">No credits yet.</p>
                @endif
            </x-ui.card>

            <x-ui.card class="lg:col-span-2">
                <div x-ref="buy">
                    <h3 class="text-base font-bold text-ink-900">Buy credits</h3>
                    @if (! $pricing['enabled'])
                        <p class="mt-2 text-sm text-ink-600">Credits are not on sale just now. Please check back soon.</p>
                    @elseif (! $credits['canBuy'])
                        <div class="mt-3 flex flex-col gap-4 rounded-2xl bg-brand-50 p-5 ring-1 ring-brand-100 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p class="font-semibold text-ink-900">Credits come with a paid plan.</p>
                                <p class="mt-1 text-sm text-ink-600">Get {{ $starter['name'] }} ({{ Plans::money($starter['price']) }}/month) to unlock webinars and credits for rooms of up to {{ $pricing['maxPeople'] }} people.</p>
                            </div>
                            <a href="#plans" class="btn btn-primary shrink-0">Get {{ $starter['name'] }} first</a>
                        </div>
                    @else
                        <form method="POST" action="{{ route('billing.checkout') }}" class="mt-4">
                            @csrf
                            <input type="hidden" name="type" value="credits">
                            <div class="flex flex-col gap-5 sm:flex-row sm:items-end">
                                <div>
                                    <label for="buy-credits" class="field-label">How many credits</label>
                                    <div class="mt-1 flex items-center rounded-xl bg-white ring-1 ring-ink-200">
                                        <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900" x-on:click="step(-10)" aria-label="10 fewer"><x-lucide-minus class="size-4" /></button>
                                        <input id="buy-credits" name="credits" type="number" inputmode="numeric" min="{{ $pricing['min'] }}" max="{{ $pricing['max'] }}" step="1" x-model.number="amount" value="{{ (int) $creditsAmount }}" class="w-24 border-0 p-0 text-center text-lg font-extrabold tabular-nums focus:ring-0" required>
                                        <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900" x-on:click="step(10)" aria-label="10 more"><x-lucide-plus class="size-4" /></button>
                                    </div>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($quickPicks as $pick)
                                        <button type="button" class="rounded-full px-3 py-1.5 text-xs font-bold ring-1 transition" :class="amount === {{ $pick }} ? 'bg-ink-900 text-white ring-ink-900' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" x-on:click="amount = {{ $pick }}">{{ number_format($pick) }}</button>
                                    @endforeach
                                </div>
                            </div>
                            @error('credits')
                                <p class="field-error mt-2">{{ $message }}</p>
                            @enderror

                            <div class="mt-5 flex flex-col gap-4 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100 sm:flex-row sm:items-center sm:justify-between">
                                <p class="text-sm text-ink-600" x-show="valid">
                                    <span class="font-bold text-ink-900" x-text="amount.toLocaleString('en-PH')"></span> credits ×
                                    <span class="font-bold text-ink-900" x-text="peso(unit(amount))"></span> =
                                    <span class="text-xl font-extrabold text-ink-900" x-text="peso(total)"></span>
                                </p>
                                <p class="text-sm text-red-700" x-show="!valid" x-cloak>Choose {{ number_format($pricing['min']) }} to {{ number_format($pricing['max']) }} credits.</p>
                                <button type="submit" class="btn btn-primary" @disabled(! $paymentsOpen) :disabled="{{ $paymentsOpen ? '!valid' : 'true' }}">
                                    <x-lucide-shopping-cart class="size-4" /> <span x-text="valid ? 'Buy ' + amount.toLocaleString('en-PH') + ' credits' : 'Buy credits'">Buy credits</span>
                                </button>
                            </div>
                        </form>
                    @endif

                    <div @class(['mt-5 grid grid-cols-1 gap-3', 'sm:grid-cols-2' => count($tiers) === 2, 'sm:grid-cols-3' => count($tiers) >= 3])>
                        @foreach ($tiers as $tier)
                            <div class="rounded-2xl p-4 ring-1 ring-ink-100">
                                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">{{ number_format($tier['from']) }}{{ $tier['to'] ? '–' . number_format($tier['to']) : '+' }} credits</p>
                                <p class="mt-1 text-xl font-extrabold text-ink-900">{{ Plans::money($tier['price']) }} <span class="text-sm font-semibold text-ink-500">each</span></p>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-4 text-xs leading-5 text-ink-500">Pay with GCash or PayPal. Credits last {{ Credits::validityLabel() }} from the day you buy them. Unused credits can be refunded within 7 days of buying; used credits can't (see our <a href="{{ route('refunds') }}" class="font-semibold text-brand-700 hover:underline">refund policy</a>).</p>
                </div>
            </x-ui.card>
        </div>

        <x-credits.calculator class="mt-6" id-prefix="billing-calc" heading="Not sure how many? Work it out" lead="Pick the size and length of your meeting or webinar.">
            @if ($credits['canBuy'])
                <button type="button" class="btn btn-white mt-7 w-full" x-show="needsCredits" x-on:click="$dispatch('credits-picked', { credits: buyable })">
                    <span x-text="'Buy ' + label(buyable)">Buy these credits</span>
                </button>
            @endif
        </x-credits.calculator>
    </section>

    {{-- Storage packs --}}
    @php
        $storage = $summary['storage'];
        $creditsLeft = (float) $credits['left'];
    @endphp
    <section id="storage" class="mt-10 scroll-mt-24">
        <div>
            <h2 class="text-xl font-extrabold text-ink-900">Storage</h2>
            <p class="mt-1 max-w-3xl text-sm text-ink-600">Recordings, uploads and files shared in your meetings all count. {{ Plans::get('free')['name'] }} has {{ Plans::storageLabel(Plans::get('free')['storageMb']) }}, {{ $starter['name'] }} {{ Plans::storageLabel($starter['storageMb']) }}. Need more? Add a pack with your credits: it works at once and lasts {{ collect($storagePacks)->first()['days'] ?? 30 }} days.</p>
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
                                    <p class="text-xs text-ink-500">
                                        @if ($boost->starts_at->isFuture())
                                            Starts {{ $boost->starts_at->format('M j') }}, ends {{ $boost->expires_at->format('M j, Y') }}
                                        @elseif ($boost->renewed_at)
                                            Until {{ $boost->expires_at->format('M j, Y') }}, then the renewal
                                        @else
                                            Until {{ $boost->expires_at->format('M j, Y') }}
                                        @endif
                                    </p>
                                </div>
                                @unless ($boost->renewed_at)
                                    <form method="POST" action="{{ route('billing.storage.renewal', $boost) }}">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="auto_renew" value="{{ $boost->auto_renew ? 0 : 1 }}">
                                        <button type="submit" class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-bold ring-1 {{ $boost->auto_renew ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-ink-50 text-ink-600 ring-ink-200' }}" title="{{ $boost->auto_renew ? 'Turn auto-renew off' : 'Turn auto-renew on' }}">
                                            <x-lucide-refresh-cw class="size-3.5" /> {{ $boost->auto_renew ? 'Renews' : 'Ends' }}
                                        </button>
                                    </form>
                                @endunless
                            </li>
                        @endforeach
                    </ul>
                @endif
                <p class="mt-5 text-xs leading-5 text-ink-500">Over your space? Nothing is deleted: new recordings and files just can't be saved until you free some up or add a pack.</p>
            </x-ui.card>

            <x-ui.card class="lg:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-base font-bold text-ink-900">Add storage</h3>
                    @if ($storagePaid)
                        <p class="text-sm text-ink-600">You have <strong class="text-ink-900">{{ Credits::label($creditsLeft) }}</strong></p>
                    @endif
                </div>
                @if (! $storagePaid)
                    <div class="mt-4 rounded-2xl bg-brand-50 p-4 ring-1 ring-brand-100">
                        <p class="text-sm font-bold text-ink-900">More storage comes with {{ $starter['name'] }}</p>
                        <p class="mt-1 text-sm text-ink-600">Get {{ $starter['name'] }} ({{ Plans::money($starter['price']) }}/month) for {{ Plans::storageLabel($starter['storageMb']) }}, then add packs with credits whenever you need more.</p>
                        <a href="#plans" class="btn btn-primary mt-3">See {{ $starter['name'] }}</a>
                    </div>
                @endif
                <form method="POST" action="{{ route('billing.storage') }}" class="mt-4">
                    @csrf
                    <div class="grid gap-4 sm:grid-cols-3">
                        @foreach ($storagePacks as $pack)
                            @php $short = max(0, $pack['credits'] - $creditsLeft); @endphp
                            <div class="flex flex-col rounded-2xl p-4 ring-1 ring-ink-200">
                                <p class="text-2xl font-extrabold text-ink-900">+{{ $pack['label'] }}</p>
                                <p class="mt-1 text-sm text-ink-600">{{ $pack['days'] }} days · {{ Credits::label($pack['credits']) }}</p>
                                <button type="submit" name="pack" value="{{ $pack['key'] }}" class="btn {{ $loop->index === 1 ? 'btn-primary' : 'btn-white' }} mt-4 w-full" @disabled(! $storagePaid || $short > 0)>
                                    <x-lucide-hard-drive class="size-4" /> Add {{ $pack['label'] }}
                                </button>
                                @if ($storagePaid && $short > 0)
                                    <p class="mt-2 text-xs text-ink-500">{{ Credits::label(ceil($short)) }} short. <a href="#credits" class="font-semibold text-brand-700 hover:underline">Buy credits</a></p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    @if ($storagePaid)
                        <label class="mt-4 flex items-center gap-2 text-sm text-ink-700">
                            <input type="hidden" name="auto_renew" value="0">
                            <input type="checkbox" name="auto_renew" value="1" class="checkbox">
                            Renew it from my credits when it ends (turn off any time)
                        </label>
                    @endif
                    @error('pack')
                        <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </form>
            </x-ui.card>
        </div>
    </section>

    {{-- Methods + history --}}
    <section class="mt-10 grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card>
            <h2 class="text-base font-bold text-ink-900">How you can pay</h2>
            <ul class="mt-4 space-y-4 text-sm">
                <li class="flex gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#007DFE] text-xs font-extrabold text-white">G</span>
                    <div>
                        <p class="font-semibold text-ink-900">GCash {!! $gcashOn ? '' : '<span class="text-xs font-medium text-ink-500">(not open just now)</span>' !!}</p>
                        <p class="text-ink-600">Send the amount, upload the receipt screenshot and Ref No. Our AI checks it in seconds; a person checks the rest.</p>
                    </div>
                </li>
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
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-900">{{ Plans::money($payment->amount) }}</td>
                                    <td class="px-3 py-3 text-ink-700">{{ $payment->method ? ($payment->method === 'gcash' ? 'GCash' : 'PayPal') : '—' }}</td>
                                    <td class="px-3 py-3"><x-ui.badge :color="$payment->statusColor()">{{ $payment->statusLabel() }}</x-ui.badge></td>
                                    <td class="px-6 py-3 text-right">
                                        @if ($payment->isOpen())
                                            <a href="{{ route('pay.show', $payment->token) }}" class="font-semibold text-brand-700 hover:underline">Open</a>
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
