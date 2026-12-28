{{-- One contact (Contacts\ContactsController@show): who they are (e-mail, name, phone, tags, notes, contact fields: all
     editable), how much they took part, and what they did in each meeting, webinar or booking, the latest first
     (App\Services\Crm\Involvement): registered, each visit in and out, how long of the run, what they clicked and typed,
     poll answers, questions, chat, raised hands, certificates. --}}
@php
    use App\Models\CrmContact;
    $values = (array) $contact->fields;
    $contactErrors = $errors->getBag('contact');
    $was = fn (string $key, $default) => $contactErrors->any() ? old($key, $default) : $default;
@endphp
<x-layouts.app area="contacts" :title="$contact->displayName()" :heading="$contact->displayName()" :subheading="$contact->email">
    <x-slot:actions>
        <a href="{{ route('contacts.index') }}" class="btn btn-ghost"><x-lucide-arrow-left class="size-4" /> Contacts</a>
        <a href="mailto:{{ $contact->email }}" class="btn btn-light"><x-lucide-mail class="size-4" /> E-mail them</a>
    </x-slot:actions>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_400px]">
        {{-- What they did --}}
        <div class="min-w-0 space-y-6">
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ([
                    ['Meetings', number_format($counts['meetings']), 'calendar-days'],
                    ['Visits', number_format($counts['visits']), 'log-in'],
                    ['Time in', \App\Services\Crm\Involvement::minutes($counts['minutes'] * 60), 'clock'],
                    ['Product clicks & codes', number_format($counts['clicks']), 'mouse-pointer-click'],
                ] as [$label, $value, $icon])
                    <x-ui.card padding="p-4">
                        <p class="flex items-center gap-1.5 text-xs font-semibold text-ink-500"><x-dynamic-component :component="'lucide-' . $icon" class="size-3.5" /> {{ $label }}</p>
                        <p class="mt-1 text-2xl font-extrabold text-ink-900 tabular-nums">{{ $value }}</p>
                    </x-ui.card>
                @endforeach
            </div>

            {{-- How engaged they are (App\Services\Crm\Engagement): the score, what made it, the numbers behind it --}}
            @php($e = $engagement)
            @php($partNames = ['stayed' => 'Staying', 'back' => 'Coming back', 'part' => 'Taking part', 'clicked' => 'Clicking a product', 'code' => 'Typing a code', 'missed' => 'Missed'])
            <x-ui.card data-contact-engagement>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold text-ink-900">Engagement</h2>
                        <p class="text-sm text-ink-600">
                            {{ $e['events'] }} {{ $e['events'] === 1 ? 'event' : 'events' }}
                            @if ($e['shareCount']) · stayed {{ (int) round($e['shareSum'] * 100 / $e['shareCount']) }}% on average @endif
                            · {{ $e['actions'] }} {{ $e['actions'] === 1 ? 'chat message, poll answer or question' : 'chat messages, poll answers and questions' }}
                            @if ($e['registered']) · registered for {{ $e['registered'] }}@if ($e['missed']), missed {{ $e['missed'] }}@endif @endif
                        </p>
                    </div>
                    <x-crm.score :stats="$e" size="lg" />
                </div>
                <dl class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-3">
                    @foreach ($e['points'] as $part => $points)
                        <div class="rounded-xl bg-ink-50 px-3 py-2" data-points="{{ $part }}">
                            <dt class="text-xs font-semibold text-ink-600">{{ $partNames[$part] }}</dt>
                            <dd class="text-sm font-bold text-ink-900 tabular-nums">{{ $points > 0 ? '+' : '' }}{{ $points }} <span class="font-medium text-ink-500">{{ $part === 'missed' ? 'down to' : 'of' }} {{ \App\Services\Crm\Engagement::WEIGHTS[$part] }}</span></dd>
                        </div>
                    @endforeach
                </dl>
                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer font-semibold text-brand-700">How the score works</summary>
                    <ul class="mt-2 space-y-1 text-ink-700">
                        @foreach (\App\Services\Crm\Engagement::explained() as [$points, $words])
                            <li class="flex gap-2"><b class="w-20 shrink-0 text-ink-900 tabular-nums">{{ $points }}</b><span>{{ $words }}</span></li>
                        @endforeach
                    </ul>
                    @if ($paid ?? false)
                        <a href="{{ route('contacts.analytics') }}" class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-brand-700 hover:underline">Everyone’s scores in Customer analytics <x-lucide-arrow-right class="size-3" /></a>
                    @endif
                </details>
            </x-ui.card>

            <x-ui.card padding="p-0">
                <div class="border-b border-ink-100 px-5 py-4 sm:px-6">
                    <h2 class="text-base font-bold text-ink-900">What they did</h2>
                    <p class="text-sm text-ink-600">Each meeting, webinar and booking, the latest first. Times are Philippine time.</p>
                </div>
                @if ($meetings === [])
                    <p class="px-5 py-8 text-sm text-ink-500 sm:px-6">Nothing yet. What they do in your meetings and webinars shows here.</p>
                @else
                    <ol class="divide-y divide-ink-100" data-contact-timeline>
                        @foreach ($meetings as $m)
                            <li class="px-5 py-4 sm:px-6" x-data="{ open: {{ $loop->first ? 'true' : 'false' }} }" data-timeline-meeting="{{ $m['room']['id'] ?? 0 }}">
                                <div class="flex items-start gap-3">
                                    <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700">
                                        <x-dynamic-component :component="'lucide-' . (($m['room']['mode'] ?? '') === 'webinar' ? 'presentation' : 'video')" class="size-4" />
                                    </span>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                            @if ($m['room'])
                                                <a href="{{ $m['room']['url'] }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $m['title'] }}</a>
                                            @else
                                                <span class="font-semibold text-ink-900">{{ $m['title'] }}</span>
                                            @endif
                                            <span class="text-xs text-ink-500">{{ $m['at']->copy()->timezone(\App\Support\MeetTime::HOME)->format('M j, Y') }}</span>
                                        </div>
                                        <p class="mt-1 text-sm leading-6 text-ink-700" data-timeline-summary>{{ implode(' · ', $m['summary']) }}</p>
                                        <button type="button" class="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-brand-700 hover:underline" x-on:click="open = ! open" :aria-expanded="open">
                                            <x-lucide-chevron-down class="size-3.5 transition" ::class="open && 'rotate-180'" /> <span x-text="open ? 'Hide each moment' : 'Each moment ({{ count($m['lines']) }})'"></span>
                                        </button>
                                        <ol class="mt-2 space-y-1.5 border-l-2 border-ink-100 pl-4" x-show="open" x-cloak>
                                            @foreach ($m['lines'] as $line)
                                                <li class="flex items-start gap-2 text-sm text-ink-700">
                                                    <x-dynamic-component :component="'lucide-' . $line['icon']" class="mt-0.5 size-4 shrink-0 text-ink-400" />
                                                    <span class="min-w-0 flex-1">{{ $line['text'] }}</span>
                                                    <span class="hidden shrink-0 text-xs text-ink-500 sm:block">{{ $line['at'] }}</span>
                                                </li>
                                            @endforeach
                                        </ol>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-ui.card>
        </div>

        {{-- Who they are --}}
        <div class="space-y-6">
            <x-ui.card>
                <form method="POST" action="{{ route('contacts.update', $contact->id) }}" class="space-y-4" data-contact-form>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="tagsSent" value="1">
                    <div class="flex items-center gap-3">
                        <span class="grid size-12 shrink-0 place-items-center rounded-full bg-lemon-100 text-base font-bold text-lemon-900">{{ $contact->initials() }}</span>
                        <div class="min-w-0">
                            <p class="truncate font-bold text-ink-900">{{ $contact->displayName() }}</p>
                            <p class="text-xs text-ink-500">{{ CrmContact::SOURCES[$contact->source] ?? $contact->source }} · first seen {{ $contact->first_seen_at?->timezone(\App\Support\MeetTime::HOME)->format('M j, Y') ?? '—' }}</p>
                        </div>
                    </div>
                    @if ($contactErrors->any())
                        <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $contactErrors->first() }}</div>
                    @endif
                    <div>
                        <label for="c-email" class="field-label">E-mail</label>
                        <input id="c-email" name="email" type="email" class="field" maxlength="190" required value="{{ $was('email', $contact->email) }}">
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1 2xl:grid-cols-2">
                        <div>
                            <label for="c-name" class="field-label">Name</label>
                            <input id="c-name" name="name" class="field" maxlength="120" value="{{ $was('name', $contact->name) }}">
                        </div>
                        <div>
                            <label for="c-phone" class="field-label">Phone</label>
                            <input id="c-phone" name="phone" type="tel" class="field" maxlength="40" value="{{ $was('phone', $contact->phone) }}">
                        </div>
                    </div>
                    <div>
                        <p class="field-label">Tags</p>
                        <x-crm.tag-picker :tags="$tags->map->toClient()->all()" :selected="$contact->tags->pluck('id')->all()" modal="contact-tags" label="Their tags" />
                        @if ($contact->tags->contains(fn ($t) => $t->pivot->auto))
                            <p class="field-hint">Tags with a meeting’s name were put on by that meeting’s Contacts step.</p>
                        @endif
                    </div>
                    @if ($fields->isNotEmpty())
                        <div class="space-y-3 border-t border-ink-100 pt-4" role="group" aria-labelledby="c-fields" data-contact-fields>
                            <p id="c-fields" class="field-label">Fields</p>
                            @foreach ($fields as $field)
                                <div>
                                    <label for="cf-{{ $field->key }}" class="text-xs font-semibold text-ink-600">{{ $field->label }}</label>
                                    @if ($field->type === 'textarea')
                                        <textarea id="cf-{{ $field->key }}" name="fields[{{ $field->key }}]" rows="2" class="field" maxlength="2000">{{ $was('fields.' . $field->key, $values[$field->key] ?? '') }}</textarea>
                                    @elseif ($field->type === 'yes_no' || ($field->type === 'choice' && $field->options))
                                        {{-- a window of its choices (meet-choices.js); a value from before that is no longer a choice stays one --}}
                                        @php($now = (string) $was('fields.' . $field->key, $values[$field->key] ?? ''))
                                        @php($choices = $field->type === 'yes_no' ? ['Yes', 'No'] : (array) $field->options)
                                        <select id="cf-{{ $field->key }}" name="fields[{{ $field->key }}]" class="field">
                                            <option value="">Not said</option>
                                            @foreach (array_unique(array_merge($choices, $now !== '' ? [$now] : [])) as $option)
                                                <option value="{{ $option }}" @selected($now === $option)>{{ $option }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <input id="cf-{{ $field->key }}" name="fields[{{ $field->key }}]" class="field" maxlength="2000"
                                            type="{{ ['email' => 'email', 'phone' => 'tel', 'url' => 'url'][$field->type] ?? 'text' }}"
                                            value="{{ $was('fields.' . $field->key, $values[$field->key] ?? '') }}">
                                    @endif
                                </div>
                            @endforeach
                            <p class="text-xs text-ink-500"><a href="{{ route('contacts.fields.index') }}" class="font-semibold text-brand-700 hover:underline">Add or change fields</a></p>
                        </div>
                    @endif
                    <div class="border-t border-ink-100 pt-4">
                        <label for="c-notes" class="field-label">Notes</label>
                        <textarea id="c-notes" name="notes" rows="4" class="field" maxlength="5000" placeholder="Only you see these.">{{ $was('notes', $contact->notes) }}</textarea>
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" class="btn btn-primary"><x-lucide-check class="size-4" /> Save</button>
                    </div>
                </form>
            </x-ui.card>

            <form method="POST" action="{{ route('contacts.destroy', $contact->id) }}" class="flex justify-end"
                data-confirm="Delete {{ $contact->displayName() }}?" data-confirm-body="They and what they did in your meetings are deleted from your contacts for good. Their registrations, bookings and your reports stay." data-confirm-ok="Delete">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-ghost text-red-600" data-contact-delete><x-lucide-trash-2 class="size-4" /> Delete this contact</button>
            </form>
        </div>
    </div>
</x-layouts.app>
