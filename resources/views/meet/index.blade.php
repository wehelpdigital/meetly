{{-- Meetings (/meetings, MeetingsController@index): the owner's meeting links, upcoming and recent,
     and the "Schedule a meeting" form (one modal for new and edit; a failed save reopens it with the errors). --}}
@php
    use App\Support\Plans;
    $manila = now('Asia/Manila');
    $next = $manila->copy()->addMinutes(30 - ($manila->minute % 30))->second(0);
    $blank = [
        'id' => null,
        'title' => '',
        'description' => '',
        'date' => $next->format('Y-m-d'),
        'time' => $next->format('H:i'),
        'duration' => '60',
        'engine' => 'p2p',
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
        $reopen = [
            'id' => $editId,
            'title' => (string) old('title', ''),
            'description' => (string) old('description', ''),
            'date' => (string) old('date', ''),
            'time' => (string) old('time', ''),
            'duration' => (string) old('duration', '60'),
            'engine' => old('engine') === 'livekit' ? 'livekit' : 'p2p',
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
            show(which) {
                if (which === 'new') this.form = JSON.parse(JSON.stringify(this.blank));
                else if (which && typeof which === 'object') this.form = JSON.parse(JSON.stringify(which));
                this.dated = !!(this.form.date || this.form.time) || which === 'new';
                this.$dispatch('open-modal', 'meeting-form');
            },
            dated: true,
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

        {{-- Large rooms: what the plan allows --}}
        @if ($large['planAllows'])
            <div class="mb-6 flex items-start gap-3 rounded-2xl p-4 text-sm ring-1 {{ $large['available'] ? 'bg-brand-50 text-brand-900 ring-brand-100' : 'bg-amber-50 text-amber-900 ring-amber-200' }}">
                <x-lucide-users-round class="mt-0.5 size-5 shrink-0" />
                <p>
                    @if ($large['available'])
                        <strong>Large rooms:</strong> up to {{ $large['max'] }} people. You have <strong>{{ Plans::minutesLabel($large['hoursLeft']) }}</strong> of large-room time left this cycle (counted per person).
                    @else
                        <strong>Large rooms unavailable.</strong> {{ $large['reason'] }}
                    @endif
                </p>
            </div>
        @endif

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
            On {{ $plan['name'] }}: up to {{ $standardMax }} people in a standard room, meetings up to {{ Plans::minutesLabel((int) $plan['maxMeetingMinutes']) }}.
            @if ($plan['key'] !== 'business')<a href="{{ route('billing.index') }}#plans" class="font-semibold text-brand-700 hover:underline">Upgrade</a>@endif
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

                <div>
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
                        <div class="col-span-2 sm:col-span-1">
                            <label for="mf-duration" class="field-label text-xs">Duration</label>
                            <select id="mf-duration" name="duration" class="field" x-model="form.duration" :disabled="!dated">
                                @foreach ($durations as $minutes => $label)
                                    <option value="{{ $minutes }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <p class="field-hint">Times are Philippine time (Asia/Manila). Without a date the link is ready whenever you are.</p>
                </div>

                <fieldset>
                    <legend class="field-label">Room type</legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="flex cursor-pointer gap-3 rounded-2xl p-3.5 ring-1 transition" :class="form.engine === 'p2p' ? 'bg-brand-50 ring-2 ring-brand-500' : 'ring-ink-200 hover:ring-ink-300'">
                            <input type="radio" name="engine" value="p2p" class="mt-1 size-4 text-brand-600 focus:ring-brand-500" x-model="form.engine">
                            <span>
                                <span class="block text-sm font-bold text-ink-900">Standard</span>
                                <span class="block text-xs text-ink-600">Up to {{ $standardMax }} people. Direct video between browsers.</span>
                            </span>
                        </label>
                        <label class="flex gap-3 rounded-2xl p-3.5 ring-1 transition {{ $large['available'] ? 'cursor-pointer' : 'cursor-not-allowed opacity-60' }}" :class="form.engine === 'livekit' ? 'bg-brand-50 ring-2 ring-brand-500' : 'ring-ink-200 hover:ring-ink-300'">
                            <input type="radio" name="engine" value="livekit" class="mt-1 size-4 text-brand-600 focus:ring-brand-500" x-model="form.engine" @disabled(! $large['available'])>
                            <span>
                                <span class="flex items-center gap-1.5 text-sm font-bold text-ink-900">Large <x-ui.badge color="accent">Pro</x-ui.badge></span>
                                <span class="block text-xs text-ink-600">
                                    @if ($large['available'])
                                        Up to {{ $large['max'] }} people. Uses large-room hours ({{ Plans::minutesLabel($large['hoursLeft']) }} left).
                                    @else
                                        Up to 100 people on Pro and Business.
                                    @endif
                                </span>
                            </span>
                        </label>
                    </div>
                    @if (! $large['available'] && $large['reason'])
                        <p class="field-hint">{{ $large['reason'] }}</p>
                    @endif
                    @error('engine')<p class="field-error">{{ $message }}</p>@enderror
                </fieldset>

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

                <p class="text-xs text-ink-500">On {{ $plan['name'] }} a meeting can last up to {{ Plans::minutesLabel((int) $plan['maxMeetingMinutes']) }}.</p>

                <div class="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                    <button type="button" class="btn btn-ghost" x-on:click="$dispatch('close-modal', 'meeting-form')">Cancel</button>
                    <button type="submit" class="btn btn-primary"><x-lucide-check class="size-4" /> <span x-text="form.id ? 'Save changes' : (dated ? 'Schedule' : 'Create link')">Schedule</span></button>
                </div>
            </form>
        </x-ui.modal>
    </div>
</x-layouts.app>
