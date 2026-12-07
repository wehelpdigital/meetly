{{-- A meeting card's badges (meet.index): room type, live now, recordings, passcode, waiting room. --}}
@if ($room['engine'] === 'livekit')
    <x-ui.badge color="accent"><x-lucide-users-round class="size-3" /> Large</x-ui.badge>
@else
    <x-ui.badge color="gray">Standard</x-ui.badge>
@endif
@if ($room['live'] > 0)
    <x-ui.badge color="red"><span class="live-dot size-1.5"></span> Live · {{ $room['live'] }} in</x-ui.badge>
@endif
@if ($room['hasPasscode'])
    <x-ui.badge color="brand"><x-lucide-key-round class="size-3" /> Passcode</x-ui.badge>
@endif
@if ($room['lobby'])
    <x-ui.badge color="brand"><x-lucide-door-open class="size-3" /> Waiting room</x-ui.badge>
@endif
@if ($room['recordings'] > 0)
    <a href="{{ route('recordings.index') }}" class="badge bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100 hover:bg-emerald-100"><x-lucide-clapperboard class="size-3" /> {{ $room['recordings'] }} {{ \Illuminate\Support\Str::plural('recording', $room['recordings']) }}</a>
@endif
