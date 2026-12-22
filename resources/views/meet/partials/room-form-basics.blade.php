{{-- The first part of the meeting / webinar form: errors, name, agenda, date and time, how it repeats. $noun, $failed,
     $manila; the page's x-data has form and dated. --}}
@csrf
<template x-if="form.id"><input type="hidden" name="_method" value="PUT"></template>

@if ($failed && $errors->any())
    <div class="rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
        <p class="font-semibold">Please check the form:</p>
        <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    </div>
@endif

<div>
    <label for="mf-title" class="field-label">{{ ucfirst($noun) }} name</label>
    <input id="mf-title" name="title" class="field" maxlength="150" required x-model="form.title" placeholder="{{ $noun === 'webinar' ? 'e.g. How to start your online shop' : 'e.g. Weekly team check-in' }}">
</div>
<div>
    <label for="mf-desc" class="field-label">{{ $noun === 'webinar' ? 'What it is about' : 'Agenda' }} <span class="font-normal text-ink-500">(optional, shown before people join)</span></label>
    <textarea id="mf-desc" name="description" rows="2" class="field" maxlength="2000" x-model="form.description"></textarea>
</div>

<p class="flex items-start gap-2 rounded-xl bg-brand-50 p-3 text-sm text-brand-900 ring-1 ring-brand-100" x-show="form.booked" x-cloak>
    <x-lucide-calendar-check class="mt-0.5 size-4 shrink-0" /> Booked from your booking page, so its time stays as booked. To move it, cancel it (delete) and ask them to book again.
</p>
<div x-show="!form.booked">
    <label class="flex items-center gap-2 text-sm font-semibold text-ink-800">
        <input type="checkbox" class="checkbox" x-model="dated" :disabled="form.webinarKind === 'recorded'"> Set a date and time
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
        @isset($durations)
            <div class="col-span-2 sm:col-span-1">
                <label for="mf-duration" class="field-label text-xs">Duration</label>
                <select id="mf-duration" name="duration" class="field" x-model="form.duration" :disabled="!dated">
                    @foreach ($durations as $minutes => $label)
                        <option value="{{ $minutes }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endisset
    </div>
    <p class="field-hint" x-show="form.webinarKind !== 'recorded'">Times are Philippine time (Asia/Manila). Without a date the link is ready whenever you are.</p>
    <p class="field-hint" x-show="form.webinarKind === 'recorded'" x-cloak>Philippine time (Asia/Manila). The video starts then, for everyone.</p>
    @include('meet.partials.room-form-repeat')
</div>
