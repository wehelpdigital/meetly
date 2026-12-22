{{-- Webinars (/webinars, WebinarsController@index): the owner's webinars, upcoming and recent, the webinar time left, and
     the "Schedule a webinar" form (one modal for new and edit; a failed save reopens it with the errors). The form says
     how much webinar time it may use; saving without enough is fine, it can be bought any time before the start.
     A webinar is Live, or (paid plans) a Pre-recorded video picked from the library or uploaded right here
     (studio-core.js Studio.upload), which counts toward the storage; the page says when one doesn't fit. --}}
@php
    use App\Support\Plans;
    use App\Support\WebinarTime;
    $noun = 'webinar';
    $manila = now('Asia/Manila');
    $next = $manila->copy()->addDay()->setTime(19, 0);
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
        'maxPeople' => $time['maxPeople'],
        'autoStage' => false,
        'passcode' => '',
        'lobby' => false,
        'guestsScreen' => true,
        'guestsUnmute' => true,
        'guestsCamera' => true,
        'guestsHand' => true,
        'guestsReact' => true,
        'guestsRename' => true,
        'guestsPrivate' => true,
        'booked' => false,
        'webinarKind' => 'live',
        'videoMediaId' => null,
        'videoSeconds' => null,
        'videoName' => null,
        'repeat' => $repeatBlank,
        'action' => route('webinars.store'),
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
            'maxPeople' => (int) old('maxPeople', $time['maxPeople']) ?: $time['maxPeople'],
            'autoStage' => (bool) old('autoStage'),
            'passcode' => (string) old('passcode', ''),
            'lobby' => (bool) old('lobby'),
            'guestsScreen' => (bool) old('guestsScreen'),
            'guestsUnmute' => (bool) old('guestsUnmute'),
            'guestsCamera' => (bool) old('guestsCamera'),
            'guestsHand' => (bool) old('guestsHand'),
            'guestsReact' => (bool) old('guestsReact'),
            'guestsRename' => (bool) old('guestsRename'),
            'guestsPrivate' => (bool) old('guestsPrivate'),
            'booked' => false,
            'webinarKind' => old('webinarKind') === 'recorded' ? 'recorded' : 'live',
            'videoMediaId' => old('videoMediaId') ? (int) old('videoMediaId') : null,
            'videoSeconds' => old('videoSeconds') ? (int) ceil((float) old('videoSeconds')) : null,
            'videoName' => collect($recorded['videos'])->firstWhere('id', (int) old('videoMediaId'))['name'] ?? null,
            'repeat' => $repeatOld(),
            'action' => $editId ? route('webinars.update', $editId) : route('webinars.store'),
        ];
    }
    $openOnLoad = $reopen ? 'reopen' : (request()->boolean('schedule') && ! $suspended ? 'new' : null);
    $created = session('created') ? $upcoming->concat($recent)->firstWhere('code', session('created')) : null;
    $steps = [
        ['calendar-plus', 'Schedule it', 'You get one link. Send it to everyone you want there.'],
        ['mic', 'Get the stage ready', 'You and up to '.($seats - 1).' others can talk. Practising before you go on air is free.'],
        ['radio', 'Go on air', 'The audience watches, chats, reacts and raises hands. Stream it to Facebook and YouTube too.'],
    ];
@endphp
<x-layouts.app title="Webinars" heading="Webinars" subheading="For an audience of up to {{ $time['maxPeople'] }} people: {{ $seats }} at a time can talk, everyone else watches.">
    <x-slot:actions>
        <button type="button" class="btn btn-primary" x-on:click="$dispatch('meeting-form', 'new')" @disabled($suspended)><x-lucide-calendar-plus class="size-4" /> Schedule a webinar</button>
    </x-slot:actions>

    <div x-data="webinarForm(@js([
            'blank' => $blank,
            'form' => $reopen ?? $blank,
            'time' => ['left' => $time['left'], 'pack' => $time['packMinutes'], 'price' => $time['packPrice'], 'maxPacks' => $time['maxPacks'], 'buyUrl' => $time['buyUrl']],
            'planPeople' => $people,
            'recorded' => collect($recorded)->except(['routes', 'csrfUrl'])->all(),
            'openOnLoad' => $openOnLoad,
        ]))"
        x-on:meeting-form.window="show($event.detail)">

        @include('meet.partials.room-created')

        {{-- The balance --}}
        <div class="mb-6 flex flex-col gap-4 rounded-2xl p-5 ring-1 sm:flex-row sm:items-center sm:justify-between {{ $time['left'] > 0 ? 'bg-brand-50 text-brand-900 ring-brand-100' : 'bg-amber-50 text-amber-900 ring-amber-200' }}" data-webinar-time>
            <div class="flex items-start gap-4">
                <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-white/80"><x-lucide-hourglass class="size-5" /></span>
                <div>
                    <p class="text-sm font-semibold">Webinar time left</p>
                    <p class="text-2xl font-extrabold tabular-nums">{{ $time['left'] > 0 ? Plans::minutesLabel($time['left']) : 'None yet' }}</p>
                    <p class="mt-1 max-w-2xl text-sm">
                        {{ WebinarTime::offer() }}, for up to {{ $time['maxPeople'] }} people. It counts only while you are on air with an audience inside Meetly, so a 90-minute webinar leaves the other 30 minutes for next time. Without it, a webinar holds {{ $people }} people.
                    </p>
                </div>
            </div>
            @if ($time['canBuy'])
                <a href="{{ $time['buyUrl'] }}#webinar-time" class="btn {{ $time['left'] > 0 ? 'btn-light' : 'btn-primary' }} shrink-0"><x-lucide-plus class="size-4" /> Buy webinar time</a>
            @endif
        </div>

        {{-- How it works, until the first one is made --}}
        @if ($upcoming->isEmpty() && $recent->isEmpty())
            <ol class="mb-8 grid gap-4 sm:grid-cols-3">
                @foreach ($steps as $i => [$icon, $name, $text])
                    <li class="card p-5">
                        <span class="grid size-10 place-items-center rounded-xl bg-accent-50 text-accent-600"><x-dynamic-component :component="'lucide-' . $icon" class="size-5" /></span>
                        <p class="mt-3 font-bold text-ink-900">{{ $i + 1 }}. {{ $name }}</p>
                        <p class="mt-1 text-sm text-ink-600">{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
        @endif

        @include('meet.partials.room-lists', ['recentEmpty' => 'Press Schedule a webinar to make your first one.'])

        <p class="mt-8 text-center text-sm text-ink-500">
            Streaming to Facebook, YouTube, TikTok and others needs no webinar time. Set it up in <a href="{{ route('streaming.index') }}" class="font-semibold text-brand-700 hover:underline">Live streaming</a>.
        </p>

        {{-- Schedule / edit --}}
        <x-ui.modal name="meeting-form" max-width="max-w-xl">
            <div class="mb-4 flex items-start justify-between gap-4">
                <h2 class="text-lg font-bold text-ink-900" x-text="form.id ? 'Edit webinar' : 'Schedule a webinar'">Schedule a webinar</h2>
                <button type="button" class="-m-1.5 rounded-lg p-1.5 text-ink-500 hover:bg-ink-100 hover:text-ink-900" x-on:click="$dispatch('close-modal', 'meeting-form')" aria-label="Close"><x-lucide-x class="size-5" /></button>
            </div>
            <form method="POST" :action="form.action" action="{{ route('webinars.store') }}" class="space-y-4" novalidate x-on:submit="holdWhileUploading($event)">
                @include('meet.partials.webinar-kind')

                @include('meet.partials.room-form-basics')

                <div class="space-y-5 rounded-2xl p-4 ring-1 ring-ink-200">
                    <div x-show="!isRecorded">
                        <div class="flex items-baseline justify-between gap-4">
                            <label for="mf-length" class="text-sm font-semibold text-ink-800">Planned length</label>
                            <span class="text-lg font-extrabold text-ink-900 tabular-nums" x-text="length(form.duration)"></span>
                        </div>
                        <input id="mf-length" type="range" name="duration" min="30" max="{{ $time['maxLength'] }}" step="30" x-model.number="form.duration" class="mt-2 w-full accent-brand-600">
                        <div class="mt-0.5 flex justify-between text-xs text-ink-400"><span>30 min</span><span>{{ Plans::minutesLabel($time['maxLength']) }}</span></div>
                    </div>
                    <div>
                        <div class="flex items-baseline justify-between gap-4">
                            <label for="mf-people" class="text-sm font-semibold text-ink-800">Most people at once</label>
                            <span class="text-lg font-extrabold text-ink-900 tabular-nums" x-text="form.maxPeople"></span>
                        </div>
                        <input id="mf-people" type="range" name="maxPeople" min="10" max="{{ $time['maxPeople'] }}" step="10" x-model.number="form.maxPeople" class="mt-2 w-full accent-brand-600">
                        <div class="mt-0.5 flex justify-between text-xs text-ink-400"><span>10</span><span>{{ $time['maxPeople'] }}</span></div>
                    </div>
                    <div class="rounded-xl p-3 text-sm ring-1" :class="short ? 'bg-amber-50 text-amber-900 ring-amber-200' : 'bg-ink-50 text-ink-700 ring-ink-100'" aria-live="polite" data-time-needed>
                        <p x-show="uses">Uses up to <strong x-text="length(uses)"></strong> of webinar time, the same for any number of people. You have <strong x-text="time.left ? length(time.left) : 'none yet'"></strong>.</p>
                        <p x-show="!uses" x-cloak>Up to {{ $people }} people is part of your plan: no webinar time needed.</p>
                        @if ($time['canBuy'])
                            <p class="mt-1 font-semibold" x-show="short">You can save it now and <a class="underline" :href="time.buyUrl + '?packs=' + packs + '#webinar-time'">buy <span x-text="length(packs * time.pack)"></span> for <span x-text="peso(packs * time.price)"></span></a> any time before it starts.</p>
                        @endif
                    </div>
                </div>

                <label class="flex items-start gap-3" x-show="!isRecorded">
                    <input type="checkbox" name="autoStage" value="1" class="checkbox mt-0.5" x-model="form.autoStage">
                    <span class="text-sm"><span class="font-semibold text-ink-900">Let raised hands up by themselves</span><span class="block text-ink-600">Whoever raises a hand gets the next free seat on the stage, in order. Off: you let each one up. You can change this in the room.</span></span>
                </label>

                @include('meet.partials.room-form-lives')

                @include('meet.partials.room-form-options')
            </form>
        </x-ui.modal>
    </div>

    <x-slot:scripts>
        <script>
            window.Studio = Object.assign(window.Studio || {}, { routes: @js($recorded['routes']), csrfUrl: @js($recorded['csrfUrl']) });
        </script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('studio-app/js/studio-core.js') }}"></script>
        <script src="{{ \App\Services\Media\MediaStorage::versioned('meet-app/js/meet-webinar-form.js') }}"></script>
    </x-slot:scripts>
</x-layouts.app>
