{{-- Meetings (/meetings, MeetingsController@index): the owner's meeting links, upcoming and recent, and the "Schedule a
     meeting" form (one modal for new and edit; a failed save reopens it with the errors). A meeting holds what the plan
     says (1-on-1 on Free, 10 people on Starter); for more, the form and the page point to Webinars. --}}
@php
    use App\Support\Plans;
    $noun = 'meeting';
    $manila = now('Asia/Manila');
    $next = $manila->copy()->addMinutes(30 - ($manila->minute % 30))->second(0);
    $isFree = $plan['key'] === 'free';
    $starter = Plans::get('starter');
    // how it repeats (App\Services\Meet\MeetRepeats): a new one doesn't; a failed save keeps what was picked
    $repeatBlank = ['freq' => 'none', 'days' => [$next->dayOfWeek], 'monthly' => 'date', 'ends' => 'never', 'count' => 10, 'until' => ''];
    $repeatOld = fn () => [
        'freq' => (string) old('repeat.freq', 'none'),
        'days' => array_values(array_map('intval', (array) old('repeat.days', []))),
        'monthly' => old('repeat.monthly') === 'weekday' ? 'weekday' : 'date',
        'ends' => in_array(old('repeat.ends'), ['count', 'until'], true) ? old('repeat.ends') : 'never',
        'count' => (int) old('repeat.count', 10) ?: 10,
        'until' => (string) old('repeat.until', ''),
    ];
    $blank = [
        'id' => null,
        'title' => '',
        'description' => '',
        'date' => $next->format('Y-m-d'),
        'time' => $next->format('H:i'),
        'duration' => 60,
        'mode' => 'meeting',
        'passcode' => '',
        'lobby' => false,
        'muteOnEntry' => false,
        'guestsScreen' => true,
        'guestsUnmute' => true,
        'guestsCamera' => true,
        'guestsHand' => true,
        'guestsReact' => true,
        'guestsRename' => true,
        'guestsPrivate' => true,
        'booked' => false,
        'repeat' => $repeatBlank,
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
            'duration' => (int) old('duration', 60) ?: 60,
            'mode' => old('mode') === 'talk' ? 'talk' : 'meeting',
            'passcode' => (string) old('passcode', ''),
            'lobby' => (bool) old('lobby'),
            'muteOnEntry' => (bool) old('muteOnEntry'),
            'guestsScreen' => (bool) old('guestsScreen'),
            'guestsUnmute' => (bool) old('guestsUnmute'),
            'guestsCamera' => (bool) old('guestsCamera'),
            'guestsHand' => (bool) old('guestsHand'),
            'guestsReact' => (bool) old('guestsReact'),
            'guestsRename' => (bool) old('guestsRename'),
            'guestsPrivate' => (bool) old('guestsPrivate'),
            'booked' => false,
            'repeat' => $repeatOld(),
            'action' => $editId ? route('meetings.update', $editId) : route('meetings.store'),
        ];
    }
    $openOnLoad = $reopen ? 'reopen' : (request()->boolean('schedule') && ! $suspended ? 'new' : null);
    $durations = [15 => '15 minutes', 30 => '30 minutes', 45 => '45 minutes', 60 => '1 hour', 90 => '1½ hours', 120 => '2 hours', 180 => '3 hours', 240 => '4 hours', 360 => '6 hours', 480 => '8 hours', 720 => '12 hours'];
    $created = session('created') ? $upcoming->concat($recent)->firstWhere('code', session('created')) : null;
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
            dated: true,
            show(which) {
                if (which === 'new') this.form = JSON.parse(JSON.stringify(this.blank));
                else if (which && typeof which === 'object') this.form = JSON.parse(JSON.stringify(which));
                this.dated = !!(this.form.date || this.form.time);
                this.$dispatch('open-modal', 'meeting-form');
            },
        }"
        x-init="dated = !!(form.date || form.time); @if ($openOnLoad) $nextTick(() => show(@js($openOnLoad === 'new' ? 'new' : 'keep'))); @endif"
        x-on:meeting-form.window="show($event.detail)">

        @include('meet.partials.room-created')
        <x-plan-notice :minutes="$minutes" />

        {{-- What a meeting holds, and where bigger ones are made --}}
        <div class="mb-6 flex flex-col gap-3 rounded-2xl bg-brand-50 p-4 text-sm text-brand-900 ring-1 ring-brand-100 sm:flex-row sm:items-center sm:justify-between" data-meeting-size>
            <p class="flex items-start gap-3">
                <x-lucide-users-round class="mt-0.5 size-5 shrink-0" />
                <span>
                    @if ($people <= 2)
                        <strong>On {{ $plan['name'] }}, a meeting is 1-on-1:</strong> you and one guest. {{ $starter['name'] }} holds up to {{ $starter['maxParticipants'] }} people. For a bigger audience, make a <a href="{{ route('webinars.index') }}" class="font-semibold underline">webinar</a>.
                    @else
                        <strong>A meeting holds up to {{ $people }} people,</strong> and everyone can talk. For a bigger audience, make a <a href="{{ route('webinars.index') }}" class="font-semibold underline">webinar</a>.
                    @endif
                </span>
            </p>
            @if ($isFree && $starter['active'])
                <a href="{{ route('billing.index') }}#plans" class="btn btn-primary btn-sm shrink-0"><x-lucide-rocket class="size-3.5" /> Get {{ $starter['name'] }}</a>
            @else
                <a href="{{ route('webinars.index') }}" class="btn btn-light btn-sm shrink-0"><x-lucide-presentation class="size-3.5" /> Webinars</a>
            @endif
        </div>

        @include('meet.partials.room-lists', ['recentEmpty' => 'Press New meeting to start one right now and invite people with its link.'])

        <p class="mt-8 text-center text-sm text-ink-500">
            On {{ $plan['name'] }}: {{ lcfirst(Plans::peopleLabel($people)) }}, {{ lcfirst(Plans::monthlyLabel((int) $plan['monthlyMinutes'])) }}, {{ lcfirst(Plans::meetingLengthLabel((int) $plan['maxMeetingMinutes'])) }}.
        </p>

        {{-- Schedule / edit --}}
        <x-ui.modal name="meeting-form" max-width="max-w-xl">
            <div class="mb-4 flex items-start justify-between gap-4">
                <h2 class="text-lg font-bold text-ink-900" x-text="form.id ? 'Edit meeting' : 'Schedule a meeting'">Schedule a meeting</h2>
                <button type="button" class="-m-1.5 rounded-lg p-1.5 text-ink-500 hover:bg-ink-100 hover:text-ink-900" x-on:click="$dispatch('close-modal', 'meeting-form')" aria-label="Close"><x-lucide-x class="size-5" /></button>
            </div>
            <form method="POST" :action="form.action" action="{{ route('meetings.store') }}" class="space-y-4" novalidate>
                @include('meet.partials.room-form-basics')

                <fieldset>
                    <legend class="field-label">What kind of meeting</legend>
                    <input type="hidden" name="mode" :value="form.mode">
                    <div class="grid gap-2 sm:grid-cols-2" role="radiogroup">
                        @foreach (['meeting' => ['Meeting', 'Everyone talks and shows their camera.'], 'talk' => ['Talk', 'A podcast or interview, recorded.']] as $modeKey => [$modeName, $modeHint])
                            <button type="button" role="radio" :aria-checked="form.mode === '{{ $modeKey }}'" data-mode="{{ $modeKey }}"
                                class="flex flex-col items-start gap-0.5 rounded-2xl p-3 text-left ring-1 transition"
                                :class="form.mode === '{{ $modeKey }}' ? 'bg-brand-50 ring-2 ring-brand-500' : 'ring-ink-200 hover:ring-ink-300'"
                                x-on:click="form.mode = '{{ $modeKey }}'">
                                <span class="text-sm font-bold text-ink-900">{{ $modeName }}</span>
                                <span class="text-xs text-ink-600">{{ $modeHint }}</span>
                            </button>
                        @endforeach
                    </div>
                    <p class="field-hint">{{ $people <= 2 ? 'On '.$plan['name'].' it is you and one guest.' : 'Up to '.$people.' people.' }} More people coming? <a href="{{ route('webinars.index', ['schedule' => 1]) }}" class="font-semibold text-brand-700 hover:underline">Make a webinar</a></p>
                </fieldset>

                @include('meet.partials.room-form-lives')

                @include('meet.partials.room-form-options')
            </form>
        </x-ui.modal>
    </div>
</x-layouts.app>
