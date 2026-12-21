{{-- The two kinds of rooms, side by side: a meeting (everyone talks) and a webinar (a stage and an audience). --}}
@use('App\Services\Meet\WebinarStage')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $free = Plans::get('free');
    $starter = Plans::get('starter');
    $webinar = WebinarTime::pricing();
@endphp
<div {{ $attributes->merge(['class' => 'grid grid-cols-1 gap-5 md:grid-cols-2']) }}>
    <div class="rounded-3xl bg-white p-7 shadow-soft ring-1 ring-ink-100 sm:p-8">
        <span class="grid size-11 place-items-center rounded-2xl bg-brand-50 text-brand-700 ring-1 ring-brand-100"><x-lucide-video class="size-5" /></span>
        <h3 class="mt-4 text-xl font-extrabold text-ink-900">Meeting: everyone talks</h3>
        <p class="mt-2 leading-7 text-ink-600">For calls, classes and team meetings. Everyone sees and hears everyone, with hardly any delay.</p>
        <ul class="mt-5 space-y-2.5 text-sm text-ink-700">
            <li class="flex gap-2.5"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> {{ $free['name'] }}: {{ $free['maxParticipants'] <= 2 ? 'you and one guest' : lcfirst(Plans::peopleLabel($free['maxParticipants'])) }}, {{ lcfirst(Plans::monthlyLabel($free['monthlyMinutes'])) }}</li>
            <li class="flex gap-2.5"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> {{ $starter['name'] }}: {{ lcfirst(Plans::peopleLabel($starter['maxParticipants'])) }}, {{ lcfirst(Plans::monthlyLabel($starter['monthlyMinutes'])) }}</li>
            <li class="flex gap-2.5"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Nothing to pay on top of your plan</li>
        </ul>
    </div>
    <div class="rounded-3xl bg-ink-950 p-7 text-white shadow-lift sm:p-8">
        <span class="grid size-11 place-items-center rounded-2xl bg-brand-600 text-white"><x-lucide-presentation class="size-5" /></span>
        <h3 class="mt-4 text-xl font-extrabold">Webinar: a few talk, many watch</h3>
        <p class="mt-2 leading-7 text-ink-300">For talks, big classes, services and launches. {{ WebinarStage::SEATS }} people at a time are on the stage; the audience watches a few seconds behind, chats, reacts and raises a hand.</p>
        <ul class="mt-5 space-y-2.5 text-sm text-ink-200">
            <li class="flex gap-2.5"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-400" /> Up to {{ $webinar['maxPeople'] }} people, on any plan</li>
            <li class="flex gap-2.5"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-400" /> Webinar time: {{ WebinarTime::offer() }}, whatever the size of the audience</li>
            <li class="flex gap-2.5"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-400" /> None needed when no more people come than your plan holds</li>
        </ul>
    </div>
</div>
