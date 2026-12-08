{{-- A booking page (/book/{slug}, PublicBookingController@show), in the host's brand. The visitor's browser asks for
     the free times of the month shown (book.slots: UTC ms, worked out in the host's time zone) and shows them in the
     visitor's own time zone, which they can change; then the form. The host gets the booking in their time. --}}
@php
    $hasErrors = $errors->any();
    $startError = $errors->first('start');
@endphp
<x-layouts.guest-page :title="'Book ' . $page->title" :brand="$brand" width="max-w-5xl" :description="'Book a ' . $lengthLabel . ' ' . $page->title . ' with ' . $hostName . '.'">
    <div class="card overflow-hidden p-0"
        x-data="booker(@js([
            'slotsUrl' => route('book.slots', $page->slug),
            'hostTz' => $page->zone(),
            'hostName' => $hostName,
            'zones' => $zones,
            'maxDaysAhead' => $page->maxDaysAhead,
            'oldStart' => old('start') ? (int) old('start') : null,
            'oldTz' => old('tz'),
            'showForm' => $hasErrors && ! $startError && old('start'),
        ]))">
        <div class="h-1.5 bg-(--brand)"></div>
        <div class="grid lg:grid-cols-[320px_minmax(0,1fr)]">
            {{-- About the meeting, and the visitor's time zone --}}
            <aside class="border-b border-ink-100 p-6 lg:border-r lg:border-b-0 sm:p-7">
                <p class="text-sm font-semibold text-ink-500">{{ $hostName }}</p>
                <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-ink-900">{{ $page->title }}</h1>
                <p class="mt-3 flex items-center gap-2 text-sm text-ink-700"><x-lucide-clock class="size-4 text-ink-400" /> {{ $lengthLabel }}</p>
                <p class="mt-1.5 flex items-center gap-2 text-sm text-ink-700"><x-lucide-video class="size-4 text-ink-400" /> Online meeting, link by e-mail</p>
                @if ($page->description)
                    <p class="mt-4 text-sm whitespace-pre-line text-ink-700">{{ $page->description }}</p>
                @endif

                <div class="mt-6">
                    <label for="bk-tz" class="field-label">Times are shown in</label>
                    <select id="bk-tz" class="field" x-model="tz">
                        <template x-for="zone in zones" :key="zone"><option :value="zone" x-text="zoneLabel(zone)" :selected="zone === tz"></option></template>
                    </select>
                    <p class="field-hint">We picked your device’s time zone. {{ $hostName }} gets the booking in theirs.</p>
                </div>

                <template x-if="start">
                    <div class="mt-6 rounded-2xl bg-(--brand)/10 p-4 text-sm ring-1 ring-(--brand)/20">
                        <p class="font-bold text-ink-900" x-text="longLabel(start)"></p>
                        <p class="mt-1 text-ink-600" x-show="tz !== cfg.hostTz">That’s <strong x-text="hostLabel(start)"></strong> for {{ $hostName }}.</p>
                    </div>
                </template>
            </aside>

            <section class="p-6 sm:p-7">
                {{-- 1. Pick a day and a time --}}
                <div x-show="step === 'pick'">
                    @if ($startError)
                        <p class="mb-4 rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-800 ring-1 ring-red-200" role="alert">{{ $startError }}</p>
                    @endif
                    <div class="grid gap-6 md:grid-cols-[minmax(0,1fr)_200px]">
                        <div>
                            <div class="flex items-center justify-between">
                                <h2 class="text-base font-bold text-ink-900" x-text="monthLabel"></h2>
                                <div class="flex gap-1">
                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="shift(-1)" :disabled="!canPrev" aria-label="Previous month"><x-lucide-chevron-left class="size-4" /></button>
                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="shift(1)" :disabled="!canNext" aria-label="Next month"><x-lucide-chevron-right class="size-4" /></button>
                                </div>
                            </div>
                            <div class="mt-3 grid grid-cols-7 gap-1 text-center text-xs font-semibold text-ink-500">
                                <span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span>
                            </div>
                            <div class="mt-1 grid grid-cols-7 gap-1" :class="loading && 'opacity-50'">
                                <template x-for="(cell, i) in cells" :key="i">
                                    <div class="aspect-square">
                                        <template x-if="cell">
                                            <button type="button" class="grid size-full place-items-center rounded-xl text-sm font-semibold transition"
                                                :disabled="!byDay[cell.date]"
                                                :class="day === cell.date ? 'bg-(--brand) text-(--brand-ink) shadow-lift' : (byDay[cell.date] ? 'bg-(--brand)/10 text-ink-900 hover:bg-(--brand)/20' : 'text-ink-300')"
                                                :aria-label="dayLabel(cell.date)" :aria-pressed="day === cell.date"
                                                x-on:click="day = cell.date" x-text="cell.n"></button>
                                        </template>
                                    </div>
                                </template>
                            </div>
                            <p class="mt-3 text-sm text-ink-500" x-show="!loading && !hasAny" x-cloak>No free times this month. Try the next one.</p>
                            <p class="mt-3 text-sm text-red-700" x-show="error" x-text="error" x-cloak></p>
                        </div>
                        <div>
                            <p class="text-sm font-bold text-ink-900" x-text="day ? dayLabel(day) : 'Pick a day'"></p>
                            <div class="mt-3 grid max-h-96 grid-cols-2 gap-2 overflow-y-auto pr-1 md:grid-cols-1">
                                <template x-for="ms in (byDay[day] || [])" :key="ms">
                                    <button type="button" class="btn btn-light w-full justify-center ring-(--brand)/30 hover:ring-(--brand)" x-on:click="choose(ms)" x-text="timeLabel(ms)"></button>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- 2. Who's booking --}}
                <form method="POST" action="{{ route('book.store', $page->slug) }}" class="space-y-4" novalidate x-show="step === 'form'" x-cloak>
                    @csrf
                    <input type="hidden" name="start" :value="start">
                    <input type="hidden" name="tz" :value="tz">
                    <div class="absolute -left-[9999px]" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                    <button type="button" class="btn btn-ghost btn-sm -ml-2" x-on:click="step = 'pick'"><x-lucide-arrow-left class="size-4" /> Pick another time</button>
                    <h2 class="text-lg font-bold text-ink-900">Your details</h2>

                    @if ($hasErrors && ! $startError)
                        <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">Please check the form below.</div>
                    @endif

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="bk-name" class="field-label">Your name <span class="text-red-600">*</span></label>
                            <input id="bk-name" name="name" class="field" maxlength="80" required autocomplete="name" value="{{ old('name') }}">
                            @error('name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="bk-email" class="field-label">E-mail <span class="text-red-600">*</span></label>
                            <input id="bk-email" name="email" type="email" class="field" maxlength="190" required autocomplete="email" value="{{ old('email') }}">
                            @error('email')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    @if ($form['phone'] !== 'off')
                        <div>
                            <label for="bk-phone" class="field-label">Mobile number @if ($form['phone'] === 'required')<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                            <input id="bk-phone" name="phone" class="field" maxlength="40" inputmode="tel" autocomplete="tel" value="{{ old('phone') }}" @required($form['phone'] === 'required')>
                            @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    @endif

                    @foreach ($form['fields'] as $field)
                        @php
                            $key = 'answers.' . $field['id'];
                            $value = old($key);
                        @endphp
                        <div>
                            @if ($field['type'] === 'checkbox')
                                <label class="flex items-start gap-3 text-sm text-ink-800">
                                    <input type="checkbox" name="answers[{{ $field['id'] }}]" value="1" class="checkbox mt-0.5" @checked($value)>
                                    <span>{{ $field['label'] }} @if ($field['required'])<span class="text-red-600">*</span>@endif</span>
                                </label>
                            @else
                                <label for="bk-{{ $field['id'] }}" class="field-label">{{ $field['label'] }} @if ($field['required'])<span class="text-red-600">*</span>@else<span class="font-normal text-ink-500">(optional)</span>@endif</label>
                                @if ($field['type'] === 'textarea')
                                    <textarea id="bk-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" rows="3" class="field" maxlength="2000">{{ $value }}</textarea>
                                @elseif ($field['type'] === 'select')
                                    <select id="bk-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" class="field">
                                        <option value="">Choose…</option>
                                        @foreach ($field['options'] as $option)
                                            <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input id="bk-{{ $field['id'] }}" name="answers[{{ $field['id'] }}]" class="field" maxlength="300" value="{{ $value }}">
                                @endif
                            @endif
                            @error($key)<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    @endforeach

                    <div>
                        <label for="bk-notes" class="field-label">Anything to share before the meeting? <span class="font-normal text-ink-500">(optional)</span></label>
                        <textarea id="bk-notes" name="notes" rows="3" class="field" maxlength="2000">{{ old('notes') }}</textarea>
                        @error('notes')<p class="field-error">{{ $message }}</p>@enderror
                    </div>

                    <button type="submit" class="btn btn-lg w-full bg-(--brand) text-(--brand-ink) shadow-lift hover:opacity-90"><x-lucide-calendar-check class="size-5" /> Confirm booking</button>
                    <p class="text-center text-xs text-ink-500">You’ll get an e-mail with your meeting link{{ $page->reminderOffsets() ? ' and reminders' : '' }}.</p>
                </form>
            </section>
        </div>
    </div>

    <x-slot:scripts>
        <script>
            window.booker = function (cfg) {
                const DAY = 864e5;
                const pad = (n) => String(n).padStart(2, '0');
                return {
                    cfg,
                    tz: cfg.oldTz || Intl.DateTimeFormat().resolvedOptions().timeZone || cfg.hostTz,
                    zones: [],
                    year: 0,
                    month: 0,
                    slots: [],
                    loading: false,
                    error: '',
                    day: null,
                    start: cfg.oldStart,
                    step: 'pick',
                    init() {
                        this.zones = Array.from(new Set([this.tz, ...cfg.zones]));
                        const base = this.ymd(this.start || Date.now()).split('-').map(Number);
                        this.year = base[0];
                        this.month = base[1] - 1;
                        this.load().then(() => {
                            if (this.start) {
                                this.day = this.ymd(this.start);
                                if (cfg.showForm) this.step = 'form';
                            } else {
                                this.firstDay();
                            }
                        });
                        this.$watch('tz', () => {
                            if (this.start) this.day = this.ymd(this.start);
                            else this.firstDay();
                        });
                    },
                    ymd(ms, zone) {
                        const parts = {};
                        new Intl.DateTimeFormat('en-CA', { timeZone: zone || this.tz, year: 'numeric', month: '2-digit', day: '2-digit' })
                            .formatToParts(new Date(ms)).forEach((p) => (parts[p.type] = p.value));
                        return parts.year + '-' + parts.month + '-' + parts.day;
                    },
                    get byDay() {
                        const out = {};
                        for (const ms of this.slots) {
                            const d = this.ymd(ms);
                            (out[d] = out[d] || []).push(ms);
                        }
                        return out;
                    },
                    get hasAny() {
                        const prefix = this.year + '-' + pad(this.month + 1) + '-';
                        return Object.keys(this.byDay).some((d) => d.startsWith(prefix));
                    },
                    get cells() {
                        const first = new Date(Date.UTC(this.year, this.month, 1));
                        const lead = (first.getUTCDay() + 6) % 7;
                        const days = new Date(Date.UTC(this.year, this.month + 1, 0)).getUTCDate();
                        const out = Array(lead).fill(null);
                        for (let n = 1; n <= days; n++) out.push({ n, date: this.year + '-' + pad(this.month + 1) + '-' + pad(n) });
                        return out;
                    },
                    get monthLabel() {
                        return new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(Date.UTC(this.year, this.month, 1));
                    },
                    get canPrev() {
                        const now = this.ymd(Date.now()).split('-').map(Number);
                        return this.year * 12 + this.month > now[0] * 12 + now[1] - 1;
                    },
                    get canNext() {
                        const last = this.ymd(Date.now() + (cfg.maxDaysAhead + 1) * DAY).split('-').map(Number);
                        return this.year * 12 + this.month < last[0] * 12 + last[1] - 1;
                    },
                    shift(by) {
                        const m = this.year * 12 + this.month + by;
                        this.year = Math.floor(m / 12);
                        this.month = m % 12;
                        this.day = null;
                        this.load().then(() => this.firstDay());
                    },
                    async load() {
                        this.loading = true;
                        this.error = '';
                        const from = new Date(Date.UTC(this.year, this.month, 1) - 2 * DAY).toISOString().slice(0, 10);
                        const to = new Date(Date.UTC(this.year, this.month + 1, 0) + 2 * DAY).toISOString().slice(0, 10);
                        try {
                            const res = await fetch(cfg.slotsUrl + '?from=' + from + '&to=' + to, { headers: { Accept: 'application/json' } });
                            const data = await res.json();
                            if (!res.ok) throw new Error(data.message || 'Could not load the free times.');
                            this.slots = data.slots || [];
                        } catch (e) {
                            this.error = e.message || 'Could not load the free times. Check your connection and try again.';
                        } finally {
                            this.loading = false;
                        }
                    },
                    firstDay() {
                        const prefix = this.year + '-' + pad(this.month + 1) + '-';
                        this.day = Object.keys(this.byDay).sort().find((d) => d.startsWith(prefix)) || null;
                    },
                    choose(ms) {
                        this.start = ms;
                        this.step = 'form';
                        this.$nextTick(() => document.getElementById('bk-name')?.focus());
                    },
                    timeLabel(ms) {
                        return new Intl.DateTimeFormat(undefined, { timeZone: this.tz, hour: 'numeric', minute: '2-digit' }).format(ms);
                    },
                    dayLabel(date) {
                        const [y, m, d] = date.split('-').map(Number);
                        return new Intl.DateTimeFormat(undefined, { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' }).format(Date.UTC(y, m - 1, d));
                    },
                    longLabel(ms) {
                        return new Intl.DateTimeFormat(undefined, { timeZone: this.tz, weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }).format(ms);
                    },
                    hostLabel(ms) {
                        return new Intl.DateTimeFormat(undefined, { timeZone: cfg.hostTz, weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(ms)
                            + (cfg.hostTz === 'Asia/Manila' ? ' Philippine time' : ' (' + cfg.hostTz.replace(/_/g, ' ') + ')');
                    },
                    zoneLabel(zone) {
                        let offset = '';
                        try {
                            offset = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'shortOffset' }).formatToParts(new Date()).find((p) => p.type === 'timeZoneName').value;
                        } catch (e) { /* older browsers */ }
                        const city = zone === 'Asia/Manila' ? 'Philippines (Manila)' : zone.split('/').pop().replace(/_/g, ' ');
                        return city + (offset ? ' (' + offset + ')' : '');
                    },
                };
            };
        </script>
    </x-slot:scripts>
</x-layouts.guest-page>
