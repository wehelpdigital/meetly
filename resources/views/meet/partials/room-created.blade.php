{{-- Just made ($created: its card): the link, ready to send. --}}
@if ($created)
    <div class="mb-6 flex flex-col gap-4 rounded-2xl bg-gradient-to-br from-brand-600 to-brand-800 p-5 text-white shadow-glow sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <p class="text-sm font-bold text-white/80">Your {{ $noun }} is ready</p>
            <p class="mt-1 truncate text-lg font-extrabold">{{ $created['title'] }}</p>
            <p class="mt-1 truncate font-mono text-sm text-white/85">{{ $created['joinUrl'] }}</p>
        </div>
        <div class="flex shrink-0 gap-2">
            <button type="button" class="btn btn-white" x-on:click="Meetly.copy(@js($created['joinUrl']), 'Invite link copied')"><x-lucide-copy class="size-4" /> Copy link</button>
            <a href="{{ route('room', $created['code']) }}" class="btn bg-white/15 text-white ring-1 ring-white/30 hover:bg-white/25">Start <x-lucide-arrow-right class="size-4" /></a>
        </div>
    </div>
@endif
