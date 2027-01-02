{{-- Settings › Live streaming (/settings/streaming, StreamingController@index): Meetly Streamer, the Windows app, with the
     account's licence code; then each platform: how to make its own app (Facebook, Google), connecting Pages and channels,
     and stream keys. Going live itself is in the meeting room (public/meet-app/js/meet-live.js). --}}
@php
    use App\Services\Media\MediaStorage;
    $sections = [
        'app' => ['The Windows app', 'monitor-down'],
        'facebook' => ['Facebook', 'facebook'],
        'youtube' => ['YouTube', 'youtube'],
        'tiktok' => ['TikTok', 'music-2'],
        'custom' => ['Another platform', 'cable'],
        'soon' => ['Shopee & Lazada', 'shopping-bag'],
    ];
    $opened = collect(array_keys($platforms))->first(fn ($p) => $errors->getBag($p)->any() || $errors->getBag($p.'_key')->any());
@endphp
<x-layouts.app title="Live streaming" heading="Live streaming" subheading="Send your meeting live to Facebook, YouTube, TikTok and other platforms.">
    <x-slot:actions>
        <a href="{{ route('settings.index') }}" class="btn btn-light"><x-lucide-arrow-left class="size-4" /> All settings</a>
    </x-slot:actions>

    @unless (auth()->user()->isPaying())
        <div class="mb-6 flex flex-wrap items-center gap-4 rounded-3xl bg-amber-50 p-5 ring-1 ring-amber-200" data-paid-only>
            <x-lucide-radio class="size-8 shrink-0 text-amber-600" />
            <div class="min-w-0 flex-[1_1_14rem]">
                <h2 class="text-base font-bold text-ink-900">Going live is on the Starter plan</h2>
                <p class="mt-1 text-sm text-ink-700">You can set everything up now. To send your meetings and webinars live to Facebook, YouTube and others, and read their comments in your meeting, upgrade to Starter. Uploading videos from the Video editor to your YouTube channel works on every plan.</p>
            </div>
            <a href="{{ route('billing.index') }}#plans" class="btn btn-primary"><x-lucide-sparkles class="size-4" /> See plans</a>
        </div>
    @endunless

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[220px_minmax(0,1fr)]"
        x-data="{ tab: @js($opened ?? 'app'), open(key) { if (@js(array_keys($sections)).includes(key)) this.tab = key } }"
        x-init="if (@js($opened === null)) open(location.hash.slice(1))" x-on:hashchange.window="open(location.hash.slice(1))">
        <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:px-0" aria-label="Live streaming sections">
            @foreach ($sections as $key => [$label, $icon])
                @php($count = $key === 'app' ? null : ($destinations->get($key)?->count() ?? 0))
                <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'" :aria-current="tab === '{{ $key }}' ? 'true' : null"
                    x-effect="if (tab === '{{ $key }}') $nextTick(() => $el.scrollIntoView({ block: 'nearest', inline: 'nearest' }))"
                    class="flex shrink-0 items-center gap-2.5 rounded-xl px-3.5 py-2.5 text-sm font-semibold transition"
                    :class="tab === '{{ $key }}' ? 'bg-white text-ink-900 shadow-soft ring-1 ring-ink-100' : 'text-ink-600 hover:bg-white/70 hover:text-ink-900'">
                    <x-dynamic-component :component="'lucide-'.$icon" class="size-4" /> {{ $label }}
                    @if ($key === 'soon')
                        <span class="ml-auto rounded-full bg-amber-100 px-2 text-xs font-bold text-amber-800">Soon</span>
                    @elseif ($key === 'app' && $license->isActivated())
                        <x-lucide-circle-check class="ml-auto size-4 text-brand-600" aria-label="Connected" />
                    @elseif ($count)
                        <span class="ml-auto rounded-full bg-ink-100 px-2 text-xs font-bold text-ink-700">{{ $count }}</span>
                    @endif
                </a>
            @endforeach
        </nav>

        <div>
            {{-- The Windows app --}}
            <section x-show="tab === 'app'" @if ($opened) x-cloak @endif class="space-y-6" data-section="app">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">LemonJuice Streamer for Windows</h2>
                    <p class="mt-1 max-w-2xl text-sm text-ink-600">A browser can’t send video to Facebook, YouTube or TikTok by itself. This small app does it, from the computer you host on.</p>

                    <ol class="mt-6 space-y-6">
                        <li class="flex gap-4">
                            <span class="step">1</span>
                            <div class="min-w-0 flex-1">
                                <h3 class="font-bold text-ink-900">Download it and open it</h3>
                                <p class="mt-1 text-sm text-ink-600">Open the file you downloaded. Once you’ve typed your licence code (step 2), it starts by itself with Windows and waits in the background, with its icon by the clock, so it’s always ready when you go live. Keep the file where you saved it (your Downloads folder is fine): Windows starts the app from there. The app is new, so the first time Windows may say it “protected your PC”. Choose <b>More info</b>, then <b>Run anyway</b>.</p>
                                <p class="mt-1 text-sm text-ink-600">To update it, download it again and open it. To remove it, use Windows Settings › Apps.</p>
                                <a href="{{ MediaStorage::versioned((string) config('meetly.streaming.app_file')) }}" download class="btn btn-primary mt-3" data-download><x-lucide-download class="size-4" /> Download for Windows</a>
                                <span class="ml-2 text-xs text-ink-500">Version {{ config('meetly.streaming.app_version') }} · Windows 10 or 11</span>

                                <details id="antivirus" class="mt-4 rounded-xl bg-amber-50 px-4 py-3 ring-1 ring-amber-200" data-antivirus
                                    x-init="if (location.hash === '#antivirus') { $el.open = true; $nextTick(() => $el.scrollIntoView({ block: 'start' })) }">
                                    <summary class="cursor-pointer text-sm font-semibold text-amber-900">Your antivirus stopped it or removed it?</summary>
                                    <div class="mt-3 space-y-4 text-sm text-ink-700">
                                        <p>LemonJuice Streamer is not a virus. It is the part of LemonJuice that sends your meeting live: it takes the video your browser makes on this computer and sends it to the platforms you choose. It also starts with Windows, so it’s ready when you go live, and checks your licence code with LemonJuice. The app is new and isn’t signed with a publisher certificate, so some antivirus apps don’t know it and block it or move it to quarantine. If yours does, get the file back and tell your antivirus to leave this one file alone.</p>
                                        <p class="font-semibold text-ink-900">Please don’t turn your antivirus off. Excluding this one file is enough.</p>

                                        <div>
                                            <h4 class="font-bold text-ink-900">Windows Security</h4>
                                            <ol class="mt-1 list-decimal space-y-1 pl-5">
                                                <li>Open <b>Windows Security › Virus &amp; threat protection › Protection history</b>. Choose the entry for MeetlyStreamer.exe, then <b>Actions › Restore</b> (or <b>Allow on device</b>).</li>
                                                <li>So it doesn’t happen again: <b>Virus &amp; threat protection settings › Manage settings › Exclusions › Add or remove exclusions › Add an exclusion › File</b>, and choose MeetlyStreamer.exe where you saved it.</li>
                                            </ol>
                                        </div>

                                        <div>
                                            <h4 class="font-bold text-ink-900">Kaspersky</h4>
                                            <ol class="mt-1 list-decimal space-y-1 pl-5">
                                                <li>Add the exclusion first, or Kaspersky takes the file again as soon as it’s back: <b>Settings › Security settings › Exclusions and actions on object detection › Manage exclusions › Add</b>. Type where the file was, such as <code class="rounded bg-white px-1 py-0.5 font-mono text-xs break-all text-ink-900 ring-1 ring-ink-200">C:\Users\YourName\Downloads\MeetlyStreamer.exe</code>, keep it <b>Active</b> and choose <b>Add</b>.</li>
                                                <li>Then get it back: on the <b>Security</b> screen choose <b>Quarantine</b> (top right), pick MeetlyStreamer.exe and choose <b>Restore</b>.</li>
                                            </ol>
                                        </div>

                                        <div>
                                            <h4 class="font-bold text-ink-900">Another antivirus (Avast, AVG, Norton, Bitdefender, McAfee, ESET…)</h4>
                                            <p class="mt-1">Open it and find its quarantine (Avast and AVG call it the Virus Chest). Restore MeetlyStreamer.exe, then add it to the antivirus’s exclusions (some call them exceptions).</p>
                                        </div>

                                        <p>Chrome or Edge may also say the file isn’t commonly downloaded. Choose <b>Keep</b>. If your antivirus stops an update you download later, do the same again for the new file.</p>

                                        <div data-fingerprint>
                                            <h4 class="font-bold text-ink-900">Want to be sure it’s our file?</h4>
                                            <p class="mt-1">Download LemonJuice Streamer only from this page.@if ($appFingerprint) The SHA-256 fingerprint of version {{ config('meetly.streaming.app_version') }} is:@endif</p>
                                            @if ($appFingerprint)
                                                <code class="mt-2 block rounded-xl bg-white px-3 py-2 font-mono text-xs break-all text-ink-900 ring-1 ring-ink-200" data-sha256>{{ $appFingerprint }}</code>
                                                <p class="mt-2">To see your copy’s, open <b>PowerShell</b> from the Start menu and type the line below. The <b>Hash</b> it shows should be the same. If it isn’t, delete that file and download it again here.</p>
                                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                                    <code class="rounded-xl bg-white px-3 py-2 font-mono text-xs break-all text-ink-900 ring-1 ring-ink-200">Get-FileHash "$HOME\Downloads\MeetlyStreamer.exe"</code>
                                                    <button type="button" class="btn btn-light btn-sm" x-on:click="Meetly.copy(@js('Get-FileHash "$HOME\Downloads\MeetlyStreamer.exe"'), 'Copied')"><x-lucide-copy class="size-4" /> Copy</button>
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                </details>
                            </div>
                        </li>
                        <li class="flex gap-4">
                            <span class="step">2</span>
                            <div class="min-w-0 flex-1" x-data="{ show: false }">
                                <h3 class="font-bold text-ink-900">Type your licence code</h3>
                                <p class="mt-1 text-sm text-ink-600">It connects the app to your LemonJuice account. Keep it private. It works on one computer at a time.</p>
                                <div class="mt-3 flex flex-wrap items-center gap-2">
                                    <code class="rounded-xl bg-ink-50 px-3.5 py-2.5 font-mono text-sm font-semibold tracking-wide text-ink-900 ring-1 ring-ink-200" x-text="show ? @js($license->code) : 'MTLY-•••••-•••••-•••••-•••••'" data-licence>MTLY-•••••-•••••-•••••-•••••</code>
                                    <button type="button" class="btn btn-light btn-sm" x-on:click="show = !show"><x-lucide-eye class="size-4" /> <span x-text="show ? 'Hide' : 'Show'">Show</span></button>
                                    <button type="button" class="btn btn-light btn-sm" x-on:click="Meetly.copy(@js($license->code), 'Licence code copied')"><x-lucide-copy class="size-4" /> Copy</button>
                                    <form method="POST" action="{{ route('streaming.licence.renew') }}" data-confirm="Make a new licence code?" data-confirm-body="The code you have now stops working, and the computer using it is signed out." data-confirm-ok="Make a new code">
                                        @csrf
                                        <button type="submit" class="btn btn-ghost btn-sm"><x-lucide-refresh-cw class="size-4" /> New code</button>
                                    </form>
                                </div>
                                @if ($license->isActivated())
                                    <div class="mt-3 flex flex-wrap items-center gap-3 rounded-xl bg-brand-50 px-3.5 py-2.5 text-sm text-brand-900 ring-1 ring-brand-100" data-computer>
                                        <x-lucide-monitor class="size-4 shrink-0" />
                                        <span class="min-w-0 flex-1">Connected to <b>{{ $license->device_name ?: 'a computer' }}</b>{{ $license->isReady() ? ', running and ready' : '' }}</span>
                                        <form method="POST" action="{{ route('streaming.computer.destroy') }}" data-confirm="Disconnect that computer?" data-confirm-body="It needs the licence code again before it can go live." data-confirm-ok="Disconnect">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="font-semibold underline-offset-2 hover:underline">Disconnect</button>
                                        </form>
                                    </div>
                                    @if ($license->isOutdated())
                                        <div class="mt-2 flex items-start gap-3 rounded-xl bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900 ring-1 ring-amber-200" data-update>
                                            <x-lucide-download class="mt-0.5 size-4 shrink-0" />
                                            <span class="min-w-0 flex-1">That computer has an older version of the app{{ $license->app_version ? ' ('.$license->app_version.')' : '' }}. Download it again above and open it: it updates itself, then starts with Windows and stays ready in the background.</span>
                                        </div>
                                    @endif
                                @endif
                            </div>
                        </li>
                        <li class="flex gap-4">
                            <span class="step">3</span>
                            <div class="min-w-0 flex-1">
                                <h3 class="font-bold text-ink-900">Add where you go live</h3>
                                <p class="mt-1 text-sm text-ink-600">Connect your Facebook Page or YouTube channel, or paste a stream key from any platform.</p>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    @foreach (array_diff_key($sections, ['app' => 1, 'soon' => 1]) as $key => [$label, $icon])
                                        <a href="#{{ $key }}" x-on:click="tab = '{{ $key }}'" class="btn btn-light btn-sm"><x-dynamic-component :component="'lucide-'.$icon" class="size-4" /> {{ $label }}</a>
                                    @endforeach
                                </div>
                            </div>
                        </li>
                        <li class="flex gap-4">
                            <span class="step">4</span>
                            <div class="min-w-0 flex-1">
                                <h3 class="font-bold text-ink-900">Go live from your meeting</h3>
                                <p class="mt-1 text-sm text-ink-600">Open your meeting in Chrome or Edge on the same computer, and choose <b>Studio › Go live</b>. LemonJuice Streamer is already running in the background, so there’s nothing to press in it. The first time, your browser asks to let LemonJuice reach apps on this device: choose <b>Allow</b>.</p>
                            </div>
                        </li>
                    </ol>
                </x-ui.card>

                <x-ui.card>
                    <h2 class="font-bold text-ink-900">Your internet matters</h2>
                    <p class="mt-1 text-sm text-ink-600">Each platform is a separate upload from your computer: about 4 Mbps for each in 720p, 6 Mbps in 1080p. For Facebook and YouTube together in 720p, have at least 12 Mbps of upload so your meeting stays smooth too. A cable is steadier than Wi-Fi.</p>
                </x-ui.card>
            </section>

            {{-- Facebook and YouTube: their own app, connected accounts, or a stream key --}}
            @foreach (['facebook', 'youtube'] as $platform)
                <section x-show="tab === '{{ $platform }}'" @if ($opened !== $platform) x-cloak @endif class="space-y-6" data-section="{{ $platform }}">
                    @include('app.partials.streaming-account', ['platform' => $platform, 'app' => $apps->get($platform), 'accounts' => $destinations->get($platform, collect())->where('kind', 'account')])
                    @include('app.partials.streaming-keys', ['platform' => $platform, 'keys' => $destinations->get($platform, collect())->where('kind', 'key')])
                </section>
            @endforeach

            @foreach (['tiktok', 'custom'] as $platform)
                <section x-show="tab === '{{ $platform }}'" @if ($opened !== $platform) x-cloak @endif class="space-y-6" data-section="{{ $platform }}">
                    @include('app.partials.streaming-keys', ['platform' => $platform, 'keys' => $destinations->get($platform, collect())])
                </section>
            @endforeach

            {{-- Shopping platforms: coming soon --}}
            <section x-show="tab === 'soon'" x-cloak class="space-y-6" data-section="soon">
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Shopee Live and Lazada Live: coming soon</h2>
                    <p class="mt-1 max-w-2xl text-sm text-ink-600">We are working on going live on Shopee and Lazada straight from LemonJuice, with your products and their codes.</p>
                    <div class="mt-5 grid gap-4 sm:grid-cols-2">
                        @foreach (\App\Support\StreamPlatforms::SOON as $key => $soon)
                            <div class="flex items-center gap-3 rounded-2xl p-4 ring-1 ring-ink-200" data-soon="{{ $key }}">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl text-white" style="background: {{ $soon['colour'] }}"><x-lucide-shopping-bag class="size-5" /></span>
                                <div>
                                    <p class="font-bold text-ink-900">{{ $soon['name'] }}</p>
                                    <p class="text-xs font-semibold text-amber-700">Coming soon</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-5 text-sm text-ink-600">Already have a stream key? Some seller accounts get one for OBS (a server address and a key). You can use it today: add it under <a href="#custom" class="font-semibold text-brand-700 hover:underline">Another platform</a>.</p>
                </x-ui.card>
            </section>
        </div>
    </div>
</x-layouts.app>
