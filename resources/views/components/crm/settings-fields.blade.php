@props(['crm', 'what' => 'meeting', 'modal' => 'crm-room-tags'])
{{-- Whether the people of a meeting, webinar or booking page go to the host's contacts, with which tags and where their
     answers go (App\Services\Crm\Crm). Sends crm[on], crm[tagRoom], crm[tags][], crm[newTags][], crm[fields] and
     crm[map][question id] inside the form around it. $crm: App\Http\Controllers\Contacts\RoomContactsController::forPage
     (settings, tags, fields, mapping, tagName); $what: "meeting", "webinar" or "booking page". --}}
@php
    $s = $crm['settings'];
@endphp
<div class="space-y-5" x-data="{ on: @js($s['on']), keep: @js($s['fields']) }" data-crm-settings>
    <label class="flex cursor-pointer items-center gap-3 rounded-xl bg-ink-50 px-4 py-3 ring-1 ring-ink-100">
        <input type="hidden" name="crm[on]" value="0">
        <input type="checkbox" name="crm[on]" value="1" class="checkbox" x-model="on" data-crm-on>
        <span class="text-sm font-semibold text-ink-900">Add people to my contacts</span>
    </label>
    <p class="-mt-3 text-xs text-ink-500">
        Everyone who {{ $what === 'booking page' ? 'books a time' : 'registers or comes in' }} with an e-mail is saved, once: the same e-mail is the same person, so nothing is kept twice and nothing is wiped.
        @if ($what !== 'booking page')
            Guests who only type a name, with no join form and not signed in to LemonJuice, can’t be saved: turn the join form on to save everyone.
        @endif
    </p>

    <div class="space-y-5" :class="on ? '' : 'pointer-events-none opacity-50'" :aria-disabled="! on">
        <fieldset class="space-y-3">
            <legend class="field-label">Tags</legend>
            <label class="flex items-start gap-3 text-sm text-ink-800">
                <input type="hidden" name="crm[tagRoom]" value="0">
                <input type="checkbox" name="crm[tagRoom]" value="1" class="checkbox mt-0.5" @checked($s['tagRoom']) data-crm-tag-room>
                <span>Tag them with this {{ $what }}’s name: <x-crm.tag :tag="['name' => $crm['tagName'], 'color' => 'lemon']" size="xs" /></span>
            </label>
            <div>
                <p class="mb-1.5 text-sm text-ink-800">And these tags:</p>
                <x-crm.tag-picker name="crm[tags]" new-name="crm[newTags]" :tags="$crm['tags']" :selected="$s['tags']" :modal="$modal" label="Tags for its people" empty="No more tags." />
            </div>
        </fieldset>

        <fieldset class="space-y-3">
            <legend class="field-label">Answers</legend>
            <label class="flex items-start gap-3 text-sm text-ink-800">
                <input type="hidden" name="crm[fields]" value="0">
                <input type="checkbox" name="crm[fields]" value="1" class="checkbox mt-0.5" x-model="keep" data-crm-fields>
                <span><b>Save their {{ $what === 'booking page' ? 'answers' : 'join-form answers' }} as contact fields.</b> <span class="text-ink-600">A newer answer replaces an older one; an empty one never wipes it.</span></span>
            </label>
            @if ($crm['mapping'] === [])
                <p class="rounded-xl bg-ink-50 px-4 py-3 text-sm text-ink-600 ring-1 ring-ink-100">
                    {{ $what === 'booking page' ? 'This page asks no questions besides the name, e-mail and phone.' : ($crm['formOn'] ? 'The join form asks no questions besides the name, e-mail and phone.' : 'There is no join form yet: its questions show here once you add them.') }}
                </p>
            @else
                <div class="divide-y divide-ink-100 rounded-xl ring-1 ring-ink-100" :class="keep ? '' : 'opacity-50'" data-crm-map>
                    @foreach ($crm['mapping'] as $question)
                        <div class="grid gap-2 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] sm:items-center">
                            <label for="crm-map-{{ $question['id'] }}" class="min-w-0 text-sm font-semibold text-ink-900">
                                <span class="block truncate">{{ $question['label'] }}</span>
                            </label>
                            <select id="crm-map-{{ $question['id'] }}" name="crm[map][{{ $question['id'] }}]" class="field" aria-label="Where “{{ $question['label'] }}” is kept">
                                <option value="{{ \App\Services\Crm\CrmFields::AUTO }}" @selected($question['key'] === \App\Services\Crm\CrmFields::AUTO)>Its own field: {{ $question['label'] }}</option>
                                <option value="" @selected($question['key'] === '')>Don’t keep it</option>
                                @if ($crm['fields'] !== [])
                                    <optgroup label="Your contact fields">
                                        @foreach ($crm['fields'] as $key => $label)
                                            <option value="{{ $key }}" @selected($question['key'] === $key)>{{ $label }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            </select>
                        </div>
                    @endforeach
                </div>
            @endif
        </fieldset>
    </div>
</div>
