@props(['people' => 30, 'hours' => 2, 'webinar' => false, 'heading' => 'How many credits do I need?', 'lead' => 'Move the sliders to match your event.', 'idPrefix' => 'calc'])
{{--
    The credits calculator (Alpine), used on the pricing page and in Billing.
    A meeting of 2–100 people or a webinar of 2–200 × hours 0.5–8 → credits
    needed (a meeting: people × hours; a webinar: a tenth of that; only above
    the free size), the unit price at that tier and the total. Prices come from
    App\Support\Credits (DS AXIS's settings). The slot is shown under the
    result inside the same Alpine scope, so actions can use `credits`,
    `buyable`, `needsCredits` and `peso()`.
--}}
@use('App\Support\Credits')
@use('App\Support\Plans')
@php
    $data = Credits::forCalculator();
    $maxHours = max(1, $data['maxSessionMinutes'] / 60);
    $starterName = Plans::get('starter')['name'];
@endphp
<div {{ $attributes->merge(['class' => 'overflow-hidden rounded-[2rem] bg-white shadow-lift ring-1 ring-ink-100']) }}
    x-data="{
        people: {{ (int) $people }},
        hours: {{ (float) $hours }},
        webinar: @js((bool) $webinar),
        p: @js($data),
        kind(webinar) { this.webinar = webinar; this.people = Math.min(this.people, this.largest); },
        get largest() { return this.webinar ? this.p.maxWebinarPeople : this.p.maxPeople; },
        peso(n) { return '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 2 }); },
        unit(n) { let price = this.p.price; for (const t of this.p.tiers) { if (n >= t.from) { price = t.price; } } return price; },
        get needsCredits() { return this.people > this.p.freePeople; },
        get credits() { return this.needsCredits ? Math.ceil(this.people * Math.round(this.hours * 60) / 60 / (this.webinar ? this.p.viewersPerCredit : 1)) : 0; },
        get buyable() { return Math.min(this.p.max, Math.max(this.p.min, this.credits)); },
        get unitPrice() { return this.unit(this.credits); },
        get total() { return Math.round(this.credits * this.unitPrice * 100) / 100; },
        get perPerson() { return this.people > 0 ? this.total / this.people : 0; },
        get nextTier() { return this.p.tiers.find(t => t.from > this.credits && t.price < this.unitPrice) || null; },
        label(n) { return n.toLocaleString('en-PH') + (n === 1 ? ' credit' : ' credits'); },
    }">
    <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]">
        <div class="p-6 sm:p-9">
            <h3 class="flex items-center gap-2 text-lg font-extrabold text-ink-900"><x-lucide-calculator class="size-5 text-brand-600" /> {{ $heading }}</h3>
            <p class="mt-1 text-sm text-ink-500">{{ $lead }}</p>

            <div class="mt-6 inline-flex rounded-2xl bg-ink-50 p-1 ring-1 ring-ink-100" role="group" aria-label="What is it?">
                @foreach ([[false, 'Meeting', 'users'], [true, 'Webinar', 'presentation']] as [$isWebinar, $kindName, $kindIcon])
                    <button type="button" x-on:click="kind(@js($isWebinar))" :aria-pressed="webinar === @js($isWebinar)" aria-pressed="{{ (bool) $webinar === $isWebinar ? 'true' : 'false' }}"
                        :class="webinar === @js($isWebinar) ? 'bg-white text-ink-900 shadow-soft' : 'text-ink-600 hover:text-ink-900'"
                        class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-bold"><x-dynamic-component :component="'lucide-' . $kindIcon" class="size-4" /> {{ $kindName }}</button>
                @endforeach
            </div>

            <div class="mt-7 space-y-8">
                <div>
                    <div class="flex items-baseline justify-between gap-4">
                        <label for="{{ $idPrefix }}-people" class="text-sm font-bold text-ink-800" x-text="webinar ? 'People watching' : 'People in the room'">People in the room</label>
                        <span class="text-2xl font-extrabold text-ink-900 tabular-nums" x-text="people">{{ (int) $people }}</span>
                    </div>
                    <input id="{{ $idPrefix }}-people" type="range" min="2" max="{{ $data[$webinar ? 'maxWebinarPeople' : 'maxPeople'] }}" :max="largest" step="1" x-model.number="people" class="mt-3 w-full accent-brand-600">
                    <div class="mt-1 flex justify-between text-xs text-ink-400"><span>2</span><span>{{ $data['freePeople'] }} free</span><span x-text="largest">{{ $data[$webinar ? 'maxWebinarPeople' : 'maxPeople'] }}</span></div>
                </div>
                <div>
                    <div class="flex items-baseline justify-between gap-4">
                        <label for="{{ $idPrefix }}-hours" class="text-sm font-bold text-ink-800">How long (hours)</label>
                        <span class="text-2xl font-extrabold text-ink-900 tabular-nums" x-text="hours">{{ (float) $hours }}</span>
                    </div>
                    <input id="{{ $idPrefix }}-hours" type="range" min="0.5" max="{{ $maxHours }}" step="0.5" x-model.number="hours" class="mt-3 w-full accent-brand-600">
                    <div class="mt-1 flex justify-between text-xs text-ink-400"><span>30 min</span><span>{{ $maxHours }} hours</span></div>
                </div>
            </div>

            <p class="mt-8 rounded-2xl bg-ink-50 p-4 text-sm leading-6 text-ink-600 ring-1 ring-ink-100">
                <strong class="text-ink-900" x-text="webinar ? '1 credit = {{ $data['viewersPerCredit'] }} viewers for 1 hour' : '1 credit = 1 person for 1 hour'">1 credit = 1 person for 1 hour</strong> while more than {{ $data['freePeople'] }} people are in<span x-show="webinar" x-cloak>, and the people on the stage are free</span>.
                We count by the second and only charge for real use, so people who leave early cost less.
            </p>
        </div>

        <div class="relative bg-ink-950 p-6 text-white sm:p-9" aria-live="polite">
            <div aria-hidden="true" class="absolute -top-16 -right-16 size-56 rounded-full bg-brand-600/40 blur-3xl"></div>
            <div class="relative">
                <div x-show="!needsCredits">
                    <p class="text-xs font-bold tracking-wide text-ink-400 uppercase">Credits needed</p>
                    <p class="mt-2 text-4xl font-extrabold tracking-tight">Free with {{ $starterName }}</p>
                    <p class="mt-3 text-sm leading-6 text-ink-300">Rooms of up to {{ $data['freePeople'] }} people never use credits. They're included in {{ $starterName }}, as many meetings as you like.</p>
                </div>
                <div x-show="needsCredits" x-cloak>
                    <p class="text-xs font-bold tracking-wide text-ink-400 uppercase">Credits needed</p>
                    <p class="mt-2 text-5xl font-extrabold tracking-tight tabular-nums" x-text="credits.toLocaleString('en-PH')"></p>
                    <p class="mt-1 text-sm text-ink-300"><span x-text="people"></span> <span x-text="webinar ? 'viewers' : 'people'"></span> × <span x-text="hours"></span> <span x-text="hours === 1 ? 'hour' : 'hours'"></span></p>

                    <dl class="mt-6 space-y-3 border-t border-white/10 pt-6 text-sm">
                        <div class="flex justify-between gap-4">
                            <dt class="text-ink-400">Price per credit</dt>
                            <dd class="font-semibold tabular-nums" x-text="peso(unitPrice)"></dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-ink-400">Total</dt>
                            <dd class="text-2xl font-extrabold tabular-nums" x-text="peso(total)"></dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-ink-400">Per person</dt>
                            <dd class="font-semibold tabular-nums" x-text="'about ' + peso(Math.round(perPerson * 100) / 100)"></dd>
                        </div>
                    </dl>
                    <p class="mt-4 text-xs leading-5 text-ink-400" x-show="credits < p.min">The smallest purchase is <span x-text="label(p.min)"></span> (<span x-text="peso(p.min * unit(p.min))"></span>). What you don't use stays for next time.</p>
                    <p class="mt-4 text-xs leading-5 text-ink-400" x-show="credits >= p.min && nextTier" x-text="nextTier ? 'Buy ' + nextTier.from.toLocaleString('en-PH') + ' or more and each credit costs ' + peso(nextTier.price) + '.' : ''"></p>
                </div>
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
