{{-- A card's actions (meet.index, meet.webinars): start, copy the link, set up & people (its own page: join form, e-mails, certificates, polls), edit (the shared form), delete. --}}
<div class="flex flex-wrap items-center gap-x-1 gap-y-2">
    @if ($suspended)
        <span class="btn btn-sm btn-primary pointer-events-none mr-1 opacity-55">Start</span>
    @else
        <a href="{{ route('room', $room['code']) }}" class="btn btn-primary btn-sm mr-1">{{ $room['live'] > 0 ? 'Join' : 'Start' }} <x-lucide-arrow-right class="size-3.5" /></a>
    @endif
    <button type="button" class="btn btn-ghost btn-sm" x-on:click="Meetly.copy(@js($room['joinUrl']), 'Invite link copied')" aria-label="Copy the invite link for {{ $room['title'] }}"><x-lucide-link class="size-3.5" /> Copy link</button>
    <a href="{{ $room['manageUrl'] }}" class="btn btn-ghost btn-sm" aria-label="Set up {{ $room['title'] }}: join form, e-mails, certificates, polls and people"><x-lucide-list-checks class="size-3.5" /> Set up &amp; people</a>
    <button type="button" class="btn btn-ghost btn-sm" x-on:click="show(@js($room['form']))" aria-label="Edit {{ $room['title'] }}" @disabled($suspended)><x-lucide-pencil class="size-3.5" /> Edit</button>
    <form method="POST" action="{{ $room['deleteUrl'] }}" data-confirm="Delete “{{ $room['title'] }}”?" data-confirm-body="Its link will stop working. Recordings stay in your library." data-confirm-ok="Delete {{ $room['mode'] === 'webinar' ? 'webinar' : 'meeting' }}">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700" aria-label="Delete {{ $room['title'] }}"><x-lucide-trash-2 class="size-3.5" /><span class="sr-only sm:not-sr-only">Delete</span></button>
    </form>
</div>
