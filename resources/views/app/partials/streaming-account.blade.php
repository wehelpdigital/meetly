{{-- Facebook or YouTube through the account's own app: the steps, its ID and secret, and the Pages or channels connected.
     $platform facebook | youtube, $app (StreamApp or null), $accounts (StreamDestination rows). --}}
@php
    $facebook = $platform === 'facebook';
    $platformName = $facebook ? 'Facebook' : 'YouTube';
    $things = $facebook ? 'Pages' : 'channels';
    $callback = route('streaming.callback', $platform);
    $link = fn (string $url, string $text) => new \Illuminate\Support\HtmlString('<a href="'.e($url).'" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">'.e($text).'</a>');
@endphp
<x-ui.card>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-lg font-bold text-ink-900">{{ $facebook ? 'Your Facebook Pages' : 'Your YouTube channels' }}</h2>
            <p class="mt-1 max-w-2xl text-sm text-ink-600">{{ $facebook
                ? 'LemonJuice starts the live video on your Page with the title you type, through a Facebook app that is your own. You set it up once, in about 15 minutes. A connected Page also takes the videos you make in the Video editor (Post to Facebook), on every plan.'
                : 'LemonJuice starts the live video on your channel with the title you type, through a Google project that is your own. You set it up once, in about 15 minutes. A connected channel also takes the videos you make in the Video editor (Upload to YouTube), on every plan.' }}</p>
        </div>
        @if ($app)
            <div class="flex flex-wrap gap-2">
                @if ($facebook && $accounts->isNotEmpty())
                    <a href="{{ route('streaming.connect', ['platform' => $platform, 'videos' => 1]) }}" class="btn btn-light btn-sm" data-connect-videos title="Only once your app has publish_video (step 4)"><x-lucide-clapperboard class="size-4" /> Allow posting videos</a>
                @endif
                <a href="{{ route('streaming.connect', $platform) }}" class="btn btn-primary btn-sm" data-connect="{{ $platform }}"><x-lucide-plug class="size-4" /> {{ $accounts->isEmpty() ? 'Connect '.$platformName : ($facebook ? 'Connect more Pages' : 'Connect another channel') }}</a>
            </div>
        @endif
    </div>

    @if ($accounts->isNotEmpty())
        <ul class="mt-5 divide-y divide-ink-100 rounded-2xl ring-1 ring-ink-100" data-accounts="{{ $platform }}">
            @foreach ($accounts as $account)
                <li class="flex items-center gap-3 px-4 py-3">
                    @if ($account->picture_url)
                        <img src="{{ $account->picture_url }}" alt="" class="size-9 rounded-full object-cover ring-1 ring-ink-200" referrerpolicy="no-referrer" loading="lazy">
                    @else
                        <span class="grid size-9 place-items-center rounded-full bg-ink-100 text-ink-600"><x-dynamic-component :component="'lucide-'.$platform" class="size-4" /></span>
                    @endif
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink-900">{{ $account->name }}</p>
                        @if ($account->last_error)
                            <p class="text-xs text-red-700">{{ $account->last_error }}</p>
                        @else
                            <p class="text-xs text-ink-500">{{ $account->last_used_at ? 'Last live '.$account->last_used_at->diffForHumans() : 'Ready to go live' }}</p>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('streaming.destinations.destroy', $account->id) }}" data-confirm="Remove “{{ $account->name }}”?" data-confirm-body="LemonJuice forgets its access to it. Your {{ $facebook ? 'Page' : 'channel' }} itself is not changed." data-confirm-ok="Remove">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-ghost btn-sm" aria-label="Remove {{ $account->name }}"><x-lucide-trash-2 class="size-4" /></button>
                    </form>
                </li>
            @endforeach
        </ul>
        @if (! $facebook)
            <p class="mt-3 flex items-start gap-2 rounded-2xl bg-ink-50 px-4 py-3 text-sm text-ink-700 ring-1 ring-ink-100" data-other-channel>
                <x-lucide-info class="mt-0.5 size-4 shrink-0 text-ink-500" />
                <span><b class="text-ink-900">Going live on another of your channels?</b> Press <b>Connect another channel</b>, pick your Google account, then pick that channel on Google’s next screen (“Choose an account or brand account”). It then shows here and in Go live, where you tick the ones to go live on. If Google doesn’t list it, sign in with the Google account that owns that channel.</span>
            </p>
        @endif
        @if ($facebook && $accounts->contains(fn ($account) => $account->updated_at?->lt(\Illuminate\Support\Carbon::parse('2026-12-24'))))
            <p class="mt-3 flex items-start gap-2 rounded-2xl bg-brand-50 px-4 py-3 text-sm text-ink-700 ring-1 ring-brand-100" data-reconnect-comments>
                <x-lucide-message-square-text class="mt-0.5 size-4 shrink-0 text-brand-600" />
                <span><b class="text-ink-900">New: comments in your meeting.</b> Add the new permissions in step 4 below (<code class="font-mono text-xs">pages_read_user_content</code> and <code class="font-mono text-xs">pages_manage_engagement</code>), then press <b>Connect more Pages</b> once and allow everything Facebook asks.</span>
            </p>
        @endif
    @endif

    <div class="mt-5" x-data="{ steps: @js(! $app || $errors->getBag($platform)->any()) }">
        <button type="button" class="flex w-full items-center justify-between gap-3 rounded-2xl bg-ink-50 px-4 py-3 text-left text-sm font-bold text-ink-900 ring-1 ring-ink-100 hover:bg-ink-100" x-on:click="steps = !steps" :aria-expanded="steps">
            <span class="flex items-center gap-2"><x-lucide-list-checks class="size-4 text-brand-600" /> {{ $app ? 'Your '.($facebook ? 'Facebook app' : 'Google project').': details and steps' : 'Set it up, step by step' }}</span>
            <x-lucide-chevron-down class="size-4 transition" x-bind:class="steps && 'rotate-180'" />
        </button>
        <div x-show="steps" x-collapse @if ($app && ! $errors->getBag($platform)->any()) x-cloak @endif>
            <ol class="mt-5 space-y-5 text-sm leading-6 text-ink-700" data-steps="{{ $platform }}">
                @if ($facebook)
                    <li class="flex gap-4"><span class="step">1</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Check that your Page can go live.</b> Facebook asks for a Facebook account that is at least 60 days old and a Page with at least 100 followers.
                    </div></li>
                    <li class="flex gap-4"><span class="step">2</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Create your app.</b> Open {{ $link('https://developers.facebook.com/apps/creation/', 'developers.facebook.com/apps/creation') }} and sign in with the Facebook account that manages your Page (the first time, Facebook asks you to register as a developer: it is free). Give the app any name, such as “My live videos”, and your e-mail, then <b>Next</b>.
                    </div></li>
                    <li class="flex gap-4"><span class="step">3</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Say what it is for.</b> Under <b>Use cases</b> choose <b>Manage everything on your Page</b>. Under <b>Business</b> choose <b>I don’t want to connect a business portfolio yet</b>. Go on to the end and press <b>Go to dashboard</b>.
                    </div></li>
                    <li class="flex gap-4"><span class="step">4</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Add these permissions and the Live Video API.</b> In the dashboard open <b>Use cases</b>, press <b>Customize</b>, and in its list add each of these that is not added yet:
                        <span class="mt-1.5 flex flex-wrap gap-1.5">@foreach (\App\Services\Streaming\FacebookLive::SCOPES as $scope)<code class="rounded-lg bg-ink-50 px-2 py-0.5 font-mono text-xs text-ink-900 ring-1 ring-ink-200">{{ $scope }}</code>@endforeach</span>
                        <span class="mt-2 block text-ink-600" data-live-feature>Also add the feature <b class="text-ink-900">Live Video API</b> from the same list. It is what lets LemonJuice start the live video on your Page.</span>
                        <span class="mt-2 block text-ink-600" data-video-permission><b class="text-ink-900">To post videos from the Video editor on your Page too</b> (going live doesn’t need this): press <b>Add use case</b>, add <b>Access the Live Video API</b>, and add <code class="font-mono text-xs">publish_video</code> in it. Once connected, press <b>Allow posting videos</b>. If Facebook doesn’t offer that use case, skip it.</span>
                    </div></li>
                    <li class="flex gap-4"><span class="step">5</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Tell Facebook about LemonJuice.</b> In the dashboard’s left menu open <b>Facebook Login for Business › Settings</b> (on some apps it is <b>Facebook Login › Settings</b>). Check that <b>Client OAuth login</b> and <b>Web OAuth login</b> are on, paste this address in <b>Valid OAuth Redirect URIs</b> exactly as it is, then press <b>Save changes</b>:
                        @include('app.partials.streaming-copy', ['text' => $callback, 'done' => 'Address copied'])
                    </div></li>
                    <li class="flex gap-4"><span class="step">6</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Copy the App ID and App secret.</b> They are in <b>App settings › Basic</b> (press <b>Show</b> for the secret). If Facebook asks for a privacy policy address on that page, use yours or this one:
                        @include('app.partials.streaming-copy', ['text' => route('privacy'), 'done' => 'Address copied'])
                    </div></li>
                    <li class="flex gap-4"><span class="step">7</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Publish the app.</b> Press <b>Publish</b> in the dashboard’s menu (older screens have a switch from <b>Development</b> to <b>Live</b>). Until you do, <b>only you can see your live videos</b>: your followers can’t.
                    </div></li>
                @else
                    <li class="flex gap-4"><span class="step">1</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Turn on live streaming for your channel.</b> Open {{ $link('https://www.youtube.com/features', 'youtube.com/features') }} and verify your phone number. Then, on that channel, open {{ $link('https://studio.youtube.com', 'YouTube Studio') }} and press <b>Create › Go live</b> once: that asks YouTube for live streaming. The first time, YouTube can take up to 24 hours to switch it on.
                    </div></li>
                    <li class="flex gap-4"><span class="step">2</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Create a Google project.</b> Open {{ $link('https://console.cloud.google.com/projectcreate', 'console.cloud.google.com/projectcreate') }}, sign in with the Google account that has your channel, give the project any name and press <b>Create</b>. It is free.
                    </div></li>
                    <li class="flex gap-4"><span class="step">3</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Switch YouTube on in it.</b> Open {{ $link('https://console.cloud.google.com/apis/library/youtube.googleapis.com', 'YouTube Data API v3') }}, check that your project is chosen at the top, and press <b>Enable</b>.
                    </div></li>
                    <li class="flex gap-4"><span class="step">4</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Fill in the sign-in screen.</b> Open {{ $link('https://console.cloud.google.com/auth/overview', 'Google Auth Platform') }} and press <b>Get started</b>. Type an app name and your e-mail, choose <b>External</b> as the audience, then finish.
                    </div></li>
                    <li class="flex gap-4"><span class="step">5</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Publish it.</b> Open {{ $link('https://console.cloud.google.com/auth/audience', 'Audience') }} and press <b>Publish app</b>, so it says <b>In production</b>. If it stays in <b>Testing</b>, Google disconnects LemonJuice every 7 days.
                    </div></li>
                    <li class="flex gap-4"><span class="step">6</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Create the keys for LemonJuice.</b> Open {{ $link('https://console.cloud.google.com/auth/clients', 'Clients') }}, press <b>Create client</b>, choose <b>Web application</b>, and under <b>Authorized redirect URIs</b> add this address:
                        @include('app.partials.streaming-copy', ['text' => $callback, 'done' => 'Address copied'])
                        <span class="mt-2 block">Press <b>Create</b>, then copy the <b>Client ID</b> and the <b>Client secret</b> straight away: Google shows the secret only once.</span>
                    </div></li>
                @endif
                <li class="flex gap-4"><span class="step">{{ $facebook ? 8 : 7 }}</span><div class="min-w-0 flex-1">
                    <b class="text-ink-900">Paste them here and connect.</b>
                    <form method="POST" action="{{ route('streaming.apps.update', $platform) }}" class="mt-3 max-w-xl space-y-4" autocomplete="off">
                        @csrf @method('PUT')
                        <x-ui.input :name="$platform.'_client_id'" :label="$facebook ? 'App ID' : 'Client ID'" :value="$app?->client_id" :bag="$platform" required maxlength="190" autocomplete="off" spellcheck="false" />
                        <x-ui.input :name="$platform.'_client_secret'" type="password" :label="$facebook ? 'App secret' : 'Client secret'" :bag="$platform" :required="! $app" maxlength="255" autocomplete="new-password" :placeholder="$app ? 'Saved. Leave empty to keep it.' : null" hint="Kept encrypted, and never shown again." />
                        @if ($facebook)
                            <x-ui.input name="facebook_config_id" label="Configuration ID (only if your app uses “Facebook Login for Business”)" :value="$app?->config_id" :bag="$platform" inputmode="numeric" maxlength="30" autocomplete="off" hint="Leave it empty if you don’t see one in your app." />
                        @endif
                        <x-ui.button type="submit" icon="plug">Save and connect</x-ui.button>
                    </form>
                    <p class="mt-3 text-ink-600">{{ $facebook
                        ? 'Facebook then asks which Pages to allow. Choose yours and leave every permission on. For another Page later, press Connect again.'
                        : 'Google then asks which account and channel to use, and says it hasn’t verified the app: it is your own app, so choose Advanced, then “Go to” your app. One sign-in connects one channel. For another channel, press Connect again and choose it.' }}</p>
                </div></li>
            </ol>
            <p class="mt-5 text-xs text-ink-500">{{ $facebook ? 'Facebook' : 'Google' }} changes these screens now and then, so a button may have a slightly different name.</p>
            @if ($app)
                <form method="POST" action="{{ route('streaming.apps.destroy', $platform) }}" class="mt-4 border-t border-ink-100 pt-4" data-confirm="Disconnect {{ $platformName }}?" data-confirm-body="LemonJuice forgets your app’s details and all {{ $platformName }} {{ $things }} connected through it. Stream keys stay." data-confirm-ok="Disconnect">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-unplug class="size-4" /> Disconnect {{ $platformName }} from LemonJuice</button>
                </form>
            @endif
        </div>
    </div>
</x-ui.card>
