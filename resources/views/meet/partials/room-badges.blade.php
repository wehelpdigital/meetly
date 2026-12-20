{{-- A meeting card's badges (meet.index): mode, size with credits, live now, recordings, passcode, waiting room, join form, booked. --}}
@if ($room['mode'] === 'webinar')
    <x-ui.badge color="accent"><x-lucide-presentation class="size-3" /> Webinar</x-ui.badge>
@elseif ($room['mode'] === 'talk')
    <x-ui.badge color="gray"><x-lucide-mic class="size-3" /> Talk</x-ui.badge>
@else
    <x-ui.badge color="gray">Meeting</x-ui.badge>
@endif
@if ($room['useCredits'])
    <x-ui.badge color="brand" title="Lets more than 10 people in, using credits"><x-lucide-users-round class="size-3" /> Up to {{ $room['maxPeople'] }} · credits</x-ui.badge>
@endif
@if ($room['outgrown'] ?? false)
    <x-ui.badge color="amber" title="Meetings hold up to 10 people now. Edit it and choose Webinar to let up to 200 in."><x-lucide-users-round class="size-3" /> Holds 10 · make it a webinar for more</x-ui.badge>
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
@if ($room['joinForm'] ?? false)
    <x-ui.badge color="brand"><x-lucide-clipboard-list class="size-3" /> Join form</x-ui.badge>
@endif
@if ($room['booked'] ?? false)
    <x-ui.badge color="green"><x-lucide-calendar-check class="size-3" /> Booked</x-ui.badge>
@endif
@if ($room['recordings'] > 0)
    <a href="{{ route('recordings.index') }}" class="badge bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100 hover:bg-emerald-100"><x-lucide-clapperboard class="size-3" /> {{ $room['recordings'] }} {{ \Illuminate\Support\Str::plural('recording', $room['recordings']) }}</a>
@endif
