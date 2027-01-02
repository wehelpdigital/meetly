@php
    use App\Support\Plans;
    use App\Services\Media\MediaStorage;
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $plan = $summary['plan'];
    $teamContext = app(\App\Services\Teams\TeamContext::class);
    $inTeam = $teamContext->acting();
@endphp
<x-layouts.app title="Dashboard" :heading="$greeting . ', ' . ($teamContext->person() ?? $user)->firstName()" :subheading="now()->format('l, F j')">
    <x-plan-notice :minutes="$summary['meeting']" />

    {{-- Quick actions --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <form method="POST" action="{{ route('meetings.instant') }}" class="contents">
            @csrf
            <button type="submit" class="group relative overflow-hidden rounded-3xl bg-gradient-to-br from-lemon-300 via-lemon-400 to-lemon-500 p-6 text-left text-ink-950 shadow-glow transition hover:-translate-y-0.5">
                <x-brand.slice class="absolute -right-10 -bottom-12 size-36 rotate-12 opacity-60" />
                <span class="relative grid size-12 place-items-center rounded-2xl bg-white/50 ring-1 ring-ink-950/10"><x-lucide-video class="size-6" /></span>
                <span class="relative mt-5 block text-lg font-bold">New meeting</span>
                <span class="relative mt-1 block text-sm text-ink-800">Check your camera, set it up and start</span>
                <x-lucide-arrow-up-right class="absolute top-6 right-6 size-5 text-ink-800 transition group-hover:translate-x-0.5 group-hover:-translate-y-0.5" />
            </button>
        </form>
        <a href="{{ route('meetings.index', ['schedule' => 1]) }}" class="group relative rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100 transition hover:-translate-y-0.5 hover:shadow-lift">
            <span class="grid size-12 place-items-center rounded-2xl bg-accent-50 text-accent-600 ring-1 ring-accent-100"><x-lucide-calendar-plus class="size-6" /></span>
            <span class="mt-5 block text-lg font-bold text-ink-900">Schedule a meeting</span>
            <span class="mt-1 block text-sm text-ink-600">{{ $plan['maxParticipants'] <= 2 ? '1-on-1: you and one guest' : 'For up to ' . $plan['maxParticipants'] . ' people who all talk' }}</span>
            <x-lucide-arrow-up-right class="absolute top-6 right-6 size-5 text-ink-300 transition group-hover:text-ink-600" aria-hidden="true" />
        </a>
        <a href="{{ route('webinars.index') }}" class="group relative rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100 transition hover:-translate-y-0.5 hover:shadow-lift">
            <span class="grid size-12 place-items-center rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-presentation class="size-6" /></span>
            <span class="mt-5 block text-lg font-bold text-ink-900">Webinars</span>
            <span class="mt-1 block text-sm text-ink-600">For an audience of up to {{ \App\Support\WebinarTime::pricing()['maxPeople'] }} people</span>
            <x-lucide-arrow-up-right class="absolute top-6 right-6 size-5 text-ink-300 transition group-hover:text-ink-600" aria-hidden="true" />
        </a>
        <form method="GET" action="{{ route('join') }}" class="rounded-3xl bg-white p-6 shadow-soft ring-1 ring-ink-100">
            <span class="grid size-12 place-items-center rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-log-in class="size-6" /></span>
            <label for="join-code" class="mt-5 block text-lg font-bold text-ink-900">Join a meeting</label>
            <div class="mt-2 flex gap-2">
                <input id="join-code" name="code" class="field" placeholder="Code or link" autocomplete="off" required>
                <button type="submit" class="btn btn-dark px-3" aria-label="Join"><x-lucide-arrow-right class="size-5" /></button>
            </div>
        </form>
    </div>

    @if ($live->isNotEmpty())
        <div class="mt-6 space-y-3">
            @foreach ($live as $room)
                @php($air = $onAir[$room->id] ?? null)
                <div class="rounded-2xl bg-ink-900 p-4 text-white" @if ($air) x-data="liveComments(@js(route('meet.comments', $room->code)))" x-init="start()" @endif>
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex items-center gap-3">
                            <span class="live-dot"></span>
                            <p class="font-semibold"><span class="text-white/70">Live now:</span> {{ $room->title }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($air)
                                <a href="{{ route('meet.comments.window', $room->code) }}" target="meetly-comments-{{ $room->code }}" class="btn btn-light btn-sm"
                                    x-on:click.prevent="window.open($el.href, $el.target, 'popup,width=520,height=820')"><x-lucide-messages-square class="size-4" /> Read the comments</a>
                            @endif
                            <a href="{{ route('room', $room->code) }}" class="btn btn-accent btn-sm">Go back in <x-lucide-arrow-right class="size-4" /></a>
                        </div>
                    </div>
                    @if ($air)
                        <div class="mt-3 border-t border-white/10 pt-3" aria-live="polite">
                            <p class="text-xs text-white/60">
                                Live on {{ implode(', ', $air['on']) ?: 'other platforms' }}<span x-show="count" x-cloak> · <span x-text="count === 1 ? '1 comment' : count + ' comments'"></span></span><span x-show="watching" x-cloak> · <span x-text="watching + ' watching'"></span></span>
                            </p>
                            <ul class="mt-2 space-y-1.5" x-show="latest.length" x-cloak>
                                <template x-for="c in latest" :key="c.id">
                                    <li class="flex min-w-0 gap-2 text-sm">
                                        <span class="shrink-0 rounded bg-white/10 px-1.5 text-[11px] leading-5 font-bold text-white/80" x-text="c.platform === 'youtube' ? 'YouTube' : c.platform === 'facebook' ? 'Facebook' : c.platform"></span>
                                        <span class="shrink-0 font-semibold" x-text="c.name"></span>
                                        <span class="min-w-0 truncate text-white/80" x-text="c.body"></span>
                                    </li>
                                </template>
                            </ul>
                            <p class="mt-1 text-sm text-white/60" x-show="!latest.length">No comments yet. They show here as they come.</p>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    @if ($openPayment && ! $inTeam)
        <div class="mt-6 flex flex-col gap-3 rounded-2xl p-4 ring-1 sm:flex-row sm:items-center sm:justify-between {{ $openPayment->status === 'review' ? 'bg-amber-50 ring-amber-200' : 'bg-brand-50 ring-brand-100' }}">
            <div class="flex items-start gap-3">
                <x-dynamic-component :component="$openPayment->status === 'review' ? 'lucide-hourglass' : 'lucide-wallet'" class="mt-0.5 size-5 shrink-0 {{ $openPayment->status === 'review' ? 'text-amber-700' : 'text-brand-700' }}" />
                <div>
                    <p class="font-semibold text-ink-900">{{ $openPayment->title }} — {{ Plans::money($openPayment->amount, $openPayment->currency) }}</p>
                    <p class="text-sm text-ink-700">{{ $openPayment->status === 'review' ? 'We are checking your GCash receipt. This usually takes a few minutes.' : 'Waiting for your payment.' }}</p>
                </div>
            </div>
            <x-ui.button :href="route('pay.show', $openPayment->token)" variant="light" size="sm">Open payment</x-ui.button>
        </div>
    @endif

    <div class="mt-8 grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            {{-- Upcoming --}}
            <x-ui.card padding="p-0">
                <div class="flex items-center justify-between px-5 pt-5 sm:px-6">
                    <h2 class="text-base font-bold text-ink-900">Coming up</h2>
                    <span class="flex gap-4 text-sm font-semibold text-brand-700"><a href="{{ route('meetings.index') }}" class="hover:underline">Meetings</a> <a href="{{ route('webinars.index') }}" class="hover:underline">Webinars</a></span>
                </div>
                @forelse ($upcoming as $room)
                    <div class="flex items-center gap-4 border-b border-ink-100 px-5 py-4 last:border-0 sm:px-6">
                        <div class="grid w-14 shrink-0 place-items-center rounded-2xl bg-ink-50 py-2 text-center ring-1 ring-ink-100">
                            <span class="text-[11px] font-bold tracking-wide text-accent-700 uppercase">{{ $room->scheduledAt->format('M') }}</span>
                            <span class="text-xl leading-none font-extrabold text-ink-900">{{ $room->scheduledAt->format('j') }}</span>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold text-ink-900">{{ $room->title }}</p>
                            <p class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-600">
                                <span class="inline-flex items-center gap-1"><x-lucide-clock class="size-3.5" /> {{ $room->scheduledAt->format('g:i A') }}</span>
                                @if ($room->isWebinar())<x-ui.badge color="accent"><x-lucide-presentation class="size-3" /> Webinar</x-ui.badge>@endif
                                @if ($repeatLabel = \App\Services\Meet\MeetRepeats::labelFor($room))<span class="inline-flex items-center gap-1 text-xs text-ink-500" title="{{ $repeatLabel }}" data-repeat-label><x-lucide-repeat class="size-3" /> {{ \App\Services\Meet\MeetRepeats::SHORT[$room->repeatRule['freq']] }}</span>@endif
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button type="button" class="btn btn-ghost btn-sm hidden sm:inline-flex" x-on:click="Meetly.copy(@js($room->joinUrl()), 'Invite link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                            <x-ui.button :href="route('room', $room->code)" size="sm">Start</x-ui.button>
                        </div>
                    </div>
                @empty
                    <div class="px-6 pt-4 pb-8 text-center">
                        <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600"><x-lucide-calendar class="size-7" /></div>
                        <p class="mt-3 font-semibold text-ink-900">Nothing scheduled</p>
                        <p class="mt-1 text-sm text-ink-600">Schedule a meeting and we'll keep the link ready for you.</p>
                        <x-ui.button :href="route('meetings.index', ['schedule' => 1])" variant="light" size="sm" icon="calendar-plus" class="mt-4">Schedule a meeting</x-ui.button>
                    </div>
                @endforelse
            </x-ui.card>

            {{-- Recordings --}}
            <x-ui.card>
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-bold text-ink-900">Recent recordings</h2>
                    <a href="{{ route('recordings.index') }}" class="text-sm font-semibold text-brand-700 hover:underline">See all</a>
                </div>
                @if ($recordings->isEmpty())
                    <div class="mt-4 flex flex-col items-center gap-4 rounded-2xl bg-ink-50 p-6 text-center ring-1 ring-ink-100 sm:flex-row sm:text-left">
                        <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-accent-500 text-white shadow-[0_8px_20px_-8px_rgb(255_92_77/0.7)]"><x-lucide-circle-dot class="size-6" /></span>
                        <div>
                            <p class="font-semibold text-ink-900">Record your next meeting with the Live Studio</p>
                            <p class="mt-0.5 text-sm text-ink-600">Press <strong>Record</strong> in a meeting. The video is saved on your computer, and it's listed here so you can tell which file is which.</p>
                        </div>
                    </div>
                @else
                    {{-- each recording saved on a computer: its picture when its file is on this one, a warning when it is not --}}
                    {{-- small cards, as many across as fit: two rows of 2 (4), of 3 (6) or of 4 (8) --}}
                    <div x-data="recentRecordings(@js($recordingFiles))" x-init="start()" class="@container">
                        <div x-show="asking.length" x-cloak class="mt-4 flex items-center gap-3 rounded-xl bg-brand-50 px-3 py-2 text-sm text-ink-700 ring-1 ring-brand-100" data-files-ask>
                            <x-lucide-folder-lock class="size-4 shrink-0 text-brand-700" />
                            <p class="flex-1">Your browser needs your OK before LemonJuice can show your recordings from “<span x-text="asking.length ? asking[0].name : ''"></span>”.</p>
                            <button type="button" class="btn btn-primary btn-sm shrink-0" x-on:click="allow()" data-files-allow><x-lucide-folder-open class="size-4" /> Allow</button>
                        </div>
                        <div class="mt-4 grid grid-cols-2 gap-3 @min-[36rem]:grid-cols-3 @min-[56rem]:grid-cols-4" data-rec-grid>
                            @foreach ($recordings as $rec)
                                @php($local = $rec->status === 'local')
                                <div class="group relative overflow-hidden rounded-xl ring-1 ring-ink-100 transition hover:shadow-lift has-[a:focus-visible]:ring-2 has-[a:focus-visible]:ring-brand-500 @max-[36rem]:nth-[n+5]:hidden @max-[56rem]:nth-[n+7]:hidden" data-rec-card="{{ $rec->id }}" @if ($local) :data-file="state({{ $rec->id }})" @endif>
                                    <div class="relative aspect-video overflow-hidden bg-ink-900">
                                        @if ($local)
                                            <template x-if="pic({{ $rec->id }})">
                                                <img :src="pic({{ $rec->id }})" alt="" class="absolute inset-0 size-full object-cover transition duration-300 group-hover:scale-[1.03]" data-rec-picture>
                                            </template>
                                            <template x-if="lost({{ $rec->id }})">
                                                <div class="absolute inset-0 flex flex-col items-center justify-center gap-1.5 bg-[repeating-linear-gradient(135deg,#fef3c7_0_10px,#fffbeb_10px_20px)] px-2 text-center" data-rec-missing>
                                                    <span class="grid size-8 place-items-center rounded-full bg-amber-400 text-amber-950 ring-4 ring-amber-200/70 @max-[30rem]:hidden"><x-lucide-triangle-alert class="size-4" /></span>
                                                    <p class="text-xs font-bold text-amber-950" x-text="files[{{ $rec->id }}].known ? 'File not found' : 'Not on this computer'"></p>
                                                    <button type="button" class="btn btn-light btn-sm relative z-10 shadow-soft" x-on:click="findFile({{ $rec->id }})" data-find-file><x-lucide-folder-search class="size-3.5" /> Find it</button>
                                                </div>
                                            </template>
                                            <div x-show="!pic({{ $rec->id }}) && !lost({{ $rec->id }})" class="grid size-full place-items-center text-ink-400" :class="busy({{ $rec->id }}) && 'animate-pulse'">
                                                <x-lucide-folder-lock x-show="state({{ $rec->id }}) === 'permission'" x-cloak class="size-8" />
                                                <x-lucide-clapperboard x-show="state({{ $rec->id }}) !== 'permission'" class="size-8" />
                                            </div>
                                        @elseif ($rec->media?->thumbPath)
                                            <img src="{{ route('media.file', ['id' => $rec->mediaId, 'thumb' => 1]) }}" alt="" class="size-full object-cover" loading="lazy">
                                        @else
                                            <div class="grid size-full place-items-center text-ink-400"><x-lucide-clapperboard class="size-8" /></div>
                                        @endif
                                        <span @if ($local) x-show="!lost({{ $rec->id }})" @endif class="absolute right-1.5 bottom-1.5 rounded-md bg-ink-950/80 px-1.5 py-0.5 text-xs font-semibold text-white">{{ $rec->durationLabel() }}</span>
                                        @if ($local)
                                            <a x-show="state({{ $rec->id }}) === 'found'" x-cloak href="{{ route('converter', ['recording' => $rec->id]) }}" class="absolute top-1.5 right-1.5 z-10 grid size-7 place-items-center rounded-lg bg-ink-900/80 text-white backdrop-blur-sm transition hover:bg-brand-600 focus-visible:outline-2 focus-visible:outline-white" title="Make smaller" aria-label="Make “{{ $rec->title }}” smaller" data-make-smaller><x-lucide-shrink class="size-3.5" /></a>
                                            <span x-show="!lost({{ $rec->id }})" class="badge absolute top-1.5 left-1.5 bg-ink-900/80 text-white backdrop-blur-sm" :title="state({{ $rec->id }}) === 'found' ? 'On this computer' : 'On your computer'"><x-lucide-hard-drive class="size-3.5" /> <span class="@max-[30rem]:sr-only" x-text="state({{ $rec->id }}) === 'found' ? 'On this computer' : 'On your computer'">On your computer</span></span>
                                        @elseif ($rec->status !== 'ready')
                                            <span class="absolute top-1.5 left-1.5"><x-ui.badge color="amber">{{ ucfirst($rec->status) }}</x-ui.badge></span>
                                        @endif
                                    </div>
                                    <div class="px-2.5 py-2">
                                        <p class="truncate text-sm font-semibold text-ink-900 group-hover:text-brand-700"><a href="{{ route('recordings.show', $rec->id) }}" title="{{ $rec->title }}" class="after:absolute after:inset-0 focus-visible:outline-none">{{ $rec->title }}</a></p>
                                        <p class="truncate text-xs text-ink-500">{{ $rec->created_at->format('M j, Y · g:i A') }}</p>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </x-ui.card>

            {{-- Recent meetings --}}
            @if ($recentSessions->isNotEmpty())
                <x-ui.card padding="p-0">
                    <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Recent meetings and webinars</h2>
                    <ul class="mt-2">
                        @foreach ($recentSessions as $session)
                            <li class="flex items-center justify-between gap-4 border-b border-ink-100 px-5 py-3 last:border-0 sm:px-6">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-ink-900">{{ $session->room?->title ?? 'Meeting' }}</p>
                                    <p class="text-xs text-ink-500">{{ $session->startedAt->format('M j · g:i A') }} · {{ $session->minutes() }} min · {{ $session->peakPeople }} {{ \Illuminate\Support\Str::plural('person', $session->peakPeople) }}</p>
                                </div>
                                @if ($session->room && $session->room->delete_status === 'active')
                                    <a href="{{ route('room', $session->room->code) }}" class="btn btn-ghost btn-sm shrink-0">Reopen</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif
        </div>

        {{-- Plan & usage --}}
        <div class="space-y-6">
            <x-ui.card>
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">{{ $inTeam ? 'The team’s plan' : 'Your plan' }}</p>
                        <p class="mt-1 text-2xl font-extrabold text-ink-900">{{ $plan['name'] }}</p>
                    </div>
                    <x-ui.badge :color="$plan['key'] === 'free' ? 'gray' : 'success'">{{ $plan['unlimited'] ? 'No limits' : ($plan['key'] === 'free' ? 'Free forever' : 'Active') }}</x-ui.badge>
                </div>
                @if ($user->planEndsAt())
                    <p class="mt-1 text-sm text-ink-600">Paid until {{ $user->planEndsAt()->format('F j, Y') }}</p>
                @endif

                <dl class="mt-5 space-y-3 text-sm">
                    <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-ink-600"><x-lucide-users class="size-4" /> People per meeting</dt><dd class="font-bold text-ink-900">{{ $plan['maxParticipants'] }}</dd></div>
                    <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-ink-600"><x-lucide-timer class="size-4" /> Each meeting</dt><dd class="font-bold text-ink-900">{{ Plans::meetingLengthLabel($plan['maxMeetingMinutes']) }}</dd></div>
                    <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-ink-600"><x-lucide-hourglass class="size-4" /> Webinar time</dt><dd class="font-bold text-ink-900">{{ $summary['webinar']['left'] > 0 ? Plans::minutesLabel($summary['webinar']['left']) . ' left' : 'None' }}</dd></div>
                </dl>

                <div class="mt-5 space-y-4">
                    @if ($summary['meeting']['cap'] !== null)
                        <div>
                            <div class="flex items-center justify-between text-sm"><span class="font-semibold text-ink-800">Minutes this month</span><span class="text-ink-600">{{ number_format($summary['meeting']['used']) }} / {{ number_format($summary['meeting']['cap']) }}</span></div>
                            <div class="mt-1.5 h-2 rounded-full bg-ink-100"><div class="h-2 rounded-full {{ $summary['meeting']['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $summary['meeting']['percent']) }}%"></div></div>
                            <p class="mt-1 text-xs text-ink-500">New minutes on {{ $summary['periodEnd']->format('M j') }}.</p>
                        </div>
                    @endif
                    <div>
                        <div class="flex items-center justify-between text-sm"><span class="font-semibold text-ink-800">Storage</span><span class="text-ink-600">{{ MediaStorage::humanBytes($summary['storage']['used']) }} / {{ Plans::storageLabel($summary['storage']['planMb'] + $summary['storage']['boostMb']) }}</span></div>
                        <div class="mt-1.5 h-2 rounded-full bg-ink-100"><div class="h-2 rounded-full {{ $summary['storage']['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $summary['storage']['percent']) }}%"></div></div>
                    </div>
                </div>

                @if ($inTeam)
                    {{-- buying stays with the account's owner --}}
                @elseif ($plan['key'] === 'free')
                    <x-ui.button :href="route('billing.index') . '#plans'" variant="primary" class="mt-5 w-full" icon="sparkles">
                        Get {{ Plans::get('starter')['name'] }}: {{ \App\Support\Currency::price(Plans::get('starter')) }}/month
                    </x-ui.button>
                @elseif ($summary['webinar']['enabled'])
                    <x-ui.button :href="route('billing.index') . '#webinar-time'" variant="light" class="mt-5 w-full" icon="hourglass">
                        Buy webinar time
                    </x-ui.button>
                @endif
            </x-ui.card>

            <div class="relative overflow-hidden rounded-3xl bg-ink-900 p-6 text-white">
                <div class="absolute -right-8 -bottom-8 size-32 rounded-full bg-lemon-400/25 blur-2xl"></div>
                <span class="inline-flex items-center gap-2 rounded-full bg-lemon-400 px-2.5 py-1 text-xs font-bold text-ink-950"><x-lucide-wand-sparkles class="size-3.5" /> Studio tip</span>
                <p class="mt-3 font-bold">Make every meeting look like a show</p>
                <p class="mt-1 text-sm text-white/75">Open <strong>Studio</strong> in a meeting to add your logo, lower thirds, frames, music and sound effects — live, for everyone.</p>
                @unless ($inTeam)
                    <a href="{{ route('settings.index') }}#brand" class="mt-4 inline-flex items-center gap-1 text-sm font-bold text-white hover:underline">Set up your brand <x-lucide-arrow-right class="size-4" /></a>
                @endunless
            </div>
        </div>
    </div>
    <x-slot:scripts>
        <script src="{{ MediaStorage::versioned('meet-app/js/meet-rec-files.js') }}"></script>
        <script>
            /**
             * A meeting live on Facebook or YouTube: its newest comments (not the ones with a banned word),
             * asked for every 8 seconds while the tab is open, as the meeting's Comments tab does.
             */
            window.liveComments = function (url) {
                return {
                    latest: [],
                    count: 0,
                    watching: 0,
                    after: 0,
                    start() {
                        this.read();
                        setInterval(() => document.visibilityState === 'visible' && this.read(), 8000);
                    },
                    async read() {
                        try {
                            const r = await fetch(url + '?after=' + this.after, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                            const d = (await r.json()).data;
                            if (!d) return;
                            const fresh = d.comments || [];
                            if (fresh.length) this.after = fresh[fresh.length - 1].id;
                            this.count += fresh.length;
                            this.latest = this.latest.concat(fresh.filter((c) => !c.hidden)).slice(-4);
                            this.watching = (d.viewers || []).reduce((n, v) => n + (v.now || 0), 0);
                        } catch (e) { /* asked again in a while */ }
                    },
                };
            };

            /**
             * The dashboard's recent recordings: each one saved on a computer is
             * looked for on this one (meet-rec-files.js; Chrome and Edge). Found:
             * a picture of it. Not found: a warning in its place, and Find it.
             * While the browser waits for the person's OK: a note with Allow.
             */
            window.recentRecordings = function (rows) {
                const Files = window.MeetlyRecFiles;
                return {
                    rows,
                    files: {},
                    asking: [],
                    looking: false,
                    canLook: !!(Files && Files.supported),
                    start() {
                        this.look();
                        document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && this.look());
                    },
                    async look() {
                        if (!this.canLook || this.looking) return;
                        this.looking = true;
                        try {
                            await Files.check(this.rows, this.files, { asking: (list) => (this.asking = list) });
                        } finally {
                            this.looking = false;
                        }
                    },
                    state(id) {
                        if (!this.canLook) return 'unchecked';
                        return this.files[id] ? this.files[id].state : 'checking';
                    },
                    pic(id) {
                        const f = this.files[id];
                        return f && f.state !== 'missing' && f.thumb ? f.thumb : '';
                    },
                    lost(id) {
                        return this.state(id) === 'missing';
                    },
                    busy(id) {
                        const f = this.files[id];
                        return this.state(id) === 'checking' || (!!f && f.state === 'found' && f.thumb === null);
                    },
                    async allow() {
                        await Files.allow();
                        this.look();
                    },
                    async findFile(id) {
                        try {
                            const name = await Files.pick(this.rows.find((r) => r.id === id), this.files);
                            if (!name) return;
                            this.asking = await Files.asking();
                            window.Meetly.toast('Found: ' + name);
                        } catch (e) {
                            window.Meetly.toast(e.message, 'error');
                        }
                    },
                };
            };
        </script>
    </x-slot:scripts>
</x-layouts.app>
