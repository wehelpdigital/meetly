{{-- Meetings (/meetings, MeetingsController@index): the owner's meeting links, upcoming and recent, the credit
     balance, and the "Schedule a meeting" form (one modal for new and edit; a failed save reopens it with the errors).
     The form picks a mode (Meeting / Webinar / Talk) and, for a webinar on a paid plan, "Let more than 10 people
     in (uses credits)": the size and planned length sliders with a live estimate (1 credit per 10 viewers an hour,
     up to 200); saving needs the balance to cover it (the estimate gate), otherwise it offers "Buy N more credits"
     (Billing, prefilled). A meeting holds 10 people and points to a webinar for more; while LiveKit is switched on
     ($credits['bigMeetings']) it gets the same sliders: 1 credit per person an hour, up to 100. --}}
@php
    use App\Support\Credits;
    use App\Support\Plans;
    $manila = now('Asia/Manila');
    $next = $manila->copy()->addMinutes(30 - ($manila->minute % 30))->second(0);
    $freePeople = $credits['pricing']['freePeople'];
    $blank = [
        'id' => null,
        'title' => '',
        'description' => '',
        'date' => $next->format('Y-m-d'),
        'time' => $next->format('H:i'),
        'duration' => '60',
        'mode' => 'meeting',
        'useCredits' => false,
        'maxPeople' => 30,
        'length' => 60,
        'autoStage' => false,
        'passcode' => '',
        'lobby' => false,
        'muteOnEntry' => false,
        'guestsScreen' => true,
        'action' => route('meetings.store'),
    ];
    // A save that failed comes back here with its input: the form opens again, as it was.
    $failed = session('form');
    $reopen = null;
    if ($failed) {
        $editId = str_starts_with($failed, 'edit-') ? (int) substr($failed, 5) : null;
        $useCreditsOld = (bool) old('useCredits');
        $reopen = [
            'id' => $editId,
            'title' => (string) old('title', ''),
            'description' => (string) old('description', ''),
            'date' => (string) old('date', ''),
            'time' => (string) old('time', ''),
            'duration' => (string) old('duration', '60'),
            'mode' => in_array(old('mode'), ['meeting', 'webinar', 'talk'], true) ? old('mode') : 'meeting',
            'useCredits' => $useCreditsOld,
            'maxPeople' => (int) old('maxPeople', 30) ?: 30,
            'length' => $useCreditsOld ? ((int) old('duration', 60) ?: 60) : 60,
            'autoStage' => (bool) old('autoStage'),
            'passcode' => (string) old('passcode', ''),
            'lobby' => (bool) old('lobby'),
            'muteOnEntry' => (bool) old('muteOnEntry'),
            'guestsScreen' => (bool) old('guestsScreen'),
            'action' => $editId ? route('meetings.update', $editId) : route('meetings.store'),
        ];
    }
    $openOnLoad = $reopen ? 'reopen' : (request()->boolean('schedule') && ! $suspended ? 'new' : null);
    $durations = [15 => '15 minutes', 30 => '30 minutes', 45 => '45 minutes', 60 => '1 hour', 90 => '1½ hours', 120 => '2 hours', 180 => '3 hours', 240 => '4 hours', 360 => '6 hours', 480 => '8 hours', 720 => '12 hours'];
    $created = session('created') ? collect($upcoming)->concat($recent)->firstWhere('code', session('created')) : null;
@endphp
<x-layouts.app title="Meetings" heading="Meetings" subheading="Your meeting links. Each one works again and again — send it once, use it every week.">
    <x-slot:actions>
        <button type="button" class="btn btn-light" x-on:click="$dispatch('meeting-form', 'new')" @disabled($suspended)><x-lucide-calendar-plus class="size-4" /> Schedule a meeting</button>
        <form method="POST" action="{{ route('meetings.instant') }}">
            @csrf
            <button type="submit" class="btn btn-primary" @disabled($suspended)><x-lucide-video class="size-4" /> New meeting</button>
        </form>
    </x-slot:actions>

    <div x-data="{
            blank: @js($blank),
            form: @js($reopen ?? $blank),
            offer: @js(['available' => $credits['available'], 'availableWebinar' => $credits['availableWebinar'], 'webinars' => $credits['webinars'], 'balance' => $credits['balance'], 'pricing' => $credits['pricing'], 'buyUrl' => $credits['buyUrl']]),
            creditsTouched: false,
            show(which) {
                if (which === 'new') this.form = JSON.parse(JSON.stringify(this.blank));
                else if (which && typeof which === 'object') this.form = JSON.parse(JSON.stringify(which));
                this.dated = !!(this.form.date || this.form.time) || which === 'new';
                this.creditsTouched = !!this.form.id;
                this.$dispatch('open-modal', 'meeting-form');
            },
            dated: true,
            pickMode(mode) {
                const could = this.canGrow;
                this.form.mode = mode;
                // webinars let more people in by default (credits), meetings don't, until the host chooses where they can
                if (this.canGrow && (!this.creditsTouched || !could)) this.form.useCredits = mode === 'webinar';
                if (!this.canGrow) this.form.useCredits = false;
                this.form.maxPeople = Math.min(this.form.maxPeople, this.largest);
            },
            get webinar() { return this.form.mode === 'webinar'; },
            get canGrow() { return this.webinar ? this.offer.availableWebinar : this.offer.available; },
            get largest() { return this.webinar ? this.offer.pricing.maxWebinarPeople : this.offer.pricing.maxPeople; },
            peso(n) { return '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 2 }); },
            unit(n) { let price = this.offer.pricing.price; for (const t of this.offer.pricing.tiers) { if (n >= t.from) price = t.price; } return price; },
            label(n) { const v = Math.round(Number(n) * 10) / 10; return v.toLocaleString('en-PH', { maximumFractionDigits: 1 }) + (v === 1 ? ' credit' : ' credits'); },
            hours(min) { return min % 60 === 0 ? (min / 60) + (min === 60 ? ' hour' : ' hours') : (min < 60 ? min + ' minutes' : (min / 60).toLocaleString('en-PH', { maximumFractionDigits: 1 }) + ' hours'); },
            get estimate() { return this.form.useCredits && this.form.maxPeople > this.offer.pricing.freePeople ? Math.ceil(this.form.maxPeople * this.form.length / 60 / (this.webinar ? this.offer.pricing.viewersPerCredit : 1)) : 0; },
            get estimatePrice() { return Math.round(this.estimate * this.unit(this.estimate) * 100) / 100; },
            get short() { return this.estimate > this.offer.balance; },
            get toBuy() { return Math.min(this.offer.pricing.max, Math.max(this.offer.pricing.min, Math.ceil(this.estimate - this.offer.balance))); },
            get buyLink() { return this.offer.buyUrl + '?credits=' + this.toBuy + '#credits'; },
        }"
        x-init="dated = !!(form.date || form.time); @if ($openOnLoad) $nextTick(() => show(@js($openOnLoad === 'new' ? 'new' : 'keep'))); @endif"
        x-on:meeting-form.window="show($event.detail)">

        {{-- Just made: the link, ready to send --}}
        @if ($created)
            <div class="mb-6 flex flex-col gap-4 rounded-2xl bg-gradient-to-br from-brand-600 to-brand-800 p-5 text-white shadow-glow sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <p class="text-sm font-bold text-white/80">Your meeting is ready</p>
                    <p class="mt-1 truncate text-lg font-extrabold">{{ $created['title'] }}</p>
                    <p class="mt-1 truncate font-mono text-sm text-white/85">{{ $created['joinUrl'] }}</p>
                </div>
                <div class="flex shrink-0 gap-2">
                    <button type="button" class="btn btn-white" x-on:click="Meetly.copy(@js($created['joinUrl']), 'Invite link copied')"><x-lucide-copy class="size-4" /> Copy link</button>
                    <a href="{{ route('room', $created['code']) }}" class="btn bg-white/15 text-white ring-1 ring-white/30 hover:bg-white/25">Start <x-lucide-arrow-right class="size-4" /></a>
                </div>
            </div>
        @endif

        {{-- Webinars and rooms over 10 people: the credit balance, or what unlocks them --}}
        <div class="mb-6 flex flex-col gap-3 rounded-2xl p-4 text-sm ring-1 sm:flex-row sm:items-center sm:justify-between {{ $credits['webinars'] ? 'bg-brand-50 text-brand-900 ring-brand-100' : 'bg-amber-50 text-amber-900 ring-amber-200' }}" data-credits-banner>
            <p class="flex items-start gap-3">
                <x-lucide-users-round class="mt-0.5 size-5 shrink-0" />
                <span>
                    @if (! $credits['webinars'])
                        <strong>Webinars, for up to {{ $credits['pricing']['maxWebinarPeople'] }} people,</strong> come with {{ $credits['starterName'] }}. Up to {{ $freePeople }} people are always free; bigger ones use credits only for the time they really run.
                    @elseif ($credits['availableWebinar'])
                        <strong>Credits: {{ $credits['balanceLabel'] }}.</strong> Rooms of up to {{ $freePeople }} people are free. For more, make it a webinar of up to {{ $credits['pricing']['maxWebinarPeople'] }}: 1 credit per {{ $credits['pricing']['viewersPerCredit'] }} viewers per hour, only while more than {{ $freePeople }} people are in.@if ($credits['available']) Bigger meetings use 1 credit per person per hour.@endif
                    @else
                        <strong>Credits: {{ $credits['balanceLabel'] }}.</strong> {{ $credits['reason'] }}
                    @endif
                </span>
            </p>
            @if (! $credits['webinars'])
                <a href="{{ $credits['upgradeUrl'] }}" class="btn btn-primary btn-sm shrink-0"><x-lucide-rocket class="size-3.5" /> Upgrade to {{ $credits['starterName'] }}</a>
            @elseif ($credits['availableWebinar'])
                <a href="{{ $credits['buyUrl'] }}#credits" class="btn btn-light btn-sm shrink-0"><x-lucide-plus class="size-3.5" /> Buy credits</a>
            @endif
        </div>

        <div class="grid gap-8 xl:grid-cols-5">
            {{-- Upcoming --}}
            <section class="xl:col-span-3" aria-labelledby="upcoming-h">
                <div class="mb-3 flex items-center justify-between">
                    <h2 id="upcoming-h" class="text-base font-bold text-ink-900">Upcoming</h2>
                    <span class="text-xs font-semibold text-ink-500">Philippine time</span>
                </div>
                <x-ui.card padding="p-0">
                    @forelse ($upcoming as $room)
                        <div class="flex flex-col gap-3 border-b border-ink-100 px-4 py-4 last:border-0 sm:flex-row sm:items-center sm:gap-4 sm:px-5" data-room="{{ $room['code'] }}">
                            <div class="flex min-w-0 flex-1 items-center gap-4">
                                <div class="grid w-14 shrink-0 place-items-center rounded-2xl bg-ink-50 py-2 text-center ring-1 ring-ink-100">
                                    <span class="text-[11px] font-bold tracking-wide text-accent-600 uppercase">{{ $room['monthLabel'] }}</span>
                                    <span class="text-xl leading-none font-extrabold text-ink-900">{{ $room['dayNumber'] }}</span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-semibold text-ink-900">{{ $room['title'] }}</p>
                                    <p class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-600">
                                        <span class="inline-flex items-center gap-1"><x-lucide-clock class="size-3.5" /> {{ $room['whenLabel'] }}</span>
                                    </p>
                                    <p class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                        @include('meet.partials.room-badges', ['room' => $room])
                                    </p>
                                </div>
                            </div>
                            @include('meet.partials.room-actions', ['room' => $room])
                        </div>
                    @empty
                        <div class="px-6 py-10 text-center">
                            <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600"><x-lucide-calendar class="size-7" /></div>
                            <p class="mt-3 font-semibold text-ink-900">Nothing scheduled</p>
                            <p class="mx-auto mt-1 max-w-sm text-sm text-ink-600">Schedule a meeting to get its link now — send it ahead, and start it from here when it's time.</p>
                            <button type="button" class="btn btn-light btn-sm mt-4" x-on:click="show('new')" @disabled($suspended)><x-lucide-calendar-plus class="size-3.5" /> Schedule a meeting</button>
                        </div>
                    @endforelse
                </x-ui.card>
            </section>

            {{-- Recent --}}
            <section class="xl:col-span-2" aria-labelledby="recent-h">
                <h2 id="recent-h" class="mb-3 text-base font-bold text-ink-900">Recent</h2>
                @if ($recent->isEmpty())
                    <x-ui.card class="text-center">
                        <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-accent-50 text-accent-600"><x-lucide-video class="size-7" /></div>
                        <p class="mt-3 font-semibold text-ink-900">No meetings yet</p>
                        <p class="mt-1 text-sm text-ink-600">Press <strong>New meeting</strong> to start one right now and invite people with its link.</p>
                    </x-ui.card>
                @else
                    <div class="space-y-3">
                        @foreach ($recent as $room)
                            <div class="card p-4" data-room="{{ $room['code'] }}">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="flex items-center gap-2 truncate font-semibold text-ink-900">
                                            @if ($room['live'] > 0)<span class="live-dot shrink-0"></span>@endif
                                            <span class="truncate">{{ $room['title'] }}</span>
                                        </p>
                                        <p class="mt-0.5 text-xs text-ink-500">{{ $room['whenLabel'] ?? $room['lastLabel'] }}</p>
                                    </div>
                                    <span class="shrink-0 font-mono text-xs text-ink-400">{{ $room['prettyCode'] }}</span>
                                </div>
                                <p class="mt-2 flex flex-wrap items-center gap-1.5">
                                    @include('meet.partials.room-badges', ['room' => $room])
                                </p>
                                <div class="mt-3 border-t border-ink-100 pt-3">
                                    @include('meet.partials.room-actions', ['room' => $room])
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        <p class="mt-8 text-center text-sm text-ink-500">
            On {{ $plan['name'] }}: up to {{ $standardMax }} people, meetings up to {{ Plans::minutesLabel((int) $plan['maxMeetingMinutes']) }}.
            @if ($credits['webinars'])
                Webinars of more than {{ $freePeople }} people use credits and can run up to {{ Plans::minutesLabel((int) $credits['pricing']['maxSessionMinutes']) }}.
            @else
                <a href="{{ $credits['upgradeUrl'] }}" class="font-semibold text-brand-700 hover:underline">Upgrade</a>
            @endif
        </p>

        {{-- Schedule / edit --}}
        <x-ui.modal name="meeting-form" max-width="max-w-xl">
            <div class="mb-4 flex items-start justify-between gap-4">
                <h2 class="text-lg font-bold text-ink-900" x-text="form.id ? 'Edit meeting' : 'Schedule a meeting'">Schedule a meeting</h2>
                <button type="button" class="-m-1.5 rounded-lg p-1.5 text-ink-500 hover:bg-ink-100 hover:text-ink-900" x-on:click="$dispatch('close-modal', 'meeting-form')" aria-label="Close"><x-lucide-x class="size-5" /></button>
            </div>
            <form method="POST" :action="form.action" action="{{ route('meetings.store') }}" class="space-y-4" novalidate>
                @csrf
                <template x-if="form.id"><input type="hidden" name="_method" value="PUT"></template>

                @if ($failed && $errors->any())
                    <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
                        <p class="font-semibold">Please check the form:</p>
                        <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                    </div>
                @endif

                <div>
                    <label for="mf-title" class="field-label">Meeting name</label>
                    <input id="mf-title" name="title" class="field" maxlength="150" required x-model="form.title" placeholder="e.g. Weekly team check-in">
                </div>
                <div>
                    <label for="mf-desc" class="field-label">Agenda <span class="font-normal text-ink-500">(optional, shown before people join)</span></label>
                    <textarea id="mf-desc" name="description" rows="2" class="field" maxlength="2000" x-model="form.description"></textarea>
                </div>

                <p class="flex items-start gap-2 rounded-xl bg-brand-50 p-3 text-sm text-brand-900 ring-1 ring-brand-100" x-show="form.booked" x-cloak>
                    <x-lucide-calendar-check class="mt-0.5 size-4 shrink-0" /> Booked from your booking page, so its time stays as booked. To move it, cancel it (delete) and ask them to book again.
                </p>
                <div x-show="!form.booked">
                    <label class="flex items-center gap-2 text-sm font-semibold text-ink-800">
                        <input type="checkbox" class="checkbox" x-model="dated"> Set a date and time
                    </label>
                    <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-3" x-show="dated" x-cloak>
                        <div>
                            <label for="mf-date" class="field-label text-xs">Date</label>
                            <input id="mf-date" type="date" name="date" class="field" min="{{ $manila->format('Y-m-d') }}" x-model="form.date" :disabled="!dated">
                        </div>
                        <div>
                            <label for="mf-time" class="field-label text-xs">Time (PH)</label>
                            <input id="mf-time" type="time" name="time" class="field" step="300" x-model="form.time" :disabled="!dated">
                        </div>
                        <div class="col-span-2 sm:col-span-1" x-show="!form.useCredits">
                            <label for="mf-duration" class="field-label text-xs">Duration</label>
                            <select id="mf-duration" name="duration" class="field" x-model="form.duration" :disabled="!dated || form.useCredits">
                                @foreach ($durations as $minutes => $label)
                                    <option value="{{ $minutes }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <p class="field-hint">Times are Philippine time (Asia/Manila). Without a date the link is ready whenever you are.</p>
                </div>

                <fieldset>
                    <legend class="field-label">What kind of room</legend>
                    <input type="hidden" name="mode" :value="form.mode">
                    <div class="grid gap-2 sm:grid-cols-3" role="radiogroup">
                        @foreach (['meeting' => ['Meeting', 'Everyone talks and shows their camera.'], 'webinar' => ['Webinar', 'Up to ' . $credits['pricing']['maxWebinarPeople'] . ' people watch, chat and raise hands; ' . \App\Services\Meet\WebinarStage::SEATS . ' at a time are on the stage.'], 'talk' => ['Talk', 'A podcast or interview, recorded.']] as $modeKey => [$modeName, $modeHint])
                            <button type="button" role="radio" :aria-checked="form.mode === '{{ $modeKey }}'" data-mode="{{ $modeKey }}"
                                class="flex flex-col items-start gap-0.5 rounded-2xl p-3 text-left ring-1 transition"
                                :class="form.mode === '{{ $modeKey }}' ? 'bg-brand-50 ring-2 ring-brand-500' : 'ring-ink-200 hover:ring-ink-300'"
                                @if ($modeKey === 'webinar' && ! $credits['webinars']) disabled aria-disabled="true" @endif
                                x-on:click="pickMode('{{ $modeKey }}')">
                                <span class="flex items-center gap-1.5 text-sm font-bold text-ink-900">{{ $modeName }} @if ($modeKey === 'webinar' && ! $credits['webinars'])<x-ui.badge color="accent">{{ $credits['starterName'] }}</x-ui.badge>@endif</span>
                                <span class="text-xs text-ink-600">{{ $modeHint }}</span>
                            </button>
                        @endforeach
                    </div>
                    @if (! $credits['webinars'])
                        <p class="field-hint">Webinars come with {{ $credits['starterName'] }}. <a href="{{ $credits['upgradeUrl'] }}" class="font-semibold text-brand-700 hover:underline">Upgrade</a></p>
                    @endif
                    @error('mode')<p class="field-error">{{ $message }}</p>@enderror
                    <label class="mt-3 flex items-start gap-3" x-show="form.mode === 'webinar'" x-cloak>
                        <input type="checkbox" name="autoStage" value="1" class="checkbox mt-0.5" x-model="form.autoStage">
                        <span class="text-sm"><span class="font-semibold text-ink-900">Let raised hands up by themselves</span><span class="block text-ink-600">Whoever raises a hand gets the next free seat on the stage, in order. Off: you let each one up. You can change this in the room.</span></span>
                    </label>
                </fieldset>

                {{-- A meeting holds 10: for more, a webinar --}}
                @if (! $credits['bigMeetings'])
                    <div class="flex items-start gap-3 rounded-2xl bg-ink-50 p-4 text-sm ring-1 ring-ink-100" x-show="!webinar" data-more-people>
                        <x-lucide-users-round class="mt-0.5 size-5 shrink-0 text-ink-400" />
                        <p class="text-ink-600">
                            <span class="font-semibold text-ink-900">More than {{ $freePeople }} people?</span> Make it a webinar: up to {{ $credits['pricing']['maxWebinarPeople'] }} people can join, and {{ \App\Services\Meet\WebinarStage::SEATS }} at a time can talk.
                            @if ($credits['webinars'])
                                <button type="button" class="font-semibold text-brand-700 hover:underline" x-on:click="pickMode('webinar')">Switch to a webinar</button>
                            @else
                                It comes with {{ $credits['starterName'] }}. <a href="{{ $credits['upgradeUrl'] }}" class="font-semibold text-brand-700 hover:underline">Upgrade</a>
                            @endif
                        </p>
                    </div>
                @endif

                {{-- More than 10 people: credits, size, planned length, the live estimate and the gate --}}
                <div class="rounded-2xl p-4 ring-1" :class="canGrow ? 'ring-ink-200' : 'bg-ink-50 ring-ink-100'" @if (! $credits['bigMeetings']) x-show="webinar" x-cloak @endif data-credits-form>
                    <label class="flex items-start gap-3">
                        <input type="checkbox" name="useCredits" value="1" class="checkbox mt-0.5" x-model="form.useCredits" x-on:change="creditsTouched = true" :disabled="!canGrow" @disabled(! $credits['available'] && ! $credits['availableWebinar'])>
                        <span class="text-sm">
                            <span class="flex items-center gap-1.5 font-semibold text-ink-900">Let more than {{ $freePeople }} people in <span class="font-normal text-ink-500">(uses credits)</span>
                                @if (! $credits['webinars'])<x-ui.badge color="accent">{{ $credits['starterName'] }}</x-ui.badge>@endif
                            </span>
                            <span class="block text-ink-600">Up to {{ $freePeople }} people it stays free. Past that, <span x-text="webinar ? 'every ' + offer.pricing.viewersPerCredit + ' viewers use 1 credit an hour' : 'every person uses 1 credit an hour'">every person uses 1 credit an hour</span>, counted by the second.</span>
                        </span>
                    </label>
                    @if (! $credits['available'] && $credits['reason'])
                        <p class="field-hint mt-2" @if ($credits['availableWebinar']) x-show="!webinar" @endif>{{ $credits['reason'] }}
                            @if (! $credits['webinars'])<a href="{{ $credits['upgradeUrl'] }}" class="font-semibold text-brand-700 hover:underline">Upgrade</a>@endif
                        </p>
                    @endif

                    <template x-if="form.useCredits">
                        <div class="mt-4 space-y-5">
                            <div>
                                <div class="flex items-baseline justify-between gap-4">
                                    <label for="mf-people" class="text-sm font-semibold text-ink-800">Most people at once</label>
                                    <span class="text-lg font-extrabold text-ink-900 tabular-nums" x-text="form.maxPeople"></span>
                                </div>
                                <input id="mf-people" type="range" name="maxPeople" min="{{ $freePeople + 1 }}" :max="largest" max="{{ $credits['pricing']['maxPeople'] }}" step="1" x-model.number="form.maxPeople" class="mt-2 w-full accent-brand-600">
                                <div class="mt-0.5 flex justify-between text-xs text-ink-400"><span>{{ $freePeople + 1 }}</span><span x-text="largest">{{ $credits['pricing']['maxPeople'] }}</span></div>
                            </div>
                            <div>
                                <div class="flex items-baseline justify-between gap-4">
                                    <label for="mf-length" class="text-sm font-semibold text-ink-800">Planned length</label>
                                    <span class="text-lg font-extrabold text-ink-900 tabular-nums" x-text="hours(form.length)"></span>
                                </div>
                                <input id="mf-length" type="range" name="duration" min="30" max="{{ $credits['pricing']['maxSessionMinutes'] }}" step="30" x-model.number="form.length" class="mt-2 w-full accent-brand-600">
                                <div class="mt-0.5 flex justify-between text-xs text-ink-400"><span>30 min</span><span>{{ Plans::minutesLabel((int) $credits['pricing']['maxSessionMinutes']) }}</span></div>
                            </div>
                            <div class="rounded-xl bg-ink-50 p-3 text-sm ring-1 ring-ink-100" aria-live="polite">
                                <p class="flex flex-wrap items-baseline justify-between gap-2">
                                    <span class="text-ink-600">Up to <strong class="text-ink-900" x-text="label(estimate)"></strong> <span class="text-ink-500">(<span x-text="peso(estimatePrice)"></span>)</span></span>
                                    <span class="text-ink-600">You have <strong class="text-ink-900" x-text="label(offer.balance)"></strong></span>
                                </p>
                                <p class="mt-1 text-xs text-ink-500">That's if <span x-text="form.maxPeople"></span> people stay the whole <span x-text="hours(form.length)"></span>. You only pay for real use: nothing while {{ $freePeople }} or fewer are in.</p>
                                <p class="mt-2 font-semibold text-red-700" x-show="short">
                                    You need <span x-text="label(Math.max(0, estimate - offer.balance))"></span> more to save this.
                                    <a :href="buyLink" class="ml-1 underline" data-buy-credits>Buy <span x-text="label(toBuy)"></span></a>
                                </p>
                            </div>
                        </div>
                    </template>
                </div>
                @if ($errors->hasAny(['useCredits', 'maxPeople', 'duration']))
                    <div>
                        @error('useCredits')
                            <p class="field-error">{{ $message }}
                                @if (session('buyCredits'))
                                    <a href="{{ route('billing.index', ['credits' => session('buyCredits')]) }}#credits" class="font-semibold underline" data-buy-credits>Buy {{ Credits::label((int) session('buyCredits')) }}</a>
                                @endif
                            </p>
                        @enderror
                        @error('maxPeople')<p class="field-error">{{ $message }}</p>@enderror
                        @error('duration')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @endif

                <div>
                    <label for="mf-pass" class="field-label">Passcode <span class="font-normal text-ink-500">(optional)</span></label>
                    <input id="mf-pass" name="passcode" class="field font-mono" maxlength="20" autocomplete="off" x-model="form.passcode" placeholder="Letters and numbers, 4–20">
                    <p class="field-hint">Guests type it before they join. You never need it.</p>
                </div>

                <div class="space-y-3 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <label class="flex items-start gap-3">
                        <input type="checkbox" name="lobby" value="1" class="checkbox mt-0.5" x-model="form.lobby">
                        <span class="text-sm"><span class="font-semibold text-ink-900">Waiting room</span><span class="block text-ink-600">Guests wait until you let them in.</span></span>
                    </label>
                    <label class="flex items-start gap-3">
                        <input type="checkbox" name="muteOnEntry" value="1" class="checkbox mt-0.5" x-model="form.muteOnEntry">
                        <span class="text-sm"><span class="font-semibold text-ink-900">Mute guests when they join</span><span class="block text-ink-600">They can unmute themselves.</span></span>
                    </label>
                    <label class="flex items-start gap-3">
                        <input type="checkbox" name="guestsScreen" value="1" class="checkbox mt-0.5" x-model="form.guestsScreen">
                        <span class="text-sm"><span class="font-semibold text-ink-900">Guests may share their screen</span></span>
                    </label>
                </div>

                <p class="text-xs text-ink-500">
                    On {{ $plan['name'] }} a meeting can last up to {{ Plans::minutesLabel((int) $plan['maxMeetingMinutes']) }}<span x-show="form.useCredits" x-cloak>; one that lets more than {{ $freePeople }} people in, up to {{ Plans::minutesLabel((int) $credits['pricing']['maxSessionMinutes']) }}</span>.
                </p>

                <div class="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                    <button type="button" class="btn btn-ghost" x-on:click="$dispatch('close-modal', 'meeting-form')">Cancel</button>
                    <button type="submit" class="btn btn-primary" :disabled="form.useCredits && short"><x-lucide-check class="size-4" /> <span x-text="form.id ? 'Save changes' : (dated ? 'Schedule' : 'Create link')">Schedule</span></button>
                </div>
            </form>
        </x-ui.modal>
    </div>
</x-layouts.app>
