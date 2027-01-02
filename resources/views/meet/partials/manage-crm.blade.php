{{-- A meeting's or webinar's Contacts tab (Contacts\RoomContactsController; every plan): whether its people go to the
     owner's contacts, with which tags, and where their join-form answers are kept. A step of setting it up before it
     starts ($setup, $setupNext: MeetSetup). A booked meeting follows its booking page, which the tab links to.
     $room, $what, $crm (RoomContactsController::forPage). --}}
@php($crmErrors = $errors->getBag('crm'))
<section id="crm" x-show="tab === 'crm'" x-cloak class="scroll-mt-24 space-y-6">
    @include('meet.partials.setup-steps', ['here' => 'crm'])
    <x-ui.card>
        {{-- on a phone the contacts button goes under the words, so they keep the width --}}
        <div class="flex flex-wrap items-start gap-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-lemon-100 text-lemon-800"><x-lucide-contact-round class="size-5" /></span>
            <div class="min-w-0 flex-[1_1_14rem]">
                <h2 class="text-base font-bold text-ink-900">Contacts</h2>
                <p class="mt-0.5 text-sm text-ink-600">Keep the people of this {{ $what }} in your contacts, tagged, with their answers, and see what each one did: when they came and left, what they clicked, their answers to polls. Free on every plan.</p>
            </div>
            @if ($crm['contacts'] > 0)
                <a href="{{ $crm['listUrl'] }}" class="btn btn-light btn-sm shrink-0" data-crm-room-contacts><x-lucide-users-round class="size-3.5" /> {{ number_format($crm['contacts']) }} {{ \Illuminate\Support\Str::plural('contact', $crm['contacts']) }}</a>
            @endif
        </div>

        @if ($crm['page'])
            <div class="mt-5 flex flex-wrap items-center gap-3 rounded-xl bg-ink-50 p-4 text-sm text-ink-700 ring-1 ring-ink-100" data-crm-booking>
                <x-lucide-calendar-check class="size-5 shrink-0 text-brand-700" />
                <p class="min-w-0 flex-[1_1_14rem]">This meeting was booked on your page <b>{{ $crm['page']['title'] }}</b>, so it follows that page’s contact settings: {{ $crm['settings']['on'] ? 'its bookers go to your contacts.' : 'its bookers are not added.' }}</p>
                <a href="{{ $crm['page']['url'] }}" class="btn btn-light btn-sm">Change them there</a>
            </div>
            @if ($nextStep = $setupNext('crm'))
                <div class="mt-4 flex justify-end">
                    <a href="#{{ $nextStep }}" x-on:click="tab = '{{ $nextStep }}'" class="btn btn-primary">Next: {{ $setup[$nextStep]['label'] }} <x-lucide-arrow-right class="size-4" /></a>
                </div>
            @endif
        @else
            <form method="POST" action="{{ route('meetings.crm', $room->id) }}" class="mt-5 space-y-5" data-crm-form>
                @csrf
                @method('PUT')
                @if ($crmErrors->any())
                    <div class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-100">{{ $crmErrors->first() }}</div>
                @endif
                <x-crm.settings-fields :crm="$crm" :what="$what" modal="crm-room-tags" />
                <div class="grid gap-2 sm:flex sm:flex-wrap sm:justify-end">
                    <button type="submit" class="btn {{ $setupNext('crm') ? 'btn-light' : 'btn-primary' }}"><x-lucide-check class="size-4" /> Save</button>
                    @if ($nextStep = $setupNext('crm'))
                        <button type="submit" name="next" value="{{ $nextStep }}" class="btn btn-primary" data-save-next>Save &amp; next: {{ $setup[$nextStep]['label'] }} <x-lucide-arrow-right class="size-4" /></button>
                    @endif
                </div>
            </form>
        @endif
    </x-ui.card>
    @include('meet.partials.setup-done', ['here' => 'crm'])
</section>
