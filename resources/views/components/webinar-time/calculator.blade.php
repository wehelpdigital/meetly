@props(['hours' => 1.5, 'webinars' => 2, 'heading' => 'How much webinar time do I need?', 'lead' => 'Move the sliders to match your plans.', 'idPrefix' => 'calc'])
{{--
    The webinar time calculator (Alpine), used on the pricing page: how long one
    webinar is × how many → the packs to buy, the price and the time left over.
    The number of people never changes the price. Prices come from
    App\Support\WebinarTime (DS AXIS's settings). The slot is shown under the
    result inside the same Alpine scope, so actions can use `packs`, `money()`
    and `time()`.
--}}
@use('App\Support\Currency')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $pricing = WebinarTime::pricing();
    $packMinutes = WebinarTime::packMinutes();
    $maxHours = max(1, intdiv($pricing['maxSessionMinutes'], 60));
    // As many webinars as one checkout can cover, 12 at most.
    $maxWebinars = max(1, min(12, intdiv($pricing['maxPacks'] * $packMinutes, $maxHours * 60)));
    $webinars = min($maxWebinars, (int) $webinars);
    $startMinutes = (int) round($hours * 60) * $webinars;
    $startPacks = WebinarTime::packsFor($startMinutes);
@endphp
<div {{ $attributes->merge(['class' => 'overflow-hidden rounded-[2rem] bg-white shadow-lift ring-1 ring-ink-100']) }}
    x-data="{
        hours: {{ (float) $hours }},
        webinars: {{ $webinars }},
        pack: {{ $packMinutes }},
        price: {{ Currency::amount($pricing) }},
        get minutes() { return Math.round(this.hours * 60) * this.webinars; },
        get packs() { return Math.max(1, Math.ceil(this.minutes / this.pack)); },
        get total() { return this.packs * this.price; },
        get left() { return this.packs * this.pack - this.minutes; },
        money(n) { n = Math.round(Number(n) * 100) / 100; return {{ Js::from(Currency::forScript()['symbol']) }} + n.toLocaleString('en-US', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); },
        time(min) {
            const h = Math.floor(min / 60), m = min % 60;
            if (! h) { return m + ' min'; }
            return m ? h + ' hr ' + m + ' min' : h + (h === 1 ? ' hour' : ' hours');
        },
    }">
    <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]">
        <div class="p-6 sm:p-9">
            <h3 class="flex items-center gap-2 text-lg font-extrabold text-ink-900"><x-lucide-calculator class="size-5 text-brand-600" /> {{ $heading }}</h3>
            <p class="mt-1 text-sm text-ink-500">{{ $lead }}</p>

            <div class="mt-8 space-y-8">
                <div>
                    <div class="flex items-baseline justify-between gap-4">
                        <label for="{{ $idPrefix }}-hours" class="text-sm font-bold text-ink-800">How long is one webinar?</label>
                        <span class="text-right text-2xl font-extrabold text-ink-900 tabular-nums" x-text="time(Math.round(hours * 60))">{{ Plans::minutesLabel((int) round($hours * 60)) }}</span>
                    </div>
                    <input id="{{ $idPrefix }}-hours" type="range" min="0.5" max="{{ $maxHours }}" step="0.5" x-model.number="hours" :aria-valuetext="time(Math.round(hours * 60))" class="mt-3 w-full accent-brand-600">
                    <div class="mt-1 flex justify-between text-xs text-ink-500"><span>30 min</span><span>{{ $maxHours }} hours</span></div>
                </div>
                <div>
                    <div class="flex items-baseline justify-between gap-4">
                        <label for="{{ $idPrefix }}-webinars" class="text-sm font-bold text-ink-800">How many webinars?</label>
                        <span class="text-2xl font-extrabold text-ink-900 tabular-nums" x-text="webinars">{{ $webinars }}</span>
                    </div>
                    <input id="{{ $idPrefix }}-webinars" type="range" min="1" max="{{ $maxWebinars }}" step="1" x-model.number="webinars" class="mt-3 w-full accent-brand-600">
                    <div class="mt-1 flex justify-between text-xs text-ink-500"><span>1</span><span>{{ $maxWebinars }}</span></div>
                </div>
            </div>

            <p class="mt-8 rounded-2xl bg-ink-50 p-4 text-sm leading-6 text-ink-600 ring-1 ring-ink-100">
                <strong class="text-ink-900">No slider for the audience:</strong> the price is the same for 20 people or {{ $pricing['maxPeople'] }}. You need no webinar time when your webinar has no more people than your plan holds.
            </p>
        </div>

        <div class="relative bg-ink-950 p-6 text-white sm:p-9" aria-live="polite">
            <div aria-hidden="true" class="absolute -top-16 -right-16 size-56 rounded-full bg-brand-600/40 blur-3xl"></div>
            <div class="relative">
                <p class="text-xs font-bold tracking-wide text-ink-400 uppercase">You pay</p>
                <p class="mt-2 text-5xl font-extrabold tracking-tight tabular-nums" x-text="money(total)">{{ Currency::money(WebinarTime::priceFor($startPacks)) }}</p>
                <p class="mt-1 text-sm text-ink-300">once, with {{ Plans::waysToPay() }}</p>

                <dl class="mt-6 space-y-3 border-t border-white/10 pt-6 text-sm">
                    <div class="flex justify-between gap-4">
                        <dt class="text-ink-400">Your webinars</dt>
                        <dd class="text-right font-semibold tabular-nums" x-text="time(minutes)">{{ Plans::minutesLabel($startMinutes) }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-ink-400">Webinar time you buy</dt>
                        <dd class="text-right font-semibold tabular-nums" x-text="time(packs * pack)">{{ Plans::minutesLabel($startPacks * $packMinutes) }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-ink-400">Left for next time</dt>
                        <dd class="text-right font-semibold tabular-nums" x-text="left > 0 ? time(left) : 'None'">{{ $startPacks * $packMinutes > $startMinutes ? Plans::minutesLabel($startPacks * $packMinutes - $startMinutes) : 'None' }}</dd>
                    </div>
                </dl>
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
