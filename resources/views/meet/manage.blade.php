{{-- One meeting (/meetings/{room}, MeetingManageController@show): People (who registered, who came in, CSV exports),
     the join form builder (questions of every type, headings and text, phone, intro, thank-you link, a live preview),
     the e-mails (confirmation, reminders at preset or custom times, after the meeting: each in the host's own words with
     merge fields, a preview and a test to themself), certificates of attendance, the webhook and the files shared in its chat;
     a repeating one's dates; a pre-recorded webinar's Auto-pilot (meet.partials.autopilot); AI notes of each run (meet.partials.manage-notes).
     The join form, contacts, e-mails, certificates and polls (a pre-recorded webinar: Auto-pilot) are also the steps of setting it up before it starts (MeetSetup):
     a bar on top of each (meet.partials.setup-steps), "Save & next", and the end under the last (meet.partials.setup-done).
     $frame (?frame=1&step=…): that step alone, in the window over the start screen (meet-ui.js). The page tells the window which step
     it shows and what each holds, keeps its forms coming back to it, and opens links to other pages in a new tab. --}}
@php
    use App\Services\Meet\MeetEmails;
    use App\Services\Meet\MeetJoinForms;
    use App\Services\Media\MediaStorage;
    $area = $room->isWebinar() ? 'webinars' : 'meetings';
    $what = $room->isWebinar() ? 'webinar' : 'meeting';
    $tabs = ['report' => ['Report', 'chart-column'], 'people' => ['People', 'users-round']]
        + ($repeat ? ['dates' => ['Dates', 'repeat']] : [])
        + ['form' => ['Join form', 'clipboard-list'], 'crm' => ['Contacts', 'contact-round'], 'emails' => ['E-mails & reminders', 'mail'], 'certificates' => ['Certificates', 'award'], 'polls' => ['Polls & Q&A', 'vote']]
        + ($room->isRecordedWebinar() ? [] : ['notes' => ['AI notes', 'notebook-pen']])
        + ['share' => ['Share & embed', 'code-xml'], 'webhook' => ['Webhook', 'webhook'], 'files' => ['Shared files', 'paperclip']];
    if ($autopilot !== null) {
        // where a live one has its polls: the last step of setting it up (MeetSetup)
        $at = array_search('certificates', array_keys($tabs), true) + 1;
        $tabs = array_slice($tabs, 0, $at, true) + ['autopilot' => ['Auto-pilot', 'wand-sparkles']] + array_slice($tabs, $at, null, true);
    }
    $embedCode = '<iframe src="' . route('room.embed', $room->code) . '" title="' . e($room->title) . '" width="100%" height="720" style="border:0;border-radius:12px;max-width:1280px" allow="autoplay; fullscreen; camera; microphone; display-capture; clipboard-write" allowfullscreen></iframe>';
    $scheduled = $room->scheduledAt !== null;
    // the step after one, for its "Save & next" (null: the last step)
    $setupKeys = array_keys($setup);
    $setupNext = fn (string $here) => in_array($here, $setupKeys, true) ? ($setupKeys[array_search($here, $setupKeys, true) + 1] ?? null) : null;
    $formErrors = $errors->getBag('form');
    $emailErrors = $errors->getBag('emails');
    $hookErrors = $errors->getBag('webhook');
    $certTab = $errors->getBag('certificates')->any() || $errors->getBag('certificate')->any();
    $firstTab = $errors->getBag('polls')->any() ? 'polls' : ($formErrors->any() ? 'form' : ($emailErrors->any() ? 'emails' : ($hookErrors->any() ? 'webhook' : ($certTab ? 'certificates' : ($frame ?? ($report['ran'] ? 'report' : array_key_first($setup)))))));
    if ($errors->getBag('crm')->any()) {
        $firstTab = 'crm';
    }
    $oldForm = $formErrors->any() ? [
        'enabled' => (bool) old('enabled'),
        'intro' => (string) old('intro', ''),
        'phone' => (string) old('phone', 'off'),
        'fields' => array_values(array_map(fn ($f) => [
            'id' => (string) ($f['id'] ?? ''), 'label' => (string) ($f['label'] ?? ''), 'type' => (string) ($f['type'] ?? 'text'), 'required' => ! empty($f['required']),
            'optionsText' => (string) ($f['options'] ?? ''), 'help' => (string) ($f['help'] ?? ''), 'placeholder' => (string) ($f['placeholder'] ?? ''),
        ], array_filter((array) old('fields', []), 'is_array'))),
        'redirectUrl' => (string) old('redirectUrl', ''),
    ] : null;
    $formState = $oldForm ?? $form;

    // the e-mails as the editors show them: the host's own words, else the standard text
    $texts = fn (string $kind, ?array $custom) => ['subject' => $custom['subject'] ?? $emailDefaults[$kind]['subject'], 'body' => $custom['body'] ?? $emailDefaults[$kind]['body']];
    $after = fn (string $kind, array $saved) => ['on' => (bool) $saved['on'], 'hours' => (int) $saved['hours']] + $texts($kind, $saved);
    if ($emailErrors->any()) {
        $oldAfter = fn (string $kind) => ['on' => (bool) old($kind . '.on'), 'hours' => (int) old($kind . '.hours', 24), 'subject' => (string) old($kind . '.subject', ''), 'body' => (string) old($kind . '.body', '')];
        $emailState = [
            'confirmation' => ['subject' => (string) old('confirmation.subject', ''), 'body' => (string) old('confirmation.body', '')],
            'reminders' => array_values(array_map(fn ($r) => ['minutes' => (int) ($r['minutes'] ?? 60), 'subject' => (string) ($r['subject'] ?? ''), 'body' => (string) ($r['body'] ?? '')], array_filter((array) old('reminders', []), 'is_array'))),
            'thanks' => $oldAfter('thanks'),
            'missed' => $oldAfter('missed'),
        ];
    } else {
        $customReminders = collect($emails['reminders'])->keyBy('minutes');
        $emailState = [
            'confirmation' => $texts('confirmation', $emails['confirmation']),
            'reminders' => array_map(fn (int $minutes) => ['minutes' => $minutes] + $texts('reminder', $customReminders[$minutes] ?? null), $reminders['offsets']),
            'thanks' => $after('thanks', $emails['thanks']),
            'missed' => $after('missed', $emails['missed']),
        ];
    }
    $typeIcons = ['text' => 'type', 'textarea' => 'align-left', 'email' => 'at-sign', 'phone' => 'phone', 'number' => 'hash', 'url' => 'globe', 'date' => 'calendar', 'select' => 'square-chevron-down', 'radio' => 'circle-dot', 'checkboxes' => 'list-checks', 'checkbox' => 'square-check', 'heading' => 'heading', 'info' => 'pilcrow'];
@endphp
<x-layouts.app :bare="$frame !== null" :area="$area" :title="$room->title" :heading="$room->title" :subheading="new \Illuminate\Support\HtmlString(e(($whenLabel ? ($repeat ? 'Next: ' : '') . $whenLabel . ' (Philippine time) · ' : '') . ($repeat ? $repeat['label'] . ' · ' : '')) . '<span class=whitespace-nowrap>' . e($room->prettyCode()) . '</span>')">
    <x-slot:actions>
        <a href="{{ route($area . '.index') }}" class="btn btn-ghost"><x-lucide-arrow-left class="size-4" /> {{ ucfirst($area) }}</a>
        <button type="button" class="btn btn-light" x-on:click="Meetly.copy(@js($room->joinUrl()), 'Invite link copied')"><x-lucide-link class="size-4" /> Copy link</button>
        <a href="{{ route('room', $room->code) }}" class="btn btn-primary">Start <x-lucide-arrow-right class="size-4" /></a>
    </x-slot:actions>

    <div @class(['grid grid-cols-1 gap-6', 'lg:grid-cols-[230px_minmax(0,1fr)]' => $frame === null, 'mx-auto max-w-5xl' => $frame !== null])
        x-data="{ tab: @js($firstTab) }"
        @if ($frame !== null)
            x-init="meetlySetupWindow(tab); $watch('tab', (t) => meetlySetupWindow(t))"
        @else
            x-init="if (@js(array_keys($tabs)).includes(location.hash.slice(1))) tab = location.hash.slice(1)"
        @endif>
        <nav @class(['-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:px-0', 'hidden' => $frame !== null]) aria-label="Meeting sections">
            @foreach ($tabs as $key => [$label, $icon])
                <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'" data-tab="{{ $key }}"
                    class="flex shrink-0 items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition"
                    :class="tab === '{{ $key }}' ? 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900'">
                    <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                </a>
            @endforeach
        </nav>

        <div class="min-w-0">
            {{-- Report: how it went (App\Services\Meet\MeetReport) --}}
            @php($rp = $report['people'])
            @php($re = $report['engagement'])
            <section id="report" x-show="tab === 'report'" x-cloak class="scroll-mt-24 space-y-6">
                @if (! $report['ran'])
                    <x-ui.card>
                        <div class="flex items-start gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-chart-column class="size-5" /></span>
                            <div>
                                <h2 class="text-base font-bold text-ink-900">The report fills in once the {{ $what }} runs</h2>
                                <p class="mt-1 text-sm text-ink-600">How many came and watched at once, for how long, the chat, raised hands, product clicks and your live videos on Facebook and YouTube.@if ($rp['registered']) {{ number_format($rp['registered']) }} {{ $rp['registered'] === 1 ? 'person has' : 'people have' }} registered so far.@endif</p>
                            </div>
                        </div>
                    </x-ui.card>
                @else
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        @foreach ([
                            ['Came in', number_format($rp['visits']), $rp['registered'] ? number_format($rp['came']) . ' of ' . number_format($rp['registered']) . ' registered' . ($rp['rate'] !== null ? ' (' . $rp['rate'] . '%)' : '') : 'Guests, not counting hosts', 'users-round'],
                            ['At the same time', number_format($rp['peak']), 'The most at once', 'eye'],
                            ['Watched', number_format($rp['minutes']) . ' min', 'About ' . number_format($rp['averageMinutes']) . ' min each', 'clock'],
                            ['Took part', number_format($re['interacted']), 'Chatted, raised a hand or clicked', 'hand'],
                        ] as [$label, $value, $sub, $icon])
                            <x-ui.card padding="p-4">
                                <p class="flex items-center gap-1.5 text-xs font-semibold text-ink-500"><x-dynamic-component :component="'lucide-' . $icon" class="size-3.5" /> {{ $label }}</p>
                                <p class="mt-1 text-2xl font-extrabold text-ink-900 tabular-nums">{{ $value }}</p>
                                <p class="mt-0.5 text-xs text-ink-500">{{ $sub }}</p>
                            </x-ui.card>
                        @endforeach
                    </div>

                    <x-ui.card>
                        <h2 class="text-base font-bold text-ink-900">What people did</h2>
                        <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-3">
                            @foreach ([
                                ['Chat messages', $re['chat'], $re['chatters'] ? 'From ' . number_format($re['chatters']) . ' ' . ($re['chatters'] === 1 ? 'person' : 'people') : null],
                                ['Raised hands', $re['hands'], null],
                                ['Files shared', $re['files'], null],
                                ['Live video comments', $re['social'], 'Facebook, YouTube'],
                                ['Product clicks', $re['clicks'], null],
                                ['Asked for a product by its code', $re['codes'], null],
                            ] as [$label, $value, $sub])
                                <div>
                                    <dt class="text-xs font-semibold text-ink-500">{{ $label }}</dt>
                                    <dd class="mt-0.5 text-xl font-extrabold text-ink-900 tabular-nums">{{ number_format($value) }}</dd>
                                    @if ($sub)<dd class="text-xs text-ink-500">{{ $sub }}</dd>@endif
                                </div>
                            @endforeach
                        </dl>
                    </x-ui.card>

                    @if ($report['streams'])
                        <x-ui.card padding="p-0">
                            <div class="border-b border-ink-100 px-5 py-4">
                                <h2 class="text-base font-bold text-ink-900">Live videos</h2>
                                <p class="text-sm text-ink-600">Where it went live, the most viewers at once on each, and their comments.</p>
                            </div>
                            <div class="divide-y divide-ink-100">
                                @foreach ($report['streams'] as $s)
                                    <div class="px-5 py-4">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="font-semibold text-ink-900">{{ $s['title'] ?: 'Live video' }}</p>
                                            <p class="text-xs text-ink-500">{{ $s['started'] }} · {{ number_format($s['minutes']) }} min @if ($s['status'] === 'live')<x-ui.badge color="red">Live now</x-ui.badge>@endif</p>
                                        </div>
                                        <div class="mt-3 grid gap-2 sm:grid-cols-2">
                                            @foreach ($s['places'] as $place)
                                                <div class="flex items-center justify-between gap-3 rounded-xl bg-ink-50 px-3.5 py-2.5 text-sm">
                                                    <span class="min-w-0 truncate"><span class="font-semibold text-ink-900">{{ $place['name'] }}</span> <span class="text-ink-500">· {{ $place['platform'] }}</span></span>
                                                    <span class="shrink-0 text-ink-700 tabular-nums"><b>{{ number_format($place['peak']) }}</b> at most · <b>{{ number_format($place['comments']) }}</b> comments</span>
                                                </div>
                                            @endforeach
                                        </div>
                                        @if ($s['codes'])<p class="mt-2 text-xs text-ink-500">{{ number_format($s['codes']) }} {{ $s['codes'] === 1 ? 'comment' : 'comments' }} asked for a product by its code.</p>@endif
                                    </div>
                                @endforeach
                            </div>
                        </x-ui.card>
                    @endif

                    @if ($report['products'])
                        <x-ui.card padding="p-0">
                            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-ink-100 px-5 py-4">
                                <div class="min-w-0">
                                    <h2 class="text-base font-bold text-ink-900">Products</h2>
                                    <p class="text-sm text-ink-600">Clicks on the products you showed, and who clicked or typed the code when LemonJuice knows them (from the join form or the meeting).</p>
                                </div>
                                <a href="{{ route('products.reports', ['room' => $room->id, 'range' => 'all']) }}" class="btn btn-light btn-sm" data-product-report-link><x-lucide-chart-column class="size-3.5" /> Charts and who clicked</a>
                            </div>
                            <div class="divide-y divide-ink-100">
                                @php($sourceNames = ['stage' => 'in the meeting', 'watch' => 'webinar video', 'popup' => 'chat answer', 'email' => 'e-mail', 'chat' => 'chat', 'youtube' => 'YouTube', 'facebook' => 'Facebook', 'page' => 'page', 'link' => 'shared link'])
                                @foreach ($report['products'] as $prod)
                                    <div class="px-5 py-4" x-data="{ open: false }">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="font-semibold text-ink-900">{{ $prod['name'] }} @if ($prod['code'])<span class="ml-1 rounded-md bg-ink-50 px-1.5 py-0.5 font-mono text-xs text-ink-600">{{ $prod['code'] }}</span>@endif</p>
                                            <p class="text-sm text-ink-700 tabular-nums"><b>{{ number_format($prod['clicks']) }}</b> {{ $prod['clicks'] === 1 ? 'click' : 'clicks' }} · <b>{{ number_format($prod['people']) }}</b> {{ $prod['people'] === 1 ? 'person' : 'people' }} · <b>{{ number_format($prod['codes']) }}</b> by code</p>
                                        </div>
                                        @if ($prod['sources'])
                                            <p class="mt-1 text-xs text-ink-500">From: {{ collect($prod['sources'])->map(fn ($n, $src) => ($sourceNames[$src] ?? $src) . ' ' . $n)->join(', ') }}</p>
                                        @endif
                                        @if ($prod['clickers'])
                                            <button type="button" class="mt-2 text-xs font-semibold text-brand-700 hover:underline" x-on:click="open = !open" x-text="open ? 'Hide who' : 'Who ({{ count($prod['clickers']) }})'">Who</button>
                                            <ul class="mt-2 space-y-1 text-sm" x-show="open" x-cloak>
                                                @foreach ($prod['clickers'] as $who)
                                                    <li class="flex flex-wrap justify-between gap-2"><span><span class="font-semibold text-ink-900">{{ $who['name'] }}</span>@if ($who['email'] && $who['email'] !== $who['name']) <span class="text-ink-500">{{ $who['email'] }}</span>@endif</span><span class="text-xs text-ink-500">{{ $who['source'] }} · {{ $who['at'] }}</span></li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </x-ui.card>
                    @endif

                    <x-ui.card padding="p-0">
                        <div class="border-b border-ink-100 px-5 py-4">
                            <h2 class="text-base font-bold text-ink-900">Each time it ran</h2>
                            <p class="text-sm text-ink-600">Philippine time. Guests only, not counting hosts.</p>
                        </div>
                        <div class="relative overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="bg-ink-50 text-xs font-semibold text-ink-500"><tr><th class="px-5 py-2.5">Started</th><th class="px-3 py-2.5 text-right">Minutes</th><th class="px-3 py-2.5 text-right">Most at once</th><th class="px-3 py-2.5 text-right">Came in</th></tr></thead>
                                <tbody class="divide-y divide-ink-100">
                                    @foreach ($report['sessions'] as $run)
                                        <tr>
                                            <td class="px-5 py-3 whitespace-nowrap text-ink-800">{{ $run['started'] }} @if ($run['running'])<x-ui.badge color="success">On now</x-ui.badge>@endif</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($run['minutes']) }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums text-ink-700">{{ number_format($run['peak']) }}</td>
                                            <td class="px-3 py-3 text-right tabular-nums font-semibold text-ink-900">{{ number_format($run['people']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-ui.card>
                @endif
                @if (! empty($polls['ran']) || $polls['questionCount'] > 0)
                    <x-ui.card>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-start gap-3">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-vote class="size-5" /></span>
                                <div>
                                    <h2 class="text-base font-bold text-ink-900">Polls &amp; questions</h2>
                                    <p class="text-sm text-ink-600">{{ count($polls['ran']) }} {{ count($polls['ran']) === 1 ? 'poll' : 'polls' }} ran · {{ number_format(array_sum(array_column($polls['ran'], 'voters'))) }} answers · {{ number_format($polls['questionCount']) }} {{ $polls['questionCount'] === 1 ? 'question' : 'questions' }} asked</p>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <a href="#polls" x-on:click="tab = 'polls'" class="btn btn-light btn-sm">See results</a>
                                @if (! empty($polls['ran']))<a href="{{ route('meetings.export.polls', $room->id) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Polls CSV</a>@endif
                                @if ($polls['questionCount'] > 0)<a href="{{ route('meetings.export.questions', $room->id) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Questions CSV</a>@endif
                            </div>
                        </div>
                    </x-ui.card>
                @endif
            </section>

            {{-- People --}}
            @if ($repeat)
                {{-- Dates: a repeating one's next dates (MeetRepeats), each can be skipped or brought back --}}
                <section id="dates" x-show="tab === 'dates'" x-cloak class="scroll-mt-24 space-y-6">
                    <x-ui.card padding="p-0">
                        <div class="flex items-start gap-3 border-b border-ink-100 px-5 py-4">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-repeat class="size-5" /></span>
                            <div>
                                <h2 class="text-base font-bold text-ink-900">{{ $repeat['label'] }}</h2>
                                <p class="mt-0.5 text-sm text-ink-600">Philippine time. The link stays the same, and the reminders go before each date. To change the pattern, edit the {{ $what }}.@if ($repeat['previous']) Last one: {{ $repeat['previous'] }}.@endif</p>
                            </div>
                        </div>
                        <ul class="divide-y divide-ink-100" data-dates>
                            @foreach ($repeat['dates'] as $date)
                                <li class="flex items-center justify-between gap-3 px-5 py-3" data-date="{{ $date['date'] }}">
                                    <span class="min-w-0 text-sm {{ $date['skipped'] ? 'text-ink-500 line-through' : 'font-semibold text-ink-900' }}">
                                        {{ $date['label'] }}
                                        @if ($date['next'])<x-ui.badge color="brand" class="ml-1.5 no-underline">Next</x-ui.badge>@endif
                                        @if ($date['skipped'])<span class="ml-1.5 text-xs font-semibold text-ink-500 no-underline">Skipped</span>@endif
                                    </span>
                                    <form method="POST" action="{{ route('meetings.dates', $room->id) }}" class="shrink-0"
                                        @unless ($date['skipped']) data-confirm="Skip {{ $date['at']->copy()->timezone('Asia/Manila')->format('D, M j') }}?" data-confirm-body="No reminders go for it, and the {{ $what }} moves on to the date after." data-confirm-ok="Skip it" data-confirm-tone="primary" @endunless>
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="date" value="{{ $date['date'] }}">
                                        <input type="hidden" name="skip" value="{{ $date['skipped'] ? 0 : 1 }}">
                                        @if ($date['skipped'])
                                            <button type="submit" class="btn btn-light btn-sm"><x-lucide-undo-2 class="size-3.5" /> Bring back</button>
                                        @else
                                            <button type="submit" class="btn btn-ghost btn-sm"><x-lucide-calendar-x class="size-3.5" /> Skip</button>
                                        @endif
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </x-ui.card>
                </section>
            @endif

            <section id="people" x-show="tab === 'people'" x-cloak class="scroll-mt-24 space-y-6">
                <div class="grid grid-cols-3 gap-3">
                    <x-ui.card padding="p-4"><p class="text-xs font-semibold text-ink-500">Registered</p><p class="mt-1 text-2xl font-extrabold text-ink-900">{{ number_format($registeredCount) }}</p></x-ui.card>
                    <x-ui.card padding="p-4"><p class="text-xs font-semibold text-ink-500">Registered and came</p><p class="mt-1 text-2xl font-extrabold text-ink-900">{{ number_format($joinedCount) }}</p></x-ui.card>
                    <x-ui.card padding="p-4"><p class="text-xs font-semibold text-ink-500">Sessions</p><p class="mt-1 text-2xl font-extrabold text-ink-900">{{ number_format($sessionsCount) }}</p></x-ui.card>
                </div>

                <x-ui.card padding="p-0">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
                        <div>
                            <h2 class="text-base font-bold text-ink-900">Registrations</h2>
                            <p class="text-sm text-ink-600">From the join form{{ $room->bookingId ? ' and the booking' : '' }}. Times are Philippine time.</p>
                        </div>
                        <a href="{{ route('meetings.export.registrations', $room->id) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Export CSV</a>
                    </div>
                    @if ($registrations->isEmpty())
                        <p class="px-5 py-8 text-center text-sm text-ink-500">No one has registered yet.@if (! $form['enabled']) Switch the join form on to collect names and e-mails.@endif</p>
                    @else
                        <div class="relative overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="bg-ink-50 text-xs font-semibold text-ink-500"><tr><th class="px-5 py-2.5">Name</th><th class="px-3 py-2.5">E-mail</th><th class="px-3 py-2.5">Registered</th><th class="px-3 py-2.5">Came in</th><th class="px-3 py-2.5"><span class="sr-only">Actions</span></th></tr></thead>
                                <tbody class="divide-y divide-ink-100">
                                    @foreach ($registrations as $r)
                                        <tr x-data="{ open: false }" class="align-top">
                                            <td class="px-5 py-3">
                                                <p class="font-semibold text-ink-900">{{ $r->name }}</p>
                                                @if ($r->phone)<p class="text-xs text-ink-500">{{ $r->phone }}</p>@endif
                                                @if ($r->answerList())
                                                    <button type="button" class="mt-1 text-xs font-semibold text-brand-700 hover:underline" x-on:click="open = !open" x-text="open ? 'Hide answers' : 'Answers'">Answers</button>
                                                    <dl class="mt-2 space-y-1 text-xs" x-show="open" x-cloak>
                                                        @foreach ($r->answerList() as $q => $a)
                                                            <div><dt class="font-semibold text-ink-600">{{ $q }}</dt><dd class="whitespace-pre-line text-ink-800">{{ $a !== '' ? $a : '—' }}</dd></div>
                                                        @endforeach
                                                    </dl>
                                                @endif
                                            </td>
                                            <td class="px-3 py-3 text-ink-700">{{ $r->email }}</td>
                                            <td class="px-3 py-3 whitespace-nowrap text-ink-600">{{ $r->created_at?->timezone('Asia/Manila')->format('M j, g:i A') }}</td>
                                            <td class="px-3 py-3 whitespace-nowrap">
                                                @if ($r->joinedAt)<x-ui.badge color="success"><x-lucide-check class="size-3" /> {{ $r->joinedAt->timezone('Asia/Manila')->format('M j, g:i A') }}</x-ui.badge>@else<span class="text-ink-500">Not yet</span>@endif
                                            </td>
                                            <td class="px-3 py-3 text-right">
                                                <form method="POST" action="{{ route('meetings.registrations.cancel', [$room->id, $r->id]) }}" data-confirm="Take {{ $r->name }} off the list?" data-confirm-body="Their personal link will stop working." data-confirm-ok="Remove">
                                                    @csrf @method('DELETE')
                                                    <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50" aria-label="Remove {{ $r->name }}"><x-lucide-user-x class="size-3.5" /></button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($registeredCount > $registrations->count())<p class="border-t border-ink-100 px-5 py-3 text-xs text-ink-500">Showing the latest {{ $registrations->count() }}. The CSV has all {{ number_format($registeredCount) }}.</p>@endif
                    @endif
                </x-ui.card>

                <x-ui.card padding="p-0">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
                        <div>
                            <h2 class="text-base font-bold text-ink-900">Who came in</h2>
                            <p class="text-sm text-ink-600">Everyone who joined, newest session first, with their time in the room.</p>
                        </div>
                        <a href="{{ route('meetings.export.attendance', $room->id) }}" class="btn btn-light btn-sm"><x-lucide-download class="size-3.5" /> Export CSV</a>
                    </div>
                    @if ($attendance === [])
                        <p class="px-5 py-8 text-center text-sm text-ink-500">Nobody has joined this meeting yet.</p>
                    @else
                        <div class="relative overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="bg-ink-50 text-xs font-semibold text-ink-500"><tr><th class="px-5 py-2.5">Name</th><th class="px-3 py-2.5">Session</th><th class="px-3 py-2.5">Came in</th><th class="px-3 py-2.5">Left</th><th class="px-3 py-2.5 text-right">Minutes</th></tr></thead>
                                <tbody class="divide-y divide-ink-100">
                                    @foreach ($attendance as $a)
                                        <tr>
                                            <td class="px-5 py-3"><p class="font-semibold text-ink-900">{{ $a['name'] }} @if ($a['role'] !== 'Guest')<span class="text-xs font-semibold text-ink-500">· {{ $a['role'] }}</span>@endif</p>@if ($a['email'])<p class="text-xs text-ink-500">{{ $a['email'] }}</p>@endif</td>
                                            <td class="px-3 py-3 whitespace-nowrap text-ink-600">{{ $a['session'] }}</td>
                                            <td class="px-3 py-3 whitespace-nowrap text-ink-600">{{ $a['joined'] }}</td>
                                            <td class="px-3 py-3 whitespace-nowrap text-ink-600">{{ $a['left'] ?? $a['status'] }}</td>
                                            <td class="px-3 py-3 text-right font-semibold text-ink-900 tabular-nums">{{ $a['minutes'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-ui.card>

                {{-- one run along its timeline, then the people in the owner's contacts: each visit, how long, what they
                     clicked (meet.partials.people-timeline, meet.partials.people-involvement) --}}
                @include('meet.partials.people-timeline')
                @include('meet.partials.people-involvement')
            </section>

            {{-- Join form: the builder, with a live preview of what guests see --}}
            <section id="form" x-show="tab === 'form'" x-cloak class="scroll-mt-24 space-y-6">
                @include('meet.partials.setup-steps', ['here' => 'form'])
                <x-ui.card>
                    <form method="POST" action="{{ route('meetings.join-form', $room->id) }}" class="space-y-6"
                        x-data="joinFormBuilder(@js($formState), {{ MeetJoinForms::MAX_FIELDS }})">
                        @csrf @method('PUT')
                        @if ($formErrors->any())
                            <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert"><ul class="list-disc pl-5">@foreach ($formErrors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
                        @endif

                        <label class="flex items-start gap-3 rounded-2xl bg-brand-50 p-4 ring-1 ring-brand-100">
                            <input type="checkbox" name="enabled" value="1" class="checkbox mt-0.5" x-model="form.enabled">
                            <span class="text-sm">
                                <span class="font-bold text-ink-900">Ask guests to fill in a form before they join</span>
                                <span class="block text-ink-600">
                                    @if ($scheduled)
                                        People register ahead at your link, get their own link by e-mail and the reminders you set in <a href="#emails" x-on:click="tab = 'emails'" class="font-semibold text-brand-700 hover:underline">E-mails &amp; reminders</a>.
                                    @else
                                        This {{ $what }} has no date, so people fill it in right before they come in. Set a date to send reminders and use a thank-you link.
                                    @endif
                                </span>
                            </span>
                        </label>

                        <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_300px]">
                            <div class="min-w-0 space-y-6">
                                <div>
                                    <label for="jf-intro" class="field-label">A line above the form <span class="font-normal text-ink-500">(optional)</span></label>
                                    <textarea id="jf-intro" name="intro" rows="2" maxlength="300" class="field" x-model="form.intro" placeholder="e.g. Tell us a little about you so we can make the session useful."></textarea>
                                </div>

                                <div>
                                    <div class="flex flex-wrap items-end justify-between gap-2">
                                        <div>
                                            <p class="field-label mb-0">Questions</p>
                                            <p class="field-hint mt-0.5">Name and e-mail are always asked. Drag <x-lucide-grip-vertical class="inline size-3.5" /> or use the arrows to change the order.</p>
                                        </div>
                                        <button type="button" class="btn btn-light btn-sm xl:hidden" x-on:click="showPreview = !showPreview" :aria-expanded="showPreview"><x-lucide-eye class="size-3.5" /> <span x-text="showPreview ? 'Hide preview' : 'Preview'">Preview</span></button>
                                    </div>
                                    <div class="mt-3 mb-3 flex flex-wrap items-center gap-3 rounded-xl bg-ink-50 p-3 ring-1 ring-ink-100">
                                        <span class="text-sm font-semibold text-ink-800">Mobile number</span>
                                        @foreach (MeetJoinForms::PHONE as $value => $label)
                                            <label class="inline-flex items-center gap-1.5 text-sm text-ink-700"><input type="radio" name="phone" value="{{ $value }}" class="radio" x-model="form.phone"> {{ $label }}</label>
                                        @endforeach
                                    </div>

                                    <div class="space-y-3">
                                        <template x-for="(field, i) in form.fields" :key="field.id">
                                            <div class="rounded-2xl bg-white p-4 ring-1 transition" :class="dragFrom === i ? 'opacity-50 ring-brand-300' : 'ring-ink-200'"
                                                :draggable="dragReady === i" x-on:dragstart="dragFrom = i" x-on:dragend="dragFrom = null; dragReady = null"
                                                x-on:dragover.prevent x-on:drop.prevent="dropOn(i)">
                                                <input type="hidden" :name="`fields[${i}][id]`" :value="field.id">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <button type="button" class="hidden cursor-grab rounded-lg p-1 text-ink-400 hover:bg-ink-100 hover:text-ink-700 sm:block" title="Drag to move" aria-hidden="true" tabindex="-1"
                                                        x-on:mousedown="dragReady = i" x-on:mouseup="dragReady = null"><x-lucide-grip-vertical class="size-4" /></button>
                                                    <select class="field w-auto min-w-0 flex-1 py-1.5 text-sm sm:max-w-52 sm:flex-none" :name="`fields[${i}][type]`" x-model="field.type" :aria-label="`Kind of block ${i + 1}`">
                                                        <optgroup label="Questions">
                                                            @foreach (MeetJoinForms::TYPES as $value => $label)
                                                                @continue(in_array($value, MeetJoinForms::BLOCK_TYPES, true))
                                                                <option value="{{ $value }}">{{ $label }}</option>
                                                            @endforeach
                                                        </optgroup>
                                                        <optgroup label="Not a question">
                                                            <option value="heading">Heading</option>
                                                            <option value="info">Text</option>
                                                        </optgroup>
                                                    </select>
                                                    <div class="ml-auto flex gap-0.5">
                                                        <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="move(i, -1)" :disabled="i === 0" aria-label="Move up" title="Move up"><x-lucide-arrow-up class="size-3.5" /></button>
                                                        <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="move(i, 1)" :disabled="i === form.fields.length - 1" aria-label="Move down" title="Move down"><x-lucide-arrow-down class="size-3.5" /></button>
                                                        <button type="button" class="btn btn-ghost btn-sm px-2" x-on:click="duplicate(i)" :disabled="form.fields.length >= max" aria-label="Duplicate" title="Duplicate"><x-lucide-copy class="size-3.5" /></button>
                                                        <button type="button" class="btn btn-ghost btn-sm px-2 text-red-600 hover:bg-red-50" x-on:click="remove(i)" aria-label="Delete" title="Delete"><x-lucide-trash-2 class="size-3.5" /></button>
                                                    </div>
                                                </div>

                                                <template x-if="field.type === 'info'">
                                                    <div class="mt-3">
                                                        <label class="sr-only" :for="'fq-' + field.id">Text</label>
                                                        <textarea class="field" rows="3" maxlength="1000" :id="'fq-' + field.id" :name="`fields[${i}][help]`" x-model="field.help" placeholder="A few words for your guests, e.g. what to bring or how the session works."></textarea>
                                                    </div>
                                                </template>
                                                <template x-if="field.type !== 'info'">
                                                    <div class="mt-3 space-y-3">
                                                        <div>
                                                            <label class="sr-only" :for="'fq-' + field.id" x-text="field.type === 'heading' ? 'Heading' : `Question ${i + 1}`"></label>
                                                            <input class="field font-semibold" maxlength="120" :id="'fq-' + field.id" :name="`fields[${i}][label]`" x-model="field.label"
                                                                :placeholder="field.type === 'heading' ? 'Heading, e.g. About your business' : (field.type === 'checkbox' ? 'e.g. I agree to be contacted about this event' : 'Question, e.g. Company name')">
                                                        </div>
                                                        <template x-if="isChoice(field)">
                                                            <div>
                                                                <label class="text-xs font-semibold text-ink-600" :for="'fo-' + field.id">Choices <span class="font-normal text-ink-500">(one per line)</span></label>
                                                                <textarea class="field mt-1" rows="3" maxlength="2000" :id="'fo-' + field.id" :name="`fields[${i}][options]`" x-model="field.optionsText" placeholder="One choice per line"></textarea>
                                                            </div>
                                                        </template>
                                                        <div class="grid gap-3" :class="hasPlaceholder(field) ? 'sm:grid-cols-2' : ''">
                                                            <div>
                                                                <label class="text-xs font-semibold text-ink-600" :for="'fh-' + field.id" x-text="field.type === 'heading' ? 'A line under it (optional)' : 'Help text (optional)'"></label>
                                                                <input class="field mt-1" maxlength="300" :id="'fh-' + field.id" :name="`fields[${i}][help]`" x-model="field.help" placeholder="e.g. So we can send you the slides">
                                                            </div>
                                                            <template x-if="hasPlaceholder(field)">
                                                                <div>
                                                                    <label class="text-xs font-semibold text-ink-600" :for="'fp-' + field.id">Example in the box (optional)</label>
                                                                    <input class="field mt-1" maxlength="120" :id="'fp-' + field.id" :name="`fields[${i}][placeholder]`" x-model="field.placeholder" placeholder="e.g. Acme Inc.">
                                                                </div>
                                                            </template>
                                                        </div>
                                                        <label class="inline-flex items-center gap-2 text-sm text-ink-700" x-show="!isBlock(field)">
                                                            <input type="checkbox" class="checkbox" value="1" :name="`fields[${i}][required]`" x-model="field.required" :disabled="isBlock(field)">
                                                            <span x-text="field.type === 'checkbox' ? 'Must be ticked to register' : 'Required'"></span>
                                                        </label>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>

                                    <p class="mt-3 rounded-xl bg-ink-50 p-4 text-center text-sm text-ink-500 ring-1 ring-ink-100" x-show="form.fields.length === 0">No questions yet: guests just give their name and e-mail. Add one below.</p>

                                    <div class="mt-3" x-show="form.fields.length < max">
                                        <button type="button" class="btn btn-light btn-sm" x-on:click="adding = !adding" :aria-expanded="adding"><x-lucide-plus class="size-3.5" /> Add a question</button>
                                        <div class="mt-3 grid grid-cols-2 gap-2 rounded-2xl bg-ink-50 p-3 ring-1 ring-ink-100 sm:grid-cols-3" x-show="adding" x-cloak x-transition>
                                            @foreach (MeetJoinForms::TYPES as $value => $label)
                                                <button type="button" class="flex items-center gap-2 rounded-xl bg-white px-3 py-2.5 text-left text-sm font-semibold text-ink-800 ring-1 ring-ink-200 hover:bg-brand-50 hover:ring-brand-200" x-on:click="add('{{ $value }}')">
                                                    <x-dynamic-component :component="'lucide-' . $typeIcons[$value]" class="size-4 shrink-0 text-brand-600" /> {{ $label }}
                                                </button>
                                            @endforeach
                                        </div>
                                    </div>
                                    <p class="field-hint" x-show="form.fields.length >= max" x-cloak>That’s the most a form can have ({{ MeetJoinForms::MAX_FIELDS }}).</p>
                                </div>

                                <div class="border-t border-ink-100 pt-6">
                                    <label for="jf-redirect" class="field-label">Thank-you link <span class="font-normal text-ink-500">(optional)</span></label>
                                    <input id="jf-redirect" name="redirectUrl" type="url" class="field" maxlength="500" x-model="form.redirectUrl" placeholder="https://yoursite.com/thank-you" @disabled(! $scheduled)>
                                    <p class="field-hint">After registering, people go to this page instead of ours. Not used when they register within {{ MeetJoinForms::STRAIGHT_IN_MINUTES }} minutes of the start: they go straight in.@if (! $scheduled) Needs a date and time.@endif</p>
                                </div>
                            </div>

                            {{-- Live preview --}}
                            <aside class="xl:sticky xl:top-24 xl:self-start" :class="showPreview ? '' : 'hidden xl:block'" aria-label="Preview of the form">
                                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                                    <p class="flex items-center gap-1.5 text-xs font-bold tracking-wide text-ink-500 uppercase"><x-lucide-eye class="size-3.5" /> What guests see</p>
                                    <div class="mt-3 space-y-3 rounded-xl bg-white p-4 text-sm shadow-soft ring-1 ring-ink-100" inert>
                                        <p class="text-base font-extrabold text-ink-900">{{ $room->title }}</p>
                                        <p class="rounded-lg bg-ink-50 p-2 text-xs whitespace-pre-line text-ink-700" x-show="form.intro" x-text="form.intro"></p>
                                        <div><p class="text-xs font-semibold text-ink-800">Your name <span class="text-red-600">*</span></p><div class="mt-1 h-8 rounded-lg ring-1 ring-ink-200"></div></div>
                                        <div><p class="text-xs font-semibold text-ink-800">E-mail <span class="text-red-600">*</span></p><div class="mt-1 h-8 rounded-lg ring-1 ring-ink-200"></div></div>
                                        <div x-show="form.phone !== 'off'"><p class="text-xs font-semibold text-ink-800">Mobile number <span x-show="form.phone === 'required'" class="text-red-600">*</span><span x-show="form.phone !== 'required'" class="font-normal text-ink-500">(optional)</span></p><div class="mt-1 h-8 rounded-lg ring-1 ring-ink-200"></div></div>
                                        <template x-for="field in form.fields" :key="'p' + field.id">
                                            <div>
                                                <template x-if="field.type === 'heading'">
                                                    <div class="pt-1"><p class="text-sm font-bold text-ink-900" x-text="field.label || 'Heading'"></p><p class="text-xs text-ink-600" x-show="field.help" x-text="field.help"></p></div>
                                                </template>
                                                <template x-if="field.type === 'info'">
                                                    <p class="text-xs whitespace-pre-line text-ink-700" x-text="field.help || 'Your text'"></p>
                                                </template>
                                                <template x-if="field.type === 'checkbox'">
                                                    <label class="flex items-start gap-2 text-xs text-ink-800"><input type="checkbox" class="checkbox mt-0.5" tabindex="-1"> <span><span x-text="field.label || 'Tick box'"></span> <span x-show="field.required" class="text-red-600">*</span></span></label>
                                                </template>
                                                <template x-if="!isBlock(field) && field.type !== 'checkbox'">
                                                    <div>
                                                        <p class="text-xs font-semibold text-ink-800"><span x-text="field.label || 'Question'"></span> <span x-show="field.required" class="text-red-600">*</span><span x-show="!field.required" class="font-normal text-ink-500">(optional)</span></p>
                                                        <template x-if="field.type === 'radio' || field.type === 'checkboxes'">
                                                            <div class="mt-1 space-y-1">
                                                                <template x-for="choice in choices(field)" :key="choice">
                                                                    <p class="flex items-center gap-2 rounded-lg px-2 py-1 text-xs text-ink-700 ring-1 ring-ink-200"><span class="size-3 shrink-0 ring-1 ring-ink-300" :class="field.type === 'radio' ? 'rounded-full' : 'rounded'"></span><span x-text="choice"></span></p>
                                                                </template>
                                                            </div>
                                                        </template>
                                                        <template x-if="field.type === 'select'">
                                                            <div class="mt-1 flex h-8 items-center justify-between rounded-lg px-2 text-xs text-ink-500 ring-1 ring-ink-200"><span x-text="choices(field)[0] ? 'Choose…' : 'No choices yet'"></span><x-lucide-chevron-down class="size-3.5" /></div>
                                                        </template>
                                                        <template x-if="!isChoice(field)">
                                                            <div class="mt-1 flex items-start rounded-lg px-2 py-1.5 text-xs text-ink-500 ring-1 ring-ink-200" :class="field.type === 'textarea' ? 'h-14' : 'h-8'"><span x-text="field.placeholder || (field.type === 'date' ? 'dd/mm/yyyy' : (field.type === 'url' ? 'https://' : ''))"></span></div>
                                                        </template>
                                                        <p class="mt-1 text-[11px] text-ink-500" x-show="field.help" x-text="field.help"></p>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                        <div class="btn btn-primary btn-sm w-full">{{ $scheduled ? 'Register' : 'Continue to the ' . $what }}</div>
                                    </div>
                                </div>
                            </aside>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-ink-100 pt-5">
                            <a href="{{ route('room.register', $room->code) }}" target="_blank" rel="noopener" class="text-sm font-semibold text-brand-700 hover:underline" x-show="form.enabled">Preview the form <x-lucide-external-link class="inline size-3.5" /></a>
                            <div class="grid w-full gap-2 sm:ml-auto sm:flex sm:w-auto sm:flex-wrap">
                                <x-ui.button type="submit" icon="check" :variant="$setupNext('form') ? 'light' : 'primary'">Save join form</x-ui.button>
                                @if ($nextStep = $setupNext('form'))
                                    <x-ui.button type="submit" name="next" value="{{ $nextStep }}" icon-right="arrow-right" data-save-next>Save &amp; next: {{ $setup[$nextStep]['label'] }}</x-ui.button>
                                @endif
                            </div>
                        </div>
                    </form>
                </x-ui.card>
            </section>

            {{-- E-mails & reminders --}}
            <section id="emails" x-show="tab === 'emails'" x-cloak class="scroll-mt-24 space-y-6">
                @include('meet.partials.setup-steps', ['here' => 'emails'])
                <form method="POST" action="{{ route('meetings.emails', $room->id) }}" class="space-y-6"
                    x-data="meetEmails(@js($emailState), @js($emailDefaults), @js(['preview' => route('meetings.emails.preview', $room->id), 'test' => route('meetings.emails.test', $room->id)]))">
                    @csrf @method('PUT')
                    @if ($emailErrors->any())
                        <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert"><ul class="list-disc pl-5">@foreach ($emailErrors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
                    @endif

                    <x-ui.card>
                        <h2 class="text-lg font-bold text-ink-900">E-mails to the people who register</h2>
                        <p class="mt-1 text-sm text-ink-600">Write them in your own words, or leave them as they are to send LemonJuice’s standard e-mails. Click a detail like <span class="rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-700 ring-1 ring-brand-100">First name</span> to add it: each person gets their own.</p>
                        @if (! $scheduled)
                            <p class="mt-3 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200"><x-lucide-calendar-clock class="mt-0.5 size-4 shrink-0" /> These go out once this {{ $what }} has a date and time ({{ ucfirst($area) }} &gt; Edit). You can set them up now.</p>
                        @endif
                        @if (! $form['enabled'] && ! $room->bookingId)
                            <p class="mt-3 flex items-start gap-2 rounded-xl bg-ink-50 p-3 text-sm text-ink-700 ring-1 ring-ink-100"><x-lucide-clipboard-list class="mt-0.5 size-4 shrink-0" /> The join form is off, so nobody registers yet. <a href="#form" x-on:click="tab = 'form'" class="font-semibold text-brand-700 hover:underline">Switch it on</a></p>
                        @endif
                    </x-ui.card>

                    {{-- Confirmation --}}
                    <x-ui.card>
                        <div x-data="{ open: false }">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="flex min-w-0 items-start gap-3">
                                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-mail class="size-5" /></span>
                                    <div class="min-w-0">
                                        <h3 class="font-bold text-ink-900">Confirmation</h3>
                                        <p class="text-sm text-ink-600">Right after someone registers, with their own join link.</p>
                                        <p class="mt-1"><x-ui.badge color="gray" x-show="!custom(emails.confirmation, 'confirmation')">Standard e-mail</x-ui.badge><x-ui.badge color="brand" x-show="custom(emails.confirmation, 'confirmation')" x-cloak>Your own words</x-ui.badge></p>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-light btn-sm" x-on:click="open = !open" :aria-expanded="open"><x-lucide-pencil class="size-3.5" /> <span x-text="open ? 'Close' : 'Edit e-mail'">Edit e-mail</span></button>
                            </div>
                            <div class="mt-5 border-t border-ink-100 pt-5" x-show="open" x-cloak>
                                @include('meet.partials.email-editor', ['state' => 'emails.confirmation', 'names' => "'confirmation'", 'kind' => 'confirmation', 'minutes' => 'null', 'uid' => "'em-confirmation'"])
                            </div>
                        </div>
                    </x-ui.card>

                    {{-- Reminders --}}
                    <x-ui.card>
                        <div class="flex items-start gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-bell class="size-5" /></span>
                            <div class="min-w-0">
                                <h3 class="font-bold text-ink-900">Reminders</h3>
                                <p class="text-sm text-ink-600">Before the {{ $what }} starts, to everyone who registered. Up to {{ MeetJoinForms::MAX_REMINDERS }}.</p>
                            </div>
                        </div>
                        <div class="mt-5 space-y-3">
                            <template x-for="(r, i) in emails.reminders" :key="r.key">
                                <div class="rounded-2xl p-4 ring-1 ring-ink-200">
                                    <input type="hidden" :name="`reminders[${i}][minutes]`" :value="minutesOf(r)">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <label class="sr-only" :for="'rm-when-' + r.key">When</label>
                                        <select class="field w-auto py-1.5 text-sm" :id="'rm-when-' + r.key" x-model="r.preset">
                                            @foreach (MeetJoinForms::REMINDER_OFFSETS as $minutes => $label)
                                                <option value="{{ $minutes }}">{{ $label }}</option>
                                            @endforeach
                                            <option value="custom">Another time…</option>
                                        </select>
                                        <template x-if="r.preset === 'custom'">
                                            <div class="flex items-center gap-2">
                                                <label class="sr-only" :for="'rm-amount-' + r.key">How many</label>
                                                <input type="number" min="1" max="720" step="1" inputmode="numeric" class="field w-20 py-1.5 text-sm" :id="'rm-amount-' + r.key" x-model="r.amount">
                                                <label class="sr-only" :for="'rm-unit-' + r.key">Minutes, hours or days</label>
                                                <select class="field w-auto py-1.5 text-sm" :id="'rm-unit-' + r.key" x-model="r.unit">
                                                    <option value="minutes">minutes</option>
                                                    <option value="hours">hours</option>
                                                    <option value="days">days</option>
                                                </select>
                                                <span class="text-sm text-ink-600">before</span>
                                            </div>
                                        </template>
                                        <x-ui.badge color="gray" x-show="!custom(r, 'reminder')">Standard e-mail</x-ui.badge>
                                        <x-ui.badge color="brand" x-show="custom(r, 'reminder')" x-cloak>Your own words</x-ui.badge>
                                        <div class="ml-auto flex gap-1">
                                            <button type="button" class="btn btn-light btn-sm" x-on:click="r.open = !r.open" :aria-expanded="r.open"><x-lucide-pencil class="size-3.5" /> <span x-text="r.open ? 'Close' : 'Edit e-mail'"></span></button>
                                            <button type="button" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50" x-on:click="removeReminder(i)" aria-label="Remove this reminder" title="Remove"><x-lucide-trash-2 class="size-3.5" /></button>
                                        </div>
                                    </div>
                                    <p class="field-error" x-show="!validMinutes(r)" x-cloak>Pick a time from 5 minutes to 30 days before.</p>
                                    <div class="mt-4 border-t border-ink-100 pt-4" x-show="r.open" x-cloak>
                                        @include('meet.partials.email-editor', ['state' => 'r', 'names' => '`reminders[${i}]`', 'kind' => 'reminder', 'minutes' => 'minutesOf(r)', 'uid' => "'em-r-' + r.key"])
                                    </div>
                                </div>
                            </template>
                            <p class="rounded-xl bg-ink-50 p-4 text-center text-sm text-ink-500 ring-1 ring-ink-100" x-show="emails.reminders.length === 0">No reminders. People only get the confirmation.</p>
                        </div>
                        <button type="button" class="btn btn-light btn-sm mt-3" x-on:click="addReminder()" x-show="emails.reminders.length < {{ MeetJoinForms::MAX_REMINDERS }}"><x-lucide-plus class="size-3.5" /> Add a reminder</button>
                        @if ($room->bookingId)
                            <p class="field-hint">You get these reminders too, as this is a booked {{ $what }}.</p>
                        @endif
                    </x-ui.card>

                    {{-- After the meeting --}}
                    <x-ui.card>
                        <div class="flex items-start gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-heart-handshake class="size-5" /></span>
                            <div class="min-w-0">
                                <h3 class="font-bold text-ink-900">After the {{ $what }}</h3>
                                <p class="text-sm text-ink-600">Once it has ended (everyone left, or you ended it). Who came is counted from the people who joined with their own link or the form.</p>
                            </div>
                        </div>
                        <div class="mt-5 space-y-3">
                            @foreach (['thanks' => ['Thanks for coming', 'To those who came in.'], 'missed' => ['Sorry we missed you', 'To those who registered but didn’t come.']] as $kind => [$label, $who])
                                <div class="rounded-2xl p-4 ring-1 ring-ink-200" x-data="{ open: false }">
                                    <div class="flex flex-wrap items-center gap-3">
                                        <label class="flex min-w-0 items-start gap-3">
                                            <input type="checkbox" name="{{ $kind }}[on]" value="1" class="checkbox mt-0.5" x-model="emails.{{ $kind }}.on">
                                            <span class="text-sm"><span class="font-semibold text-ink-900">{{ $label }}</span><span class="block text-ink-600">{{ $who }}</span></span>
                                        </label>
                                        <div class="ml-auto flex flex-wrap items-center gap-2">
                                            <label class="sr-only" for="em-{{ $kind }}-hours">When</label>
                                            <select id="em-{{ $kind }}-hours" name="{{ $kind }}[hours]" class="field w-auto py-1.5 text-sm" x-model.number="emails.{{ $kind }}.hours">
                                                @foreach (MeetEmails::AFTER_HOURS as $hours => $hoursLabel)
                                                    <option value="{{ $hours }}">{{ $hoursLabel }}</option>
                                                @endforeach
                                            </select>
                                            <button type="button" class="btn btn-light btn-sm" x-on:click="open = !open" :aria-expanded="open"><x-lucide-pencil class="size-3.5" /> <span x-text="open ? 'Close' : 'Edit e-mail'">Edit e-mail</span></button>
                                        </div>
                                    </div>
                                    <div class="mt-4 border-t border-ink-100 pt-4" x-show="open" x-cloak>
                                        @include('meet.partials.email-editor', ['state' => 'emails.' . $kind, 'names' => "'" . $kind . "'", 'kind' => $kind, 'minutes' => 'null', 'uid' => "'em-" . $kind . "'"])
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </x-ui.card>

                    <div class="grid gap-2 sm:flex sm:flex-wrap sm:justify-end">
                        <x-ui.button type="submit" icon="check" :variant="$setupNext('emails') ? 'light' : 'primary'">Save e-mails</x-ui.button>
                        @if ($nextStep = $setupNext('emails'))
                            <x-ui.button type="submit" name="next" value="{{ $nextStep }}" icon-right="arrow-right" data-save-next>Save &amp; next: {{ $setup[$nextStep]['label'] }}</x-ui.button>
                        @endif
                    </div>

                    <x-ui.modal name="email-preview" title="E-mail preview" maxWidth="max-w-2xl">
                        <p class="text-sm text-ink-600">Filled in with made-up answers, as Ana Santos would get it.</p>
                        <p class="mt-2 rounded-xl bg-ink-50 px-3 py-2 text-sm text-ink-800 ring-1 ring-ink-100"><span class="font-semibold text-ink-500">Subject:</span> <span x-text="previewSubject"></span></p>
                        <iframe class="mt-3 h-[60vh] w-full rounded-xl bg-white ring-1 ring-ink-200" :srcdoc="previewHtml" sandbox="allow-popups allow-popups-to-escape-sandbox" title="E-mail preview"></iframe>
                    </x-ui.modal>
                </form>
            </section>

            {{-- Certificates of attendance --}}
            {{-- Contacts: its people in the owner's contacts (meet.partials.manage-crm) --}}
            @include('meet.partials.manage-crm')

            @include('meet.partials.manage-certificates')

            {{-- Share & embed: the invite link, and the meeting on the host's own website --}}
            <section id="share" x-show="tab === 'share'" x-cloak class="scroll-mt-24 space-y-6">
                @include('meet.partials.lives-ahead-card')
                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Invite link</h2>
                    <p class="mt-1 text-sm text-ink-600">Send it to anyone. @if ($form['enabled'])They fill in your join form first.@endif</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <input class="field min-w-0 flex-1 font-mono text-sm" readonly value="{{ $room->joinUrl() }}" aria-label="Invite link" x-on:focus="$el.select()">
                        <button type="button" class="btn btn-light" x-on:click="Meetly.copy(@js($room->joinUrl()), 'Invite link copied')"><x-lucide-copy class="size-4" /> Copy</button>
                    </div>
                </x-ui.card>
                <x-ui.card>
                    <div class="flex items-start gap-3">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-code-xml class="size-5" /></span>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-base font-bold text-ink-900">Put it on your website</h2>
                            <p class="mt-1 text-sm text-ink-600">Paste this code where you want the {{ $what }} on your page. Visitors {{ $form['enabled'] ? 'register with your join form, then ' : '' }}{{ $room->isWebinar() ? 'watch and chat' : 'join and chat' }} right there, without leaving your site.</p>
                        </div>
                    </div>
                    <textarea class="field mt-4 font-mono text-xs leading-relaxed" rows="4" readonly aria-label="Code to put on your website" x-on:focus="$el.select()">{{ $embedCode }}</textarea>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <button type="button" class="btn btn-primary" x-on:click="Meetly.copy(@js($embedCode), 'Code copied')"><x-lucide-copy class="size-4" /> Copy the code</button>
                        <a href="{{ route('room.embed', $room->code) }}" target="_blank" rel="noopener" class="btn btn-light"><x-lucide-external-link class="size-4" /> See what visitors see</a>
                    </div>
                    <p class="mt-3 text-xs text-ink-500">Works on WordPress, Wix, Squarespace, Shopify and any page that takes HTML (look for “Embed” or “Custom HTML”). @if (! $room->isWebinar())People joining a meeting from your page are asked for their camera and microphone there.@endif</p>
                </x-ui.card>
            </section>

            {{-- Webhook --}}
            <section id="webhook" x-show="tab === 'webhook'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Webhook</h2>
                    <p class="mt-1 text-sm text-ink-600">When someone registers or comes into this meeting, LemonJuice sends their details as JSON to your URL — Zapier, Make, n8n, your CRM or your own app.</p>
                    <form method="POST" action="{{ route('meetings.webhook', $room->id) }}" class="mt-5 space-y-4">
                        @csrf @method('PUT')
                        <div>
                            <label for="wh-url" class="field-label">Webhook URL</label>
                            <input id="wh-url" name="webhookUrl" type="url" class="field font-mono text-sm" maxlength="500" value="{{ old('webhookUrl', $room->webhookUrl) }}" placeholder="https://hooks.example.com/lemonjuice">
                            @if ($hookErrors->first('webhookUrl'))<p class="field-error">{{ $hookErrors->first('webhookUrl') }}</p>@endif
                            <p class="field-hint">Public https only. Leave it empty and save to stop sending.</p>
                        </div>
                        @if ($webhookSecret)
                            <div>
                                <label for="wh-secret" class="field-label">Signing secret</label>
                                <div class="flex gap-2" x-data="{ show: false }">
                                    <input id="wh-secret" :type="show ? 'text' : 'password'" class="field font-mono text-sm" value="{{ $webhookSecret }}" readonly>
                                    <button type="button" class="btn btn-light shrink-0" x-on:click="show = !show" x-text="show ? 'Hide' : 'Show'">Show</button>
                                    <button type="button" class="btn btn-light shrink-0" x-on:click="Meetly.copy(@js($webhookSecret), 'Secret copied')"><x-lucide-copy class="size-4" /></button>
                                </div>
                                <label class="mt-2 inline-flex items-center gap-2 text-sm text-ink-700"><input type="checkbox" name="regenerate" value="1" class="checkbox"> Make a new secret when I save</label>
                            </div>
                        @endif
                        <div class="flex flex-wrap gap-2">
                            <x-ui.button type="submit" icon="check">Save webhook</x-ui.button>
                        </div>
                    </form>
                    @if ($room->webhookUrl)
                        <form method="POST" action="{{ route('meetings.webhook.test', $room->id) }}" class="mt-3">
                            @csrf
                            <button type="submit" class="btn btn-light"><x-lucide-send class="size-4" /> Send a test</button>
                        </form>
                    @endif
                    @if ($webhookLog)
                        <p class="mt-4 rounded-xl p-3 text-sm ring-1 {{ ($webhookLog['ok'] ?? false) ? 'bg-brand-50 text-brand-800 ring-brand-100' : 'bg-red-50 text-red-800 ring-red-100' }}">
                            Last delivery: <strong>{{ $webhookLog['event'] ?? '' }}</strong>,
                            {{ isset($webhookLog['at']) ? \Illuminate\Support\Carbon::parse($webhookLog['at'])->diffForHumans() : '' }} —
                            {{ ($webhookLog['ok'] ?? false) ? 'answered ' . ($webhookLog['status'] ?? '') : ($webhookLog['error'] ?? 'failed') }}
                        </p>
                    @endif

                    <details class="mt-6 rounded-2xl bg-ink-50 p-4 text-sm ring-1 ring-ink-100">
                        <summary class="cursor-pointer font-semibold text-ink-900">What LemonJuice sends</summary>
                        <p class="mt-3 text-ink-600">A POST with JSON. Events: <code>registration.created</code>, <code>participant.joined</code>{{ $room->bookingId ? ', booking.created, booking.cancelled' : '' }} and <code>test</code>. Check it came from LemonJuice: <code>X-Meetly-Signature</code> is <code>sha256=</code> + HMAC-SHA256 of <code>"{X-Meetly-Timestamp}.{body}"</code> with your secret.</p>
                        <pre class="mt-3 overflow-x-auto rounded-xl bg-ink-950 p-3 text-xs text-ink-100">{
  "id": "6f1c…",
  "event": "participant.joined",
  "occurredAt": "2026-12-11T11:02:13+00:00",
  "meeting": { "code": "{{ $room->code }}", "title": @js($room->title), "url": "{{ $room->joinUrl() }}", "scheduledAt": "…" },
  "participant": { "id": "…", "name": "Ana Santos", "role": "guest", "joinedAt": "…" },
  "registration": { "name": "Ana Santos", "email": "ana@example.com", "phone": "0917…", "answers": { "Company": "Acme" } }
}</pre>
                    </details>
                </x-ui.card>
            </section>

            @include('meet.partials.polls-tab')

            @unless ($room->isRecordedWebinar())
                @include('meet.partials.manage-notes')
            @endunless

            {{-- Shared files --}}
            <section id="files" x-show="tab === 'files'" x-cloak class="scroll-mt-24">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Files shared in this meeting</h2>
                    <p class="mt-1 text-sm text-ink-600">What people sent in the chat. They're kept in your storage{{ $files->isNotEmpty() ? ' (' . MediaStorage::humanBytes((int) $files->sum('sizeBytes')) . ' here)' : '' }}; delete what you don't need to free the space.</p>
                    @if ($files->isEmpty())
                        <p class="mt-6 rounded-2xl bg-ink-50 p-6 text-center text-sm text-ink-600 ring-1 ring-ink-100">No files yet. Anyone in the meeting can share one from the chat (up to 25 MB).</p>
                    @else
                        <ul class="mt-5 divide-y divide-ink-100">
                            @foreach ($files as $file)
                                <li class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center">
                                    <div class="flex min-w-0 flex-1 items-center gap-3">
                                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-600 ring-1 ring-brand-100"><x-lucide-file class="size-5" /></span>
                                        <div class="min-w-0">
                                            <p class="text-sm font-semibold [overflow-wrap:anywhere] text-ink-900">{{ $file->name }}</p>
                                            <p class="text-xs text-ink-500">{{ $file->humanSize() }} · {{ (string) (($file->meta['by'] ?? null) ?: 'Someone') }} · {{ $file->created_at?->timezone(\App\Support\MeetTime::HOME)->format('M j, g:i A') }}</p>
                                        </div>
                                    </div>
                                    <div class="flex shrink-0 gap-2 pl-13 sm:pl-0">
                                        <a href="{{ $file->downloadUrl() }}" class="btn btn-light btn-sm"><x-lucide-download class="size-4" /> Download</a>
                                        <form method="POST" action="{{ route('meetings.files.destroy', [$room->id, $file->id]) }}" data-confirm="Delete this file?" data-confirm-body="Links to it in the chat stop working." data-confirm-ok="Delete file">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-ghost btn-sm text-red-700"><x-lucide-trash-2 class="size-4" /> Delete</button>
                                        </form>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            </section>

            {{-- Auto-pilot: a pre-recorded webinar's products, calls to action, comments and banners at set moments --}}
            @if ($autopilot !== null)
                <section id="autopilot" x-show="tab === 'autopilot'" x-cloak class="scroll-mt-24 space-y-6">
                    @include('meet.partials.setup-steps', ['here' => 'autopilot'])
                    @include('meet.partials.autopilot')
                    {{-- the last step of setting it up: start it, or back to the list --}}
                    @include('meet.partials.setup-done', ['here' => 'autopilot'])
                </section>
            @endif
        </div>
    </div>

    <x-slot:scripts>
        @if ($frame !== null)
            <script>
                /**
                 * One step in the window over the start screen: the window hears which step this is and what each holds,
                 * when a form is being sent, Esc, and "close", and asks meetlySetupChanged() before it closes. Forms come back
                 * here (frame=1); links to other pages open in a new tab, and the room's own link closes the window.
                 */
                (() => {
                    const steps = @js(array_map(fn (string $key, array $step) => [$key, $step['label'], $step['status'], $step['on']], array_keys($setup), $setup));
                    const room = @js(route('room', $room->code));
                    const tell = (d) => window.parent !== window && window.parent.postMessage({ meetlySetup: d }, location.origin);
                    // what the forms hold, to see whether something is changed and not saved yet
                    const held = () => Array.from(document.querySelectorAll('form')).filter((f) => String(f.method).toLowerCase() === 'post')
                        .map((f) => new URLSearchParams(Array.from(new FormData(f)).filter(([k, v]) => k !== '_token' && typeof v === 'string')).toString()).join('&');
                    let saved = null;
                    window.meetlySetupWindow = (step) => {
                        tell({ step, steps });
                        if (saved === null) setTimeout(() => (saved = held()), 300); // once Alpine has drawn the questions
                    };
                    window.meetlySetupChanged = () => saved !== null && held() !== saved;
                    document.addEventListener('submit', (e) => {
                        const form = e.target;
                        if (String(form.method).toLowerCase() === 'post' && !form.querySelector('input[name="frame"]')) {
                            form.insertAdjacentHTML('beforeend', '<input type="hidden" name="frame" value="1">');
                        }
                        setTimeout(() => !e.defaultPrevented && tell({ busy: true }), 0);
                    }, true);
                    // Esc while typing here closes the window too, unless one of this page's own windows is open
                    document.addEventListener('keydown', (e) => {
                        if (e.key !== 'Escape' || e.defaultPrevented) return;
                        const open = Array.from(document.querySelectorAll('[role="dialog"], dialog[open]')).some((el) => el.matches('dialog[open]') || getComputedStyle(el).display !== 'none');
                        if (!open) tell({ esc: true });
                    }, true);
                    document.addEventListener('click', (e) => {
                        const a = e.target.closest('a[href]');
                        if (!a || e.defaultPrevented) return;
                        const to = new URL(a.href, location.href);
                        if (a.hasAttribute('data-setup-close') || to.href === room) {
                            e.preventDefault();
                            return tell({ close: true });
                        }
                        if (to.origin === location.origin && to.pathname === location.pathname && to.hash) return; // a tab of this page
                        if (!a.target && !a.hasAttribute('download')) {
                            a.target = '_blank';
                            a.rel = 'noopener';
                        }
                    }, true);
                })();
            </script>
        @endif
        <script>
            document.addEventListener('alpine:init', () => {
                /** The join form builder: blocks to add, change, copy, move (arrows or drag) and delete, and the live preview. */
                window.Alpine.data('joinFormBuilder', (form, max) => ({
                    form,
                    max,
                    adding: false,
                    showPreview: false,
                    dragReady: null,
                    dragFrom: null,
                    init() {
                        this.form.fields = (this.form.fields || []).map((f) => ({
                            id: f.id || this.newId(), label: f.label || '', type: f.type || 'text', required: !!f.required,
                            optionsText: f.optionsText || '', help: f.help || '', placeholder: f.placeholder || '',
                        }));
                    },
                    newId() {
                        return 'q' + Date.now().toString(36).slice(-5) + Math.random().toString(36).slice(2, 5);
                    },
                    isBlock(f) {
                        return f.type === 'heading' || f.type === 'info';
                    },
                    isChoice(f) {
                        return ['select', 'radio', 'checkboxes'].includes(f.type);
                    },
                    hasPlaceholder(f) {
                        return ['text', 'textarea', 'email', 'phone', 'number', 'url'].includes(f.type);
                    },
                    choices(f) {
                        const out = [];
                        String(f.optionsText || '').split(/\r?\n|,/).map((s) => s.trim()).forEach((s) => {
                            if (s && !out.includes(s)) out.push(s);
                        });
                        return out.slice(0, 20);
                    },
                    add(type) {
                        if (this.form.fields.length >= this.max) return;
                        const field = { id: this.newId(), label: '', type, required: false, optionsText: this.isChoice({ type }) ? 'Option 1\nOption 2' : '', help: '', placeholder: '' };
                        this.form.fields.push(field);
                        this.adding = false;
                        this.$nextTick(() => document.getElementById('fq-' + field.id)?.focus());
                    },
                    duplicate(i) {
                        if (this.form.fields.length >= this.max) return;
                        this.form.fields.splice(i + 1, 0, { ...this.form.fields[i], id: this.newId() });
                    },
                    remove(i) {
                        this.form.fields.splice(i, 1);
                    },
                    move(i, d) {
                        const j = i + d;
                        if (j < 0 || j >= this.form.fields.length) return;
                        const f = this.form.fields.splice(i, 1)[0];
                        this.form.fields.splice(j, 0, f);
                    },
                    dropOn(i) {
                        if (this.dragFrom !== null && this.dragFrom !== i) {
                            const f = this.form.fields.splice(this.dragFrom, 1)[0];
                            this.form.fields.splice(i, 0, f);
                        }
                        this.dragFrom = null;
                        this.dragReady = null;
                    },
                }));

                /** The e-mails: reminder times, each e-mail's editor (toolbar, merge fields), preview and test. */
                window.Alpine.data('meetEmails', (emails, defaults, urls) => ({
                    emails,
                    defaults,
                    presets: @js(array_keys(MeetJoinForms::REMINDER_OFFSETS)),
                    units: { minutes: 1, hours: 60, days: 1440 },
                    focused: null,
                    busy: false,
                    previewHtml: '',
                    previewSubject: '',
                    init() {
                        this.emails.reminders = (this.emails.reminders || []).map((r) => this.reminder(r));
                    },
                    reminder(r) {
                        const minutes = Number(r.minutes) || 60;
                        const unit = minutes % 1440 === 0 ? 'days' : (minutes % 60 === 0 ? 'hours' : 'minutes');
                        return {
                            key: Math.random().toString(36).slice(2), preset: this.presets.includes(minutes) ? String(minutes) : 'custom',
                            amount: minutes / this.units[unit], unit, open: false,
                            subject: r.subject || this.defaults.reminder.subject, body: r.body || this.defaults.reminder.body,
                        };
                    },
                    minutesOf(r) {
                        return r.preset === 'custom' ? Math.round(Number(r.amount || 0) * this.units[r.unit]) : Number(r.preset);
                    },
                    validMinutes(r) {
                        const m = this.minutesOf(r);
                        return m >= {{ MeetJoinForms::MIN_REMINDER_MINUTES }} && m <= {{ MeetJoinForms::MAX_REMINDER_MINUTES }};
                    },
                    addReminder() {
                        if (this.emails.reminders.length >= {{ MeetJoinForms::MAX_REMINDERS }}) return;
                        const used = this.emails.reminders.map((r) => this.minutesOf(r));
                        const minutes = [1440, 60, 15, 180, 10080].find((m) => !used.includes(m)) || 120;
                        this.emails.reminders.push(this.reminder({ minutes }));
                    },
                    removeReminder(i) {
                        this.emails.reminders.splice(i, 1);
                    },
                    custom(state, kind) {
                        const d = this.defaults[kind];
                        return String(state.subject || '').trim() !== d.subject || String(state.body || '').replace(/\r/g, '').trim() !== d.body;
                    },
                    async reset(state, kind) {
                        const ok = await Meetly.confirm({ title: 'Use LemonJuice’s standard e-mail?', body: 'Your own words for this e-mail will be replaced.', ok: 'Use the standard', danger: false });
                        if (!ok) return;
                        state.subject = this.defaults[kind].subject;
                        state.body = this.defaults[kind].body;
                    },
                    body(el) {
                        return el.closest('[data-editor]').querySelector('[data-body]');
                    },
                    /** Puts text in place of the selection, then selects [from, to) of what was put in. */
                    put(box, text, from, to) {
                        const start = box.selectionStart ?? box.value.length;
                        const end = box.selectionEnd ?? start;
                        box.setRangeText(text, start, end, 'end');
                        box.dispatchEvent(new Event('input', { bubbles: true }));
                        this.$nextTick(() => {
                            box.focus();
                            box.setSelectionRange(start + from, start + to);
                        });
                    },
                    wrap(el, before, after, sample) {
                        const box = this.body(el);
                        const chosen = box.value.slice(box.selectionStart, box.selectionEnd) || sample;
                        this.put(box, before + chosen + after, before.length, before.length + chosen.length);
                    },
                    link(el) {
                        const box = this.body(el);
                        const chosen = box.value.slice(box.selectionStart, box.selectionEnd) || 'link words';
                        const text = '[' + chosen + '](https://)';
                        this.put(box, text, chosen.length + 3, text.length - 1);
                    },
                    lines(el, prefix, sample) {
                        const box = this.body(el);
                        const start = box.value.lastIndexOf('\n', box.selectionStart - 1) + 1;
                        const chosen = box.value.slice(start, box.selectionEnd);
                        box.setSelectionRange(start, box.selectionEnd);
                        const text = (chosen || sample).split('\n').map((line) => (line.startsWith(prefix) ? line : prefix + line)).join('\n');
                        this.put(box, text, prefix.length, text.length);
                    },
                    /** A button needs a line of its own, so it goes after the line the cursor is on. */
                    button(el) {
                        const box = this.body(el);
                        const lineEnd = box.value.indexOf('\n', box.selectionEnd);
                        const at = lineEnd === -1 ? box.value.length : lineEnd;
                        box.setSelectionRange(at, at);
                        const before = box.value.slice(0, at);
                        const lead = before === '' || before.endsWith('\n\n') ? '' : (before.endsWith('\n') ? '\n' : '\n\n');
                        const label = @js($room->isWebinar() ? 'Join the webinar' : 'Join the meeting');
                        const text = lead + '[[' + label + ']]({join_link})\n';
                        this.put(box, text, lead.length + 2, lead.length + 2 + label.length);
                    },
                    insertField(el, token) {
                        const editor = el.closest('[data-editor]');
                        const box = this.focused && editor.contains(this.focused) ? this.focused : this.body(el);
                        const text = '{' + token + '}';
                        this.put(box, text, text.length, text.length);
                    },
                    draft(kind, state, minutes) {
                        return { kind, subject: state.subject, body: state.body, minutes: minutes || null };
                    },
                    async preview(kind, state, minutes) {
                        this.busy = true;
                        try {
                            const data = await Meetly.api('POST', urls.preview, this.draft(kind, state, minutes));
                            this.previewSubject = data.subject;
                            this.previewHtml = data.html;
                            this.$dispatch('open-modal', 'email-preview');
                        } catch (e) {
                            Meetly.toast(e.message, 'error');
                        } finally {
                            this.busy = false;
                        }
                    },
                    async test(kind, state, minutes) {
                        this.busy = true;
                        try {
                            const data = await Meetly.api('POST', urls.test, this.draft(kind, state, minutes));
                            Meetly.toast(data.message);
                        } catch (e) {
                            Meetly.toast(e.status === 429 ? 'You’ve sent a few tests already. Try again in a few minutes.' : e.message, 'error');
                        } finally {
                            this.busy = false;
                        }
                    },
                }));
            });
        </script>
    </x-slot:scripts>
</x-layouts.app>
