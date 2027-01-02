{{-- A booking page's settings (/bookings/pages/create, /bookings/pages/{id}/edit; BookingPagesController): the name
     and link, length, the host's time zone and weekly hours, breaks, notice, how far ahead, reminders, questions
     (the join form's format), a thank-you link, a webhook, and on/off. --}}
@php
    use App\Models\BookingPage;
    use App\Services\Meet\MeetJoinForms;
    use App\Support\MeetTime;
    $editing = $page->exists;
    $oldAvailability = old('availability');
    $days = [];
    foreach (BookingPage::DAYS as $key => $label) {
        $row = $availability[$key];
        $o = is_array($oldAvailability) ? (array) ($oldAvailability[$key] ?? []) : null;
        $days[$key] = [
            'label' => $label,
            'on' => $o !== null ? ! empty($o['on']) : $row['on'],
            'start' => $o['start'] ?? $row['ranges'][0][0],
            'end' => $o['end'] ?? $row['ranges'][0][1],
            'split' => $o !== null ? ! empty($o['start2']) : isset($row['ranges'][1]),
            'start2' => $o['start2'] ?? ($row['ranges'][1][0] ?? '13:00'),
            'end2' => $o['end2'] ?? ($row['ranges'][1][1] ?? '17:00'),
        ];
    }
    $oldFields = old('fields');
    $fieldRows = is_array($oldFields)
        ? array_values(array_map(fn ($f) => ['id' => (string) ($f['id'] ?? ''), 'label' => (string) ($f['label'] ?? ''), 'type' => (string) ($f['type'] ?? 'text'), 'required' => ! empty($f['required']), 'optionsText' => (string) ($f['options'] ?? '')], array_filter($oldFields, 'is_array')))
        : array_map(fn ($f) => ['id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'required' => $f['required'], 'optionsText' => $f['optionsText']], $fields);
    $chosenOffsets = array_map('intval', (array) old('reminders', old('_token') ? [] : $offsets));
    $selectedZone = old('timezone', $page->zone());
@endphp
<x-layouts.app :title="$editing ? 'Edit booking page' : 'New booking page'" :heading="$editing ? 'Edit booking page' : 'New booking page'" subheading="Clients see your free times in their own time zone. Every booking becomes a meeting in yours.">
    <x-slot:actions>
        <a href="{{ route('bookings.index') }}" class="btn btn-ghost"><x-lucide-arrow-left class="size-4" /> Bookings</a>
        @if ($editing)
            <button type="button" class="btn btn-light" x-on:click="Meetly.copy(@js($page->publicUrl()), 'Booking link copied')"><x-lucide-link class="size-4" /> Copy link</button>
            <a href="{{ $page->publicUrl() }}" target="_blank" rel="noopener" class="btn btn-light"><x-lucide-external-link class="size-4" /> Open page</a>
        @endif
    </x-slot:actions>

    <form method="POST" action="{{ $editing ? route('bookings.update', $page->id) : route('bookings.store') }}" class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]" novalidate
        x-data="{
            title: @js(old('title', $page->title)),
            slug: @js(old('slug', $page->slug)),
            slugTouched: @js($editing || filled(old('slug'))),
            days: @js($days),
            fields: @js($fieldRows),
            types: @js(MeetJoinForms::FIELD_TYPES),
            webhook: @js(old('webhookUrl', $page->webhookUrl)),
            slugify(s) { return String(s || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60); },
            addField() { if (this.fields.length < {{ MeetJoinForms::MAX_FIELDS }}) this.fields.push({ id: '', label: '', type: 'text', required: false, optionsText: '' }); },
            move(i, d) { const j = i + d; if (j < 0 || j >= this.fields.length) return; const f = this.fields.splice(i, 1)[0]; this.fields.splice(j, 0, f); },
            copyWeekdays() { const m = this.days.mon; ['tue', 'wed', 'thu', 'fri'].forEach((k) => Object.assign(this.days[k], { on: m.on, start: m.start, end: m.end, split: m.split, start2: m.start2, end2: m.end2 })); },
        }"
        x-init="$watch('title', (t) => { if (!slugTouched) slug = slugify(t) })">
        @csrf
        @if ($editing) @method('PUT') @endif

        <div class="space-y-6">
            @if ($errors->any())
                <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
                    <p class="font-semibold">Please check the form:</p>
                    <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                </div>
            @endif

            <x-ui.card>
                <h2 class="text-lg font-bold text-ink-900">The meeting</h2>
                <div class="mt-5 space-y-4">
                    <div>
                        <label for="bp-title" class="field-label">Name</label>
                        <input id="bp-title" name="title" class="field" maxlength="120" required x-model="title" placeholder="e.g. 30-minute consultation">
                    </div>
                    <div>
                        <label for="bp-slug" class="field-label">Link</label>
                        {{-- on a phone the site's address sits on its own line above the name, so the name keeps the width --}}
                        <div class="flex flex-wrap items-center rounded-xl ring-1 ring-ink-200 focus-within:ring-2 focus-within:ring-brand-500 sm:flex-nowrap">
                            <span class="w-full truncate pt-2 pl-3 font-mono text-xs text-ink-500 sm:w-auto sm:shrink-0 sm:pt-0">{{ preg_replace('#^https?://#', '', url('/book')) }}/</span>
                            <input id="bp-slug" name="slug" class="min-w-0 flex-1 border-0 bg-transparent py-2.5 pr-3 pl-3 font-mono text-sm focus:ring-0 sm:pl-0.5" maxlength="60" x-model="slug" x-on:input="slugTouched = true" placeholder="your-name">
                        </div>
                        <p class="field-hint">Small letters, numbers and dashes. Changing it breaks links you already shared.</p>
                    </div>
                    <div>
                        <label for="bp-desc" class="field-label">Description <span class="font-normal text-ink-500">(optional)</span></label>
                        <textarea id="bp-desc" name="description" rows="3" class="field" maxlength="2000" placeholder="What the meeting is for, and how to prepare.">{{ old('description', $page->description) }}</textarea>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="bp-duration" class="field-label">Length</label>
                            <select id="bp-duration" name="durationMinutes" class="field">
                                @foreach (BookingPage::DURATIONS as $minutes => $label)
                                    <option value="{{ $minutes }}" @selected((int) old('durationMinutes', $page->durationMinutes) === $minutes)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="bp-tz" class="field-label">Your time zone</label>
                            <select id="bp-tz" name="timezone" class="field">
                                @foreach ($zones as $zone)
                                    <option value="{{ $zone }}" @selected($selectedZone === $zone)>{{ MeetTime::zoneName($zone) }} ({{ $zone }})</option>
                                @endforeach
                            </select>
                            <p class="field-hint">Your hours below are in this zone. Clients see them in theirs.</p>
                        </div>
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-bold text-ink-900">When you’re available</h2>
                        <p class="mt-1 text-sm text-ink-600">Each week, in your time zone. Your scheduled meetings and other bookings are blocked out on their own.</p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="copyWeekdays()"><x-lucide-copy class="size-3.5" /> Copy Monday to weekdays</button>
                </div>
                <div class="mt-5 divide-y divide-ink-100">
                    <template x-for="(day, key) in days" :key="key">
                        <div class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:gap-4">
                            <label class="flex w-36 shrink-0 items-center gap-2 text-sm font-semibold text-ink-800">
                                <input type="checkbox" class="checkbox" :name="`availability[${key}][on]`" value="1" x-model="day.on">
                                <span x-text="day.label"></span>
                            </label>
                            <div class="flex flex-1 flex-wrap items-center gap-2" x-show="day.on">
                                <input type="time" class="field w-32" step="900" :name="`availability[${key}][start]`" x-model="day.start" :aria-label="day.label + ' from'">
                                <span class="text-ink-500">–</span>
                                <input type="time" class="field w-32" step="900" :name="`availability[${key}][end]`" x-model="day.end" :aria-label="day.label + ' until'">
                                <template x-if="day.split">
                                    <span class="flex items-center gap-2">
                                        <span class="text-xs text-ink-500">and</span>
                                        <input type="time" class="field w-32" step="900" :name="`availability[${key}][start2]`" x-model="day.start2" :aria-label="day.label + ' second from'">
                                        <span class="text-ink-500">–</span>
                                        <input type="time" class="field w-32" step="900" :name="`availability[${key}][end2]`" x-model="day.end2" :aria-label="day.label + ' second until'">
                                    </span>
                                </template>
                                <button type="button" class="btn btn-ghost btn-sm" x-on:click="day.split = !day.split" x-text="day.split ? 'One block' : 'Add a break'"></button>
                            </div>
                            <span class="text-sm text-ink-500" x-show="!day.on">Unavailable</span>
                        </div>
                    </template>
                </div>
                @error('availability')<p class="field-error">{{ $message }}</p>@enderror

                <div class="mt-5 grid gap-4 sm:grid-cols-3">
                    <div>
                        <label for="bp-buffer" class="field-label">Break between meetings</label>
                        <select id="bp-buffer" name="bufferMinutes" class="field">
                            @foreach (BookingPage::BUFFERS as $minutes => $label)
                                <option value="{{ $minutes }}" @selected((int) old('bufferMinutes', $page->bufferMinutes) === $minutes)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="bp-notice" class="field-label">Minimum notice</label>
                        <select id="bp-notice" name="minNoticeMinutes" class="field">
                            @foreach (BookingPage::NOTICES as $minutes => $label)
                                <option value="{{ $minutes }}" @selected((int) old('minNoticeMinutes', $page->minNoticeMinutes) === $minutes)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="bp-ahead" class="field-label">How far ahead</label>
                        <select id="bp-ahead" name="maxDaysAhead" class="field">
                            @foreach (BookingPage::AHEAD as $daysAhead => $label)
                                <option value="{{ $daysAhead }}" @selected((int) old('maxDaysAhead', $page->maxDaysAhead) === $daysAhead)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card>
                <h2 class="text-lg font-bold text-ink-900">Questions</h2>
                <p class="mt-1 text-sm text-ink-600">Name and e-mail are always asked. Add what you need to prepare.</p>
                <div class="mt-5 max-w-xs">
                    <label for="bp-phone" class="field-label">Mobile number</label>
                    <select id="bp-phone" name="phone" class="field">
                        @foreach (MeetJoinForms::PHONE as $key => $label)
                            <option value="{{ $key }}" @selected(old('phone', $phone) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mt-4 space-y-3">
                    <template x-for="(field, i) in fields" :key="i">
                        <div class="rounded-2xl bg-ink-50 p-3 ring-1 ring-ink-100">
                            <input type="hidden" :name="`fields[${i}][id]`" :value="field.id">
                            <div class="flex flex-col gap-2 sm:flex-row">
                                <input class="field flex-1" :name="`fields[${i}][label]`" x-model="field.label" maxlength="120" placeholder="Question, e.g. What would you like to talk about?" :aria-label="'Question ' + (i + 1)">
                                <select class="field sm:w-40" :name="`fields[${i}][type]`" x-model="field.type" aria-label="Answer type">
                                    <template x-for="(label, key) in types" :key="key"><option :value="key" x-text="label" :selected="field.type === key"></option></template>
                                </select>
                            </div>
                            <textarea class="field mt-2" rows="2" :name="`fields[${i}][options]`" x-model="field.optionsText" x-show="field.type === 'select'" placeholder="One choice per line"></textarea>
                            <div class="mt-2 flex items-center justify-between gap-2">
                                <label class="flex items-center gap-2 text-sm text-ink-700"><input type="checkbox" class="checkbox" :name="`fields[${i}][required]`" value="1" x-model="field.required"> Required</label>
                                <span class="flex gap-1">
                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="move(i, -1)" aria-label="Move up"><x-lucide-arrow-up class="size-3.5" /></button>
                                    <button type="button" class="btn btn-ghost btn-sm" x-on:click="move(i, 1)" aria-label="Move down"><x-lucide-arrow-down class="size-3.5" /></button>
                                    <button type="button" class="btn btn-ghost btn-sm text-red-600" x-on:click="fields.splice(i, 1)" aria-label="Remove"><x-lucide-trash-2 class="size-3.5" /></button>
                                </span>
                            </div>
                        </div>
                    </template>
                </div>
                <button type="button" class="btn btn-light btn-sm mt-3" x-on:click="addField()" x-show="fields.length < {{ MeetJoinForms::MAX_FIELDS }}"><x-lucide-plus class="size-3.5" /> Add a question</button>
            </x-ui.card>

            {{-- its bookers in the host's contacts (App\Services\Crm\Crm), the same settings as a meeting's Contacts step --}}
            <x-ui.card data-booking-crm>
                <h2 class="text-lg font-bold text-ink-900">Contacts</h2>
                <p class="mt-1 mb-4 text-sm text-ink-600">Save the people who book to your contacts, with tags and their answers. New questions are kept in fields of their own name.</p>
                <x-crm.settings-fields :crm="$crm" what="booking page" modal="crm-page-tags" />
            </x-ui.card>
        </div>

        <div class="space-y-6">
            <x-ui.card>
                <label class="flex items-start gap-3">
                    <input type="checkbox" name="isActive" value="1" class="checkbox mt-0.5" @checked(old('_token') ? old('isActive') : $page->isActive)>
                    <span class="text-sm"><span class="font-semibold text-ink-900">Taking bookings</span><span class="block text-ink-600">Turn it off to pause the page without deleting it.</span></span>
                </label>
            </x-ui.card>

            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">E-mail reminders</h2>
                <p class="mt-1 text-sm text-ink-600">Sent to the client and to you, with the meeting link.</p>
                <div class="mt-3 space-y-2">
                    @foreach (MeetJoinForms::REMINDER_OFFSETS as $minutes => $label)
                        <label class="flex items-center gap-2 text-sm text-ink-800"><input type="checkbox" name="reminders[]" value="{{ $minutes }}" class="checkbox" @checked(in_array($minutes, $chosenOffsets, true))> {{ ucfirst($label) }}</label>
                    @endforeach
                </div>
            </x-ui.card>

            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">After booking</h2>
                <div class="mt-3">
                    <label for="bp-redirect" class="field-label">Thank-you link <span class="font-normal text-ink-500">(optional)</span></label>
                    <input id="bp-redirect" name="redirectUrl" type="url" class="field" maxlength="500" value="{{ old('redirectUrl', $page->redirectUrl) }}" placeholder="https://yoursite.com/thanks">
                    <p class="field-hint">Send clients to your own page instead of ours. They still get the e-mail with their link.</p>
                </div>
            </x-ui.card>

            <x-ui.card>
                <h2 class="text-base font-bold text-ink-900">Webhook</h2>
                <p class="mt-1 text-sm text-ink-600">We POST each booking (and cancellation, and when they join) to your app as JSON.</p>
                <div class="mt-3">
                    <label for="bp-webhook" class="field-label">URL <span class="font-normal text-ink-500">(optional)</span></label>
                    <input id="bp-webhook" name="webhookUrl" type="url" class="field font-mono text-xs" maxlength="500" x-model="webhook" placeholder="https://hooks.example.com/lemonjuice">
                </div>
                @if ($page->webhookSecret)
                    <div class="mt-3">
                        <label class="field-label" for="bp-secret">Signing secret</label>
                        <div class="flex gap-2">
                            <input id="bp-secret" class="field font-mono text-xs" value="{{ $page->webhookSecret }}" readonly onclick="this.select()">
                            <button type="button" class="btn btn-light btn-sm shrink-0" x-on:click="Meetly.copy(@js($page->webhookSecret), 'Secret copied')"><x-lucide-copy class="size-3.5" /></button>
                        </div>
                        <p class="field-hint">Check X-Meetly-Signature: sha256 HMAC of “timestamp.body” with this secret.</p>
                        <label class="mt-2 flex items-center gap-2 text-sm text-ink-700"><input type="checkbox" name="newSecret" value="1" class="checkbox"> Make a new secret</label>
                    </div>
                @else
                    <p class="field-hint" x-show="webhook">We’ll make a signing secret when you save.</p>
                @endif
            </x-ui.card>

            <div class="flex flex-col gap-2">
                <button type="submit" class="btn btn-primary btn-lg"><x-lucide-check class="size-5" /> {{ $editing ? 'Save changes' : 'Create booking page' }}</button>
                <a href="{{ route('bookings.index') }}" class="btn btn-ghost">Cancel</a>
            </div>
        </div>
    </form>
</x-layouts.app>
