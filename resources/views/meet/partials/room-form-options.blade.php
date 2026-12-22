{{-- The last part of the meeting / webinar form: passcode, waiting room, what guests may do, the buttons. --}}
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

<div class="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
    <button type="button" class="btn btn-ghost" x-on:click="$dispatch('close-modal', 'meeting-form')">Cancel</button>
    <button type="submit" class="btn btn-primary"><x-lucide-check class="size-4" /> <span x-text="form.id ? 'Save changes' : (dated ? 'Schedule' : 'Create link')">Schedule</span></button>
</div>
