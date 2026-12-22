{{-- A meeting's or webinar's badges on its card: talk, size and pre-recorded video (webinars), live now, repeats, recordings, passcode, waiting room, join form, booked. --}}
@if ($room['mode'] === 'webinar')
    <x-ui.badge color="accent" title="The stage and the audience together"><x-lucide-users-round class="size-3" /> Up to {{ $room['maxPeople'] }} people</x-ui.badge>
    @if ($room['recorded'] ?? false)
        @if ($room['videoMissing'] ?? false)
            <x-ui.badge color="red" title="Its video was deleted: edit the webinar to pick another"><x-lucide-circle-alert class="size-3" /> Video missing</x-ui.badge>
        @else
            <x-ui.badge color="brand" title="{{ $room['videoName'] }}"><x-lucide-clapperboard class="size-3" /> Pre-recorded video</x-ui.badge>
        @endif
    @endif
@elseif ($room['mode'] === 'talk')
    <x-ui.badge color="gray"><x-lucide-mic class="size-3" /> Talk</x-ui.badge>
@endif
@if ($room['live'] > 0)
    <x-ui.badge color="red"><span class="live-dot size-1.5"></span> Live · {{ $room['live'] }} in</x-ui.badge>
@endif
@if ($room['repeatLabel'] ?? null)
    <x-ui.badge color="brand" title="{{ $room['repeatLabel'] }}"><x-lucide-repeat class="size-3" /> {{ $room['repeatShort'] }}</x-ui.badge>
@endif
@if ($room['hasPasscode'])
    <x-ui.badge color="brand"><x-lucide-key-round class="size-3" /> Passcode</x-ui.badge>
@endif
@if ($room['lobby'])
    <x-ui.badge color="brand"><x-lucide-door-open class="size-3" /> Waiting room</x-ui.badge>
@endif
@if ($room['joinForm'] ?? false)
    <x-ui.badge color="brand"><x-lucide-clipboard-list class="size-3" /> Join form</x-ui.badge>
@endif
@if ($room['booked'] ?? false)
    <x-ui.badge color="green"><x-lucide-calendar-check class="size-3" /> Booked</x-ui.badge>
@endif
@if ($room['recordings'] > 0)
    <a href="{{ route('recordings.index') }}" class="badge bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100 hover:bg-emerald-100"><x-lucide-clapperboard class="size-3" /> {{ $room['recordings'] }} {{ \Illuminate\Support\Str::plural('recording', $room['recordings']) }}</a>
@endif
