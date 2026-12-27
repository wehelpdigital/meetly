{{-- A platform's stream keys: the saved ones, and the form to add or change one. $platform, $keys (StreamDestination rows).
     A TikTok key works for one LIVE only, so only its server address is kept here and the key is pasted in the meeting. --}}
@php
    $bag = $platform.'_key';
    $text = [
        'facebook' => ['Or use a stream key', 'Go live on Facebook without an app of your own. You start the live video on Facebook first, then here.', ['Open facebook.com/live/producer, choose your Page and Streaming software.', 'Copy the server address and the stream key into the boxes below. Turn on “Persistent stream key” there to use the same key every time.', 'When you go live from your meeting, press Go live in Facebook’s Live Producer too.']],
        'youtube' => ['Or use a stream key', 'Go live on YouTube without a Google project of your own.', ['Open studio.youtube.com, press Create, then Go live, and choose Stream.', 'Copy the stream URL and the stream key into the boxes below. The key stays the same every time.', 'The title and who can see it are what you set in YouTube Studio.']],
        'tiktok' => ['TikTok', 'TikTok has no way to connect an account, so you paste a key from TikTok each time you go live. Not every account can do this: TikTok decides who gets a stream key, by followers and country.', ['On the day, open livecenter.tiktok.com/producer (or TikTok LIVE Studio’s settings) and look for the Server URL and Stream key. If you don’t see them, TikTok has not given your account access yet.', 'Add TikTok below once. Its server address is optional here.', 'In your meeting, choose Go live, tick TikTok and paste that day’s key. Then press Go LIVE on TikTok’s own page.']],
        'custom' => ['Any other platform', 'Twitch, LinkedIn Live, Kick, your church’s or school’s own server: anything that gives you an RTMP server address and a stream key.', ['Find the server address (it starts with rtmp:// or rtmps://) and the stream key in the platform’s live settings.', 'Copy both into the boxes below and give it a name you will recognise.']],
    ][$platform];
    $first = ['id' => null, 'name' => $platform === 'custom' ? '' : $platforms[$platform]['name'].($platform === 'tiktok' ? '' : ' (stream key)'), 'server' => (string) $platforms[$platform]['server']];
    $typed = $errors->getBag($bag)->any() ? ['id' => old('destination_id'), 'name' => (string) old($platform.'_name'), 'server' => (string) old($platform.'_server')] : $first;
@endphp
<x-ui.card>
    <div x-data="{ open: @js($errors->getBag($bag)->any() || ($keys->isEmpty() && in_array($platform, ['tiktok', 'custom'], true))), row: @js($typed),
        edit(row) { this.row = row; this.open = true; this.$nextTick(() => this.$refs.name.focus()) } }">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-bold text-ink-900">{{ $text[0] }}</h2>
                <p class="mt-1 max-w-2xl text-sm text-ink-600">{{ $text[1] }}</p>
            </div>
            <button type="button" class="btn btn-light btn-sm" x-show="!open" x-on:click="edit(@js($first))"><x-lucide-plus class="size-4" /> {{ $platform === 'tiktok' ? 'Add TikTok' : 'Add a stream key' }}</button>
        </div>

        @if ($keys->isNotEmpty())
            <ul class="mt-5 divide-y divide-ink-100 rounded-2xl ring-1 ring-ink-100" data-keys="{{ $platform }}">
                @foreach ($keys as $key)
                    <li class="flex items-center gap-3 px-4 py-3">
                        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-ink-100 text-ink-600"><x-lucide-key-round class="size-4" /></span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-ink-900">{{ $key->name }}</p>
                            @if ($key->last_error)
                                <p class="text-xs text-red-700">{{ $key->last_error }}</p>
                            @else
                                <p class="truncate text-xs text-ink-500">{{ $key->server_url ?: 'You paste the key when you go live' }}</p>
                            @endif
                        </div>
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="edit(@js(['id' => $key->id, 'name' => $key->name, 'server' => (string) $key->server_url]))">Change</button>
                        <form method="POST" action="{{ route('streaming.destinations.destroy', $key->id) }}" data-confirm="Remove “{{ $key->name }}”?" data-confirm-body="LemonJuice forgets this stream key." data-confirm-ok="Remove">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-ghost btn-sm" aria-label="Remove {{ $key->name }}"><x-lucide-trash-2 class="size-4" /></button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif

        <div x-show="open" x-collapse @if (! $errors->getBag($bag)->any() && ($keys->isNotEmpty() || ! in_array($platform, ['tiktok', 'custom'], true))) x-cloak @endif>
            <ol class="mt-5 space-y-3 text-sm leading-6 text-ink-700">
                @foreach ($text[2] as $i => $step)
                    <li class="flex gap-4"><span class="step">{{ $i + 1 }}</span><span class="min-w-0 flex-1 pt-0.5">{{ $step }}</span></li>
                @endforeach
            </ol>
            <form method="POST" action="{{ route('streaming.keys.store') }}" class="mt-5 max-w-xl space-y-4" autocomplete="off" data-key-form="{{ $platform }}">
                @csrf
                <input type="hidden" name="platform" value="{{ $platform }}">
                <input type="hidden" name="destination_id" :value="row.id || ''">
                <x-ui.input :name="$platform.'_name'" label="Name" :bag="$bag" required maxlength="80" x-model="row.name" x-ref="name" :placeholder="$platform === 'custom' ? 'e.g. Twitch' : null" />
                <x-ui.input :name="$platform.'_server'" :label="$platform === 'tiktok' ? 'Server address (optional)' : 'Server address'" :bag="$bag" :required="$platform !== 'tiktok'" maxlength="500" x-model="row.server" placeholder="rtmps://" spellcheck="false" />
                @if ($platform !== 'tiktok')
                    <x-ui.input :name="$platform.'_key'" type="password" label="Stream key" :bag="$bag" x-bind:required="!row.id" maxlength="1000" autocomplete="new-password" x-bind:placeholder="row.id ? 'Saved. Leave empty to keep it.' : ''" hint="Kept encrypted, and never shown again. Anyone with it can go live as you." />
                @endif
                <div class="flex gap-2">
                    <x-ui.button type="submit" icon="check">Save</x-ui.button>
                    <button type="button" class="btn btn-ghost" x-on:click="open = false">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</x-ui.card>
