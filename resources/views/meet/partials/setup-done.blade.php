{{-- The end of setting it up before it starts (App\Services\Meet\MeetSetup), under the last step's tab: start it, send
     its link, or go back to the list. Shown only when $here is the room's last step. $setup, $here, $room, $area, $what.
     In the window over the start screen ($frame): send its link, or close the window and start from there. --}}
@if (array_key_last($setup) === $here && ($frame ?? null))
    <x-ui.card data-setup-done>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-50 text-emerald-700"><x-lucide-party-popper class="size-5" /></span>
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-bold text-ink-900">All set</h2>
                <p class="mt-0.5 text-sm text-ink-600">{{ $room->isRecordedWebinar() ? 'It plays by itself at its time. ' : '' }}Send its link to your guests. You can open any step again from the start screen.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn btn-light" x-on:click="Meetly.copy(@js($room->joinUrl()), 'Invite link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                <a href="{{ route('room', $room->code) }}" class="btn btn-primary" data-setup-close><x-lucide-check class="size-4" /> Done</a>
            </div>
        </div>
    </x-ui.card>
@elseif (array_key_last($setup) === $here)
    @php($playsByItself = $room->isRecordedWebinar())
    <x-ui.card data-setup-done>
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-50 text-emerald-700"><x-lucide-party-popper class="size-5" /></span>
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-bold text-ink-900">All set</h2>
                <p class="mt-0.5 text-sm text-ink-600">{{ $playsByItself ? 'It plays by itself at its time. ' : '' }}Send its link to your guests. You can come back and change any step until it starts, and after.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route($area . '.index') }}" class="btn btn-ghost">Back to {{ ucfirst($area) }}</a>
                <button type="button" class="btn btn-light" x-on:click="Meetly.copy(@js($room->joinUrl()), 'Invite link copied')"><x-lucide-link class="size-4" /> Copy link</button>
                <a href="{{ route('room', $room->code) }}" class="btn btn-primary">{{ $playsByItself ? 'Open' : 'Start' }} the {{ $what }} <x-lucide-arrow-right class="size-4" /></a>
            </div>
        </div>
    </x-ui.card>
@endif
