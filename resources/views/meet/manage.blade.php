{{-- One meeting (/meetings/{room}, MeetingManageController@show): People (who registered, who came in, CSV exports),
     the join form (questions, phone, intro, thank-you link, e-mail reminders), the webhook and the files shared in its
     chat. Paid parts are locked on Free with an upgrade card (Files is on every plan). --}}
@php
    use App\Services\Meet\MeetJoinForms;
    use App\Services\Media\MediaStorage;
    $tabs = ['people' => ['People', 'users-round'], 'form' => ['Join form & reminders', 'clipboard-list'], 'webhook' => ['Webhook', 'webhook'], 'files' => ['Shared files', 'paperclip']];
    $scheduled = $room->scheduledAt !== null;
    $formErrors = $errors->getBag('form');
    $hookErrors = $errors->getBag('webhook');
    $firstTab = $formErrors->any() ? 'form' : ($hookErrors->any() ? 'webhook' : 'people');
    $oldForm = $formErrors->any() ? [
        'enabled' => (bool) old('enabled'),
        'intro' => (string) old('intro', ''),
        'phone' => (string) old('phone', 'off'),
        'fields' => array_values(array_map(fn ($f) => ['id' => $f['id'] ?? '', 'label' => $f['label'] ?? '', 'type' => $f['type'] ?? 'text', 'required' => ! empty($f['required']), 'optionsText' => $f['options'] ?? ''], (array) old('fields', []))),
        'redirectUrl' => (string) old('redirectUrl', ''),
    ] : null;
    $formState = $oldForm ?? $form;
    $reminderState = $formErrors->any() ? array_map('intval', (array) old('reminders', [])) : $reminders['offsets'];
@endphp
<x-layouts.app :title="$room->title" :heading="$room->title" :subheading="($whenLabel ? $whenLabel . ' (Philippine time) · ' : '') . $room->prettyCode()">
    <x-slot:actions>
        <a href="{{ route('meetings.index') }}" class="btn btn-ghost"><x-lucide-arrow-left class="size-4" /> Meetings</a>
        <button type="button" class="btn btn-light" x-on:click="Meetly.copy(@js($room->joinUrl()), 'Invite link copied')"><x-lucide-link class="size-4" /> Copy link</button>
        <a href="{{ route('room', $room->code) }}" class="btn btn-primary">Start <x-lucide-arrow-right class="size-4" /></a>
    </x-slot:actions>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[230px_minmax(0,1fr)]"
        x-data="{ tab: @js($firstTab) }"
        x-init="if (['people','form','webhook','files'].includes(location.hash.slice(1))) tab = location.hash.slice(1)">
        <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:px-0" aria-label="Meeting sections">
            @foreach ($tabs as $key => [$label, $icon])
                <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'" data-tab="{{ $key }}"
                    class="flex shrink-0 items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition"
                    :class="tab === '{{ $key }}' ? 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900'">
                    <x-dynamic-component :component="'lucide-' . $icon" class="size-4" /> {{ $label }}
                </a>
            @endforeach
        </nav>

        <div class="min-w-0">
            {{-- People --}}
            <section id="people" x-show="tab === 'people'" class="scroll-mt-24 space-y-6">
                @if (! $paid['attendance'])
                    @include('meet.partials.locked', ['what' => 'See who registered and who came in, and download it as a CSV'])
                @else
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
                            <div class="overflow-x-auto">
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
                                                    @if ($r->joinedAt)<x-ui.badge color="green"><x-lucide-check class="size-3" /> {{ $r->joinedAt->timezone('Asia/Manila')->format('M j, g:i A') }}</x-ui.badge>@else<span class="text-ink-400">Not yet</span>@endif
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
                            <div class="overflow-x-auto">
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
                @endif
            </section>

            {{-- Join form & reminders --}}
            <section id="form" x-show="tab === 'form'" x-cloak class="scroll-mt-24">
                @if (! $paid['joinForm'])
                    @include('meet.partials.locked', ['what' => 'Ask for a name, e-mail, phone and your own questions before people join, and send reminders'])
                @else
                    <x-ui.card>
                        <form method="POST" action="{{ route('meetings.join-form', $room->id) }}" class="space-y-6"
                            x-data="{
                                form: @js($formState),
                                add() { if (this.form.fields.length < {{ MeetJoinForms::MAX_FIELDS }}) this.form.fields.push({ id: 'q' + Date.now().toString(36), label: '', type: 'text', required: false, optionsText: '' }); },
                                remove(i) { this.form.fields.splice(i, 1); },
                                move(i, d) { const j = i + d; if (j < 0 || j >= this.form.fields.length) return; const f = this.form.fields.splice(i, 1)[0]; this.form.fields.splice(j, 0, f); },
                            }">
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
                                            People register ahead at your link, get their own link by e-mail{{ $paid['reminders'] ? ' and the reminders you pick below' : '' }}.
                                        @else
                                            This meeting has no date, so people fill it in right before they come in. Set a date to send reminders and use a thank-you link.
                                        @endif
                                    </span>
                                </span>
                            </label>

                            <div>
                                <label for="jf-intro" class="field-label">A line above the form <span class="font-normal text-ink-500">(optional)</span></label>
                                <textarea id="jf-intro" name="intro" rows="2" maxlength="300" class="field" x-model="form.intro" placeholder="e.g. Tell us a little about you so we can make the session useful."></textarea>
                            </div>

                            <div>
                                <p class="field-label">Questions</p>
                                <p class="field-hint -mt-1 mb-3">Name and e-mail are always asked.</p>
                                <div class="mb-3 flex flex-wrap items-center gap-3 rounded-xl bg-ink-50 p-3 ring-1 ring-ink-100">
                                    <span class="text-sm font-semibold text-ink-800">Mobile number</span>
                                    @foreach (MeetJoinForms::PHONE as $value => $label)
                                        <label class="inline-flex items-center gap-1.5 text-sm text-ink-700"><input type="radio" name="phone" value="{{ $value }}" class="radio" x-model="form.phone"> {{ $label }}</label>
                                    @endforeach
                                </div>
                                <div class="space-y-3">
                                    <template x-for="(field, i) in form.fields" :key="field.id">
                                        <div class="rounded-2xl p-4 ring-1 ring-ink-200">
                                            <input type="hidden" :name="`fields[${i}][id]`" :value="field.id">
                                            <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_170px]">
                                                <input class="field" :name="`fields[${i}][label]`" x-model="field.label" maxlength="120" placeholder="Question, e.g. Company" :aria-label="`Question ${i + 1}`">
                                                <select class="field" :name="`fields[${i}][type]`" x-model="field.type" aria-label="Answer type">
                                                    @foreach (MeetJoinForms::FIELD_TYPES as $value => $label)
                                                        <option value="{{ $value }}">{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <textarea class="field mt-3" rows="3" :name="`fields[${i}][options]`" x-model="field.optionsText" x-show="field.type === 'select'" placeholder="One choice per line"></textarea>
                                            <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                                                <label class="inline-flex items-center gap-2 text-sm text-ink-700"><input type="checkbox" class="checkbox" value="1" :name="`fields[${i}][required]`" x-model="field.required"> <span x-text="field.type === 'checkbox' ? 'Must be ticked' : 'Required'"></span></label>
                                                <div class="flex gap-1">
                                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="move(i, -1)" :disabled="i === 0" aria-label="Move up"><x-lucide-arrow-up class="size-3.5" /></button>
                                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="move(i, 1)" :disabled="i === form.fields.length - 1" aria-label="Move down"><x-lucide-arrow-down class="size-3.5" /></button>
                                                    <button type="button" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50" x-on:click="remove(i)" aria-label="Remove question"><x-lucide-trash-2 class="size-3.5" /></button>
                                                </div>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                                <button type="button" class="btn btn-light btn-sm mt-3" x-on:click="add()" x-show="form.fields.length < {{ MeetJoinForms::MAX_FIELDS }}"><x-lucide-plus class="size-3.5" /> Add a question</button>
                            </div>

                            <div class="grid gap-6 border-t border-ink-100 pt-6 md:grid-cols-2">
                                <div>
                                    <p class="field-label">E-mail reminders</p>
                                    @if (! $scheduled)
                                        <p class="text-sm text-ink-500">Set a date and time for this meeting (Meetings &gt; Edit) to send reminders.</p>
                                    @endif
                                    <div class="mt-1 space-y-2">
                                        @foreach (MeetJoinForms::REMINDER_OFFSETS as $minutes => $label)
                                            <label class="flex items-center gap-2 text-sm text-ink-700"><input type="checkbox" name="reminders[]" value="{{ $minutes }}" class="checkbox" @checked(in_array($minutes, $reminderState, true)) @disabled(! $scheduled || ! $paid['reminders'])> {{ $label }}</label>
                                        @endforeach
                                    </div>
                                    <p class="field-hint">To everyone who registered, with their personal link.</p>
                                </div>
                                <div>
                                    <label for="jf-redirect" class="field-label">Thank-you link <span class="font-normal text-ink-500">(optional)</span></label>
                                    <input id="jf-redirect" name="redirectUrl" type="url" class="field" maxlength="500" x-model="form.redirectUrl" placeholder="https://yoursite.com/thank-you" @disabled(! $scheduled || ! $paid['redirect'])>
                                    <p class="field-hint">After registering, people go to this page instead of ours. Not used when they register within {{ MeetJoinForms::STRAIGHT_IN_MINUTES }} minutes of the start: they go straight in.</p>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-ink-100 pt-5">
                                <a href="{{ route('room.register', $room->code) }}" target="_blank" rel="noopener" class="text-sm font-semibold text-brand-700 hover:underline" x-show="form.enabled">Preview the form <x-lucide-external-link class="inline size-3.5" /></a>
                                <x-ui.button type="submit" icon="check">Save join form</x-ui.button>
                            </div>
                        </form>
                    </x-ui.card>
                @endif
            </section>

            {{-- Webhook --}}
            <section id="webhook" x-show="tab === 'webhook'" x-cloak class="scroll-mt-24">
                @if (! $paid['webhooks'])
                    @include('meet.partials.locked', ['what' => 'Send everyone who registers or joins to your CRM, sheet or automation tool'])
                @else
                    <x-ui.card>
                        <h2 class="text-lg font-bold text-ink-900">Webhook</h2>
                        <p class="mt-1 text-sm text-ink-600">When someone registers or comes into this meeting, Meetly sends their details as JSON to your URL — Zapier, Make, n8n, your CRM or your own app.</p>
                        <form method="POST" action="{{ route('meetings.webhook', $room->id) }}" class="mt-5 space-y-4">
                            @csrf @method('PUT')
                            <div>
                                <label for="wh-url" class="field-label">Webhook URL</label>
                                <input id="wh-url" name="webhookUrl" type="url" class="field font-mono text-sm" maxlength="500" value="{{ old('webhookUrl', $room->webhookUrl) }}" placeholder="https://hooks.example.com/meetly">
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
                            <p class="mt-4 rounded-xl p-3 text-sm ring-1 {{ ($webhookLog['ok'] ?? false) ? 'bg-emerald-50 text-emerald-800 ring-emerald-100' : 'bg-amber-50 text-amber-900 ring-amber-200' }}">
                                Last delivery: <strong>{{ $webhookLog['event'] ?? '' }}</strong>,
                                {{ isset($webhookLog['at']) ? \Illuminate\Support\Carbon::parse($webhookLog['at'])->diffForHumans() : '' }} —
                                {{ ($webhookLog['ok'] ?? false) ? 'answered ' . ($webhookLog['status'] ?? '') : ($webhookLog['error'] ?? 'failed') }}
                            </p>
                        @endif

                        <details class="mt-6 rounded-2xl bg-ink-50 p-4 text-sm ring-1 ring-ink-100">
                            <summary class="cursor-pointer font-semibold text-ink-900">What Meetly sends</summary>
                            <p class="mt-3 text-ink-600">A POST with JSON. Events: <code>registration.created</code>, <code>participant.joined</code>{{ $room->bookingId ? ', booking.created, booking.cancelled' : '' }} and <code>test</code>. Check it came from Meetly: <code>X-Meetly-Signature</code> is <code>sha256=</code> + HMAC-SHA256 of <code>"{X-Meetly-Timestamp}.{body}"</code> with your secret.</p>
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
                @endif
            </section>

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
        </div>
    </div>
</x-layouts.app>
