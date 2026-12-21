{{-- Settings › Recordings (/settings/recordings, CloudSaveController@index): the Google Drive or Dropbox the account's
     recordings are saved to, as well as on the computer. $drive (CloudDrive or null), $apps (the providers an admin set up).
     The sending itself is public/meet-app/js/meet-cloud.js, in the meeting room and on the Recordings page. --}}
@php
    use App\Services\Cloud\CloudSave;
    $sees = [
        'google' => 'Meetly sees only the files it saves there, in a folder called “'.CloudSave::FOLDER.'”. Nothing else in your Drive.',
        'dropbox' => 'Meetly gets only its own folder in your Dropbox (in Apps). Nothing else in your Dropbox.',
    ];
@endphp
<x-layouts.app title="Recordings" heading="Save recordings to Google Drive or Dropbox" subheading="Every recording is saved on your computer. Connect your Google Drive or Dropbox and a copy goes there too.">
    <x-slot:actions>
        <a href="{{ route('settings.index') }}" class="btn btn-light"><x-lucide-arrow-left class="size-4" /> All settings</a>
    </x-slot:actions>

    <div class="grid max-w-4xl gap-6">
        @if ($drive)
            <x-ui.card data-cloud="{{ $drive->provider }}">
                <div class="flex flex-wrap items-start gap-4">
                    <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-brand-50 text-brand-700"><x-lucide-cloud-check class="size-6" /></span>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-lg font-bold text-ink-900">Connected to {{ $drive->label() }}</h2>
                        <p class="truncate text-sm text-ink-600">{{ $drive->account() }}</p>
                        @if ($drive->last_error)
                            <p class="mt-2 text-sm text-red-700"><x-lucide-circle-alert class="mr-1 inline size-4" />{{ $drive->last_error }}</p>
                        @elseif ($drive->last_saved_at)
                            <p class="mt-1 text-xs text-ink-500">Last recording saved there {{ $drive->last_saved_at->diffForHumans() }}.</p>
                        @endif
                    </div>
                    <a href="{{ route('cloud.connect', $drive->provider) }}" class="btn btn-light btn-sm"><x-lucide-refresh-cw class="size-4" /> Connect again</a>
                </div>

                <form method="POST" action="{{ route('cloud.update') }}" class="mt-6 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" x-data>
                    @csrf @method('PUT')
                    <input type="hidden" name="auto_save" value="0">
                    <label class="flex cursor-pointer items-start gap-3">
                        <input type="checkbox" name="auto_save" value="1" class="checkbox mt-0.5" @checked($drive->auto_save) x-on:change="$el.form.submit()">
                        <span>
                            <span class="block text-sm font-bold text-ink-900">Save new recordings to {{ $drive->label() }}</span>
                            <span class="block text-sm text-ink-600">When it is off, recordings stay on your computer, and you can send one from Recordings whenever you like.</span>
                        </span>
                    </label>
                    <noscript><button type="submit" class="btn btn-light btn-sm mt-3">Save</button></noscript>
                </form>

                <p class="mt-4 text-sm text-ink-600">{{ $sees[$drive->provider] ?? '' }} Recordings use the space in your {{ $drive->label() }}, not your Meetly storage.</p>

                <form method="POST" action="{{ route('cloud.destroy') }}" class="mt-4 border-t border-ink-100 pt-4" data-confirm="Disconnect {{ $drive->label() }}?" data-confirm-body="New recordings stay on your computer only. Recordings already in your {{ $drive->label() }} stay there." data-confirm-ok="Disconnect">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-unplug class="size-4" /> Disconnect {{ $drive->label() }}</button>
                </form>
            </x-ui.card>

            @if (count($apps) > 1)
                <p class="text-sm text-ink-600">
                    Want them somewhere else?
                    @foreach ($apps as $key => $app)
                        @continue($key === $drive->provider)
                        <a href="{{ route('cloud.connect', $key) }}" class="font-semibold text-brand-700 hover:underline">Connect {{ CloudSave::name($key) }} instead</a>.
                    @endforeach
                    Recordings then go there, one place at a time.
                </p>
            @endif
        @elseif ($apps)
            <x-ui.card>
                <h2 class="text-lg font-bold text-ink-900">Where should your recordings go?</h2>
                <p class="mt-1 text-sm text-ink-600">Choose one. You can change it later.</p>
                <div class="mt-5 grid gap-4 sm:grid-cols-2">
                    @foreach ($apps as $key => $app)
                        <div class="flex flex-col rounded-2xl p-5 ring-1 ring-ink-200" data-provider="{{ $key }}">
                            <p class="flex items-center gap-2 font-bold text-ink-900"><x-lucide-cloud-upload class="size-5 text-brand-600" /> {{ CloudSave::name($key) }}</p>
                            <p class="mt-2 flex-1 text-sm text-ink-600">{{ $sees[$key] }}</p>
                            <a href="{{ route('cloud.connect', $key) }}" class="btn btn-primary mt-4" data-connect="{{ $key }}"><x-lucide-plug class="size-4" /> Connect {{ CloudSave::name($key) }}</a>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        @else
            <x-ui.card>
                <div class="flex items-start gap-4">
                    <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-ink-100 text-ink-500"><x-lucide-cloud-off class="size-6" /></span>
                    <div>
                        <h2 class="text-lg font-bold text-ink-900">Not available yet</h2>
                        <p class="mt-1 text-sm text-ink-600">Saving to Google Drive and Dropbox is being switched on. Until then, your recordings are saved on your computer, in the folder you choose when you press Record.</p>
                    </div>
                </div>
            </x-ui.card>
        @endif

        <x-ui.card>
            <h2 class="text-lg font-bold text-ink-900">How it works</h2>
            <ol class="mt-4 space-y-4 text-sm leading-6 text-ink-700">
                <li class="flex gap-4"><span class="step">1</span><div>Press <b class="text-ink-900">Record</b> in a meeting. When you stop, the recording is saved on your computer as an MP4, as always.</div></li>
                <li class="flex gap-4"><span class="step">2</span><div>Then your browser sends a copy to your Google Drive or Dropbox. It goes straight there: Meetly never holds your video.</div></li>
                <li class="flex gap-4"><span class="step">3</span><div>While other people are still in the meeting, it waits until the meeting ends, so your call stays smooth. You can also press <b class="text-ink-900">Send now</b>.</div></li>
                <li class="flex gap-4"><span class="step">4</span><div>Keep the meeting tab open until it says <b class="text-ink-900">Saved</b>. If the tab closes first, open the recording in <a href="{{ route('recordings.index') }}" class="font-semibold text-brand-700 hover:underline">Recordings</a> and send it from there: you pick the file on your computer.</div></li>
            </ol>
        </x-ui.card>
    </div>
</x-layouts.app>
