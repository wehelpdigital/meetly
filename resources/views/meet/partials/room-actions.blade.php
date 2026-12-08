{{-- A meeting card's actions (meet.index): copy the link, people & join form (the meeting's page), edit (the shared form), delete, start. --}}
<div class="flex shrink-0 flex-wrap items-center gap-2">
    <button type="button" class="btn btn-ghost btn-sm" x-on:click="Meetly.copy(@js($room['joinUrl']), 'Invite link copied')" aria-label="Copy the invite link for {{ $room['title'] }}"><x-lucide-link class="size-3.5" /> Copy link</button>
    <a href="{{ $room['manageUrl'] }}" class="btn btn-ghost btn-sm" aria-label="People, join form and webhook for {{ $room['title'] }}"><x-lucide-users-round class="size-3.5" /> People &amp; form</a>
    <button type="button" class="btn btn-ghost btn-sm" x-on:click="show(@js($room['form']))" aria-label="Edit {{ $room['title'] }}" @disabled($suspended)><x-lucide-pencil class="size-3.5" /> Edit</button>
    <form method="POST" action="{{ route('meetings.destroy', $room['id']) }}" data-confirm="Delete “{{ $room['title'] }}”?" data-confirm-body="Its link will stop working. Recordings stay in your library." data-confirm-ok="Delete meeting">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700" aria-label="Delete {{ $room['title'] }}"><x-lucide-trash-2 class="size-3.5" /><span class="sr-only sm:not-sr-only">Delete</span></button>
    </form>
    @if ($suspended)
        <span class="btn btn-sm btn-primary pointer-events-none opacity-55">Start</span>
    @else
        <a href="{{ route('room', $room['code']) }}" class="btn btn-primary btn-sm">{{ $room['live'] > 0 ? 'Join' : 'Start' }} <x-lucide-arrow-right class="size-3.5" /></a>
    @endif
</div>
