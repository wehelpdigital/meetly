{{-- The last part of the meeting / webinar form: passcode, waiting room, what guests may do, setting it up before it
     starts (MeetSetup: each step saves the form, then opens that step: a new one's in a window on its start screen,
     a changed one's on its own page), the buttons. --}}
<div>
    <label for="mf-pass" class="field-label">Passcode <span class="font-normal text-ink-500">(optional)</span></label>
    <input id="mf-pass" name="passcode" class="field font-mono" maxlength="20" autocomplete="off" x-model="form.passcode" placeholder="Letters and numbers, 4–20">
    <p class="field-hint">Guests type it before they join. You never need it.</p>
</div>

{{-- a pre-recorded webinar has nobody to let people in, and nobody on its stage --}}
<div class="space-y-3 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" x-show="form.webinarKind !== 'recorded'">
    <label class="flex items-start gap-3">
        <input type="checkbox" name="lobby" value="1" class="checkbox mt-0.5" x-model="form.lobby">
        <span class="text-sm"><span class="font-semibold text-ink-900">Waiting room</span><span class="block text-ink-600">Guests wait until you let them in.</span></span>
    </label>
    @if ($noun !== 'webinar')
        <label class="flex items-start gap-3">
            <input type="checkbox" name="muteOnEntry" value="1" class="checkbox mt-0.5" x-model="form.muteOnEntry">
            <span class="text-sm"><span class="font-semibold text-ink-900">Mute guests when they join</span><span class="block text-ink-600">They can unmute themselves.</span></span>
        </label>
    @endif
    <label class="flex items-start gap-3">
        <input type="checkbox" name="guestsScreen" value="1" class="checkbox mt-0.5" x-model="form.guestsScreen">
        <span class="text-sm"><span class="font-semibold text-ink-900">Guests {{ $noun === 'webinar' ? 'on the stage ' : '' }}may share their screen</span></span>
    </label>

    {{-- what guests may do: also switched on and off in the room (People > Room) --}}
    @php
        $onStage = $noun === 'webinar' ? ' on the stage' : '';
        $guestControls = array_filter([
            'guestsUnmute' => ['Guests'.$onStage.' may turn their microphone on', 'Off: only hosts talk. Microphones that are on go off.'],
            'guestsCamera' => ['Guests'.$onStage.' may turn their camera on', 'Off: cameras that are on go off.'],
            'guestsHand' => ['Guests may raise their hand', null],
            'guestsReact' => ['Guests may send reactions', 'The emojis that float over the stage.'],
            'guestsRename' => ['Guests may change their name', null],
            'guestsPrivate' => $noun === 'webinar' ? null : ['Guests may write privately to each other', 'They can always write privately to you and your co-hosts.'],
            'guestsControl' => ['Guests may ask to control a shared screen', 'Whoever shares decides, and can take it back at any time. Hosts can always ask.'],
        ]);
    @endphp
    <details class="group border-t border-ink-100 pt-3">
        <summary class="flex cursor-pointer list-none items-center gap-2 text-sm font-semibold text-ink-900">
            <x-lucide-chevron-right class="size-4 text-ink-500 transition group-open:rotate-90" /> More guest controls
        </summary>
        <div class="mt-3 space-y-3">
            @foreach ($guestControls as $key => [$label, $hint])
                <label class="flex items-start gap-3">
                    <input type="hidden" name="{{ $key }}" value="0">
                    <input type="checkbox" name="{{ $key }}" value="1" class="checkbox mt-0.5" x-model="form.{{ $key }}">
                    <span class="text-sm"><span class="font-semibold text-ink-900">{{ $label }}</span>@if ($hint)<span class="block text-ink-600">{{ $hint }}</span>@endif</span>
                </label>
            @endforeach
        </div>
    </details>
</div>

{{-- Set it up before it starts: what each step holds now (an existing one), or what it is for (a new one) --}}
@php
    $setupHints = [
        'form' => 'Questions before people join',
        'crm' => 'Saved to your contacts, tagged',
        'emails' => 'Confirmation and reminders',
        'certificates' => 'For everyone who stayed',
        'polls' => 'Ready to launch',
        'autopilot' => 'Products and banners on cue',
    ];
@endphp
<div class="rounded-2xl p-4 ring-1 ring-ink-200" data-setup-steps>
    <p class="text-sm font-semibold text-ink-900">Set it up before it starts</p>
    <p class="text-sm text-ink-600" x-text="form.id ? 'Saves your changes, then opens that step.' : 'Saving the {{ $noun }} opens its start screen, where each of these opens in a window. Pick one to open it there right away.'">Saving the {{ $noun }} opens its start screen, where each of these opens in a window.</p>
    <input type="hidden" name="next" value="">
    <div class="mt-3 grid gap-2 sm:grid-cols-2">
        @foreach (\App\Services\Meet\MeetSetup::STEPS as $stepKey => [$stepLabel, $stepIcon])
            <button type="button" data-setup-step="{{ $stepKey }}"
                class="flex min-h-14 items-center gap-3 rounded-xl bg-white px-3 py-2 text-left ring-1 ring-ink-200 transition hover:bg-brand-50 hover:ring-brand-300"
                x-on:click="$el.form.elements.namedItem('next').value = '{{ $stepKey }}'; $el.form.requestSubmit()"
                @if ($stepKey === 'polls') x-show="form.webinarKind !== 'recorded'" @elseif ($stepKey === 'autopilot') x-show="form.webinarKind === 'recorded'" x-cloak @endif>
                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-brand-50 text-brand-700"><x-dynamic-component :component="'lucide-' . $stepIcon" class="size-4" /></span>
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold text-ink-900">{{ $stepLabel }}</span>
                    <span class="block truncate text-xs" :class="form.setup && form.setup.{{ $stepKey }} && form.setup.{{ $stepKey }}.on ? 'font-semibold text-brand-700' : 'text-ink-500'"
                        x-text="form.setup && form.setup.{{ $stepKey }} ? form.setup.{{ $stepKey }}.status : @js($setupHints[$stepKey])">{{ $setupHints[$stepKey] }}</span>
                </span>
                <x-lucide-chevron-right class="size-4 shrink-0 text-ink-400" />
            </button>
        @endforeach
    </div>
</div>

{{-- a new one: "& set up" goes on to its start screen, where its steps open in windows; an edit goes back to the list --}}
<div class="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
    <button type="button" class="btn btn-ghost order-1" x-on:click="$dispatch('close-modal', 'meeting-form')">Cancel</button>
    <button type="submit" class="btn btn-primary order-3" x-show="form.id" x-on:click="$el.form.elements.namedItem('next').value = ''" data-save-only>
        <x-lucide-check class="size-4" /> Save changes
    </button>
    <button type="submit" class="btn btn-primary order-4" x-show="!form.id" x-on:click="$el.form.elements.namedItem('next').value = ''" data-save-setup>
        <span x-text="dated ? 'Schedule & set up' : 'Create & set up'">Schedule &amp; set up</span> <x-lucide-arrow-right class="size-4" />
    </button>
</div>
