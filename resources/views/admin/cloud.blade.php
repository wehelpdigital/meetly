{{-- Admin › Cloud saving (CloudAppsController@index): Meetly's own Google project and Dropbox app, so customers can
     save their recordings to their Google Drive or Dropbox. $apps (provider → CloudApp), $connected (provider → accounts). --}}
@php
    use App\Services\Cloud\CloudSave;
    $link = fn (string $url, string $text) => new \Illuminate\Support\HtmlString('<a href="'.e($url).'" target="_blank" rel="noopener" class="font-semibold text-brand-700 hover:underline">'.e($text).'</a>');
    $host = parse_url(url('/'), PHP_URL_HOST);
@endphp
<x-layouts.admin title="Cloud saving" heading="Cloud saving" subheading="Let customers save their recordings to their own Google Drive or Dropbox. Set each one up once.">
    <div class="grid max-w-4xl gap-6">
        @foreach (CloudSave::PROVIDERS as $provider => $name)
            @php
                $app = $apps[$provider] ?? null;
                $google = $provider === 'google';
                $callback = route('cloud.callback', $provider);
                $count = (int) ($connected[$provider] ?? 0);
            @endphp
            <x-ui.card id="{{ $provider }}" class="scroll-mt-24" data-cloud-app="{{ $provider }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="flex items-center gap-2 text-lg font-bold text-ink-900">{{ $name }}
                            @if ($app)
                                <x-ui.badge color="success">On</x-ui.badge>
                            @else
                                <x-ui.badge color="gray">Not set up</x-ui.badge>
                            @endif
                        </h2>
                        <p class="mt-1 text-sm text-ink-600">{{ $count }} {{ $count === 1 ? 'account saves' : 'accounts save' }} recordings there.</p>
                    </div>
                </div>

                <div class="mt-5" x-data="{ steps: @js(! $app || $errors->getBag($provider)->any()) }">
                    <button type="button" class="flex w-full items-center justify-between gap-3 rounded-2xl bg-ink-50 px-4 py-3 text-left text-sm font-bold text-ink-900 ring-1 ring-ink-100 hover:bg-ink-100" x-on:click="steps = !steps" :aria-expanded="steps">
                        <span class="flex items-center gap-2"><x-lucide-list-checks class="size-4 text-brand-600" /> {{ $app ? 'Details and steps' : 'Set it up, step by step (about 15 minutes)' }}</span>
                        <x-lucide-chevron-down class="size-4 transition" x-bind:class="steps && 'rotate-180'" />
                    </button>
                    <div x-show="steps" x-collapse @if ($app && ! $errors->getBag($provider)->any()) x-cloak @endif>
                        <ol class="mt-5 space-y-5 text-sm leading-6 text-ink-700" data-steps="{{ $provider }}">
                            @if ($google)
                                <li class="flex gap-4"><span class="step">1</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Make a Google project.</b> Open the {{ $link('https://console.cloud.google.com/projectcreate', 'Google Cloud console') }} with LemonJuice’s Google account, name the project “LemonJuice” and press <b>Create</b>.
                                </div></li>
                                <li class="flex gap-4"><span class="step">2</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Switch on the Drive API.</b> Open {{ $link('https://console.cloud.google.com/apis/library/drive.googleapis.com', 'Google Drive API') }} (check the project at the top says LemonJuice) and press <b>Enable</b>.
                                </div></li>
                                <li class="flex gap-4"><span class="step">3</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Say who the app is.</b> Open {{ $link('https://console.cloud.google.com/auth/branding', 'Branding') }} and press <b>Get started</b>: app name <b>LemonJuice.io</b>, your support e-mail, audience <b>External</b>, then <b>Create</b>. Back in Branding, add the home page, privacy policy and terms, and the authorised domain:
                                    @include('app.partials.streaming-copy', ['text' => url('/'), 'done' => 'Copied'])
                                    @include('app.partials.streaming-copy', ['text' => route('privacy'), 'done' => 'Copied'])
                                    @include('app.partials.streaming-copy', ['text' => route('terms'), 'done' => 'Copied'])
                                    @include('app.partials.streaming-copy', ['text' => $host, 'done' => 'Copied'])
                                </div></li>
                                <li class="flex gap-4"><span class="step">4</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Ask for the one permission.</b> Open {{ $link('https://console.cloud.google.com/auth/scopes', 'Data Access') }}, press <b>Add or remove scopes</b>, tick <code class="rounded bg-ink-100 px-1">{{ \App\Services\Cloud\GoogleDrive::SCOPE }}</code> (“See, edit, create and delete only the specific Google Drive files you use with this app”), then <b>Update</b> and <b>Save</b>. It lets LemonJuice see only the files it saves, and it is one of Google’s non-sensitive permissions, so no security review is needed.
                                </div></li>
                                <li class="flex gap-4"><span class="step">5</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Publish it.</b> Open {{ $link('https://console.cloud.google.com/auth/audience', 'Audience') }} and press <b>Publish app</b>, so it says <b>In production</b>. In <b>Testing</b>, only test users can connect and Google disconnects them every 7 days.
                                </div></li>
                                <li class="flex gap-4"><span class="step">6</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Create the keys.</b> Open {{ $link('https://console.cloud.google.com/auth/clients', 'Clients') }}, press <b>Create client</b>, choose <b>Web application</b>, and under <b>Authorized redirect URIs</b> add this address:
                                    @include('app.partials.streaming-copy', ['text' => $callback, 'done' => 'Address copied'])
                                    <span class="mt-2 block">Press <b>Create</b>, then copy the <b>Client ID</b> and the <b>Client secret</b> straight away: Google shows the secret only once.</span>
                                </div></li>
                            @else
                                <li class="flex gap-4"><span class="step">1</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Create the app.</b> Open the {{ $link('https://www.dropbox.com/developers/apps/create', 'Dropbox App Console') }} with LemonJuice’s Dropbox account. Choose <b>Scoped access</b>, then <b>App folder</b>, and give it a name customers will recognise, such as “LemonJuice Recordings” (it must be unused in Dropbox). Their recordings go into <b>Apps › that name</b> in their Dropbox. Press <b>Create app</b>.
                                </div></li>
                                <li class="flex gap-4"><span class="step">2</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Give it its permissions.</b> On the <b>Permissions</b> tab, tick <code class="rounded bg-ink-100 px-1">files.metadata.read</code> and <code class="rounded bg-ink-100 px-1">files.content.write</code> (<code class="rounded bg-ink-100 px-1">account_info.read</code> is ticked already), then press <b>Submit</b>.
                                </div></li>
                                <li class="flex gap-4"><span class="step">3</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Add LemonJuice’s address.</b> On the <b>Settings</b> tab, under <b>OAuth 2 › Redirect URIs</b>, add this address and press <b>Add</b>:
                                    @include('app.partials.streaming-copy', ['text' => $callback, 'done' => 'Address copied'])
                                    <span class="mt-2 block">On the same tab, copy the <b>App key</b> and the <b>App secret</b> (press <b>Show</b>).</span>
                                </div></li>
                                <li class="flex gap-4"><span class="step">4</span><div class="min-w-0 flex-1">
                                    <b class="text-ink-900">Know its limit.</b> A new Dropbox app is “in development”: up to 500 people can connect it, but once 50 have, Dropbox gives you two weeks to apply for production. When this page shows 40 or more accounts, open the <b>Settings</b> tab and press <b>Apply for production</b>.
                                </div></li>
                            @endif
                            <li class="flex gap-4"><span class="step">{{ $google ? 7 : 5 }}</span><div class="min-w-0 flex-1">
                                <b class="text-ink-900">Paste them here.</b>
                                <form method="POST" action="{{ route('admin.cloud.update', $provider) }}" class="mt-3 max-w-xl space-y-4" autocomplete="off">
                                    @csrf @method('PUT')
                                    <x-ui.input :name="$provider.'_client_id'" :label="$google ? 'Client ID' : 'App key'" :value="$app?->client_id" :bag="$provider" required maxlength="190" autocomplete="off" spellcheck="false" />
                                    <x-ui.input :name="$provider.'_client_secret'" type="password" :label="$google ? 'Client secret' : 'App secret'" :bag="$provider" :required="! $app" maxlength="255" autocomplete="new-password" :placeholder="$app ? 'Saved. Leave empty to keep it.' : null" hint="Kept encrypted, and never shown again." />
                                    <x-ui.button type="submit" icon="check">Save</x-ui.button>
                                </form>
                                <p class="mt-3 text-ink-600">Then try it yourself: Settings › Recordings › Connect {{ $name }}, record a short meeting, and check the file arrives.</p>
                            </div></li>
                        </ol>
                        <p class="mt-5 text-xs text-ink-500">{{ $google ? 'Google' : 'Dropbox' }} changes these screens now and then, so a button may have a slightly different name.</p>
                        @if ($app)
                            <form method="POST" action="{{ route('admin.cloud.destroy', $provider) }}" class="mt-4 border-t border-ink-100 pt-4" data-confirm="Switch off {{ $name }}?" data-confirm-body="Customers can no longer save recordings there, and the {{ $count }} connected {{ $count === 1 ? 'account is' : 'accounts are' }} disconnected. Their files stay in their {{ $name }}." data-confirm-ok="Switch off">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-power class="size-4" /> Switch off {{ $name }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            </x-ui.card>
        @endforeach

        @php $google = $apps['google'] ?? null; @endphp
        <x-ui.card id="google-sign-in" class="scroll-mt-24" data-google-sign-in-admin>
            <h2 class="flex items-center gap-2 text-lg font-bold text-ink-900">Sign in with Google
                @if ($google?->sign_in)
                    <x-ui.badge color="success">On</x-ui.badge>
                @else
                    <x-ui.badge color="gray">Off</x-ui.badge>
                @endif
            </h2>
            <p class="mt-1 text-sm text-ink-600">The same Google project can let people sign up and log in with their Google account, in one click. Google only shares their name and e-mail.</p>
            @if (! $google)
                <p class="mt-4 text-sm text-ink-600">Set up Google Drive above first: this uses the same project and keys.</p>
            @else
                <ol class="mt-5 space-y-5 text-sm leading-6 text-ink-700">
                    <li class="flex gap-4"><span class="step">1</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Add a second address.</b> Open {{ $link('https://console.cloud.google.com/auth/clients', 'Clients') }}, open the LemonJuice client, and under <b>Authorized redirect URIs</b> press <b>Add URI</b> and paste this address, then <b>Save</b>:
                        @include('app.partials.streaming-copy', ['text' => \App\Services\Account\GoogleSignIn::redirectUri(), 'done' => 'Address copied'])
                        <span class="mt-2 block">No new permission is needed: name and e-mail are Google's basic ones.</span>
                    </div></li>
                    <li class="flex gap-4"><span class="step">2</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Switch it on.</b>
                        <form method="POST" action="{{ route('admin.cloud.sign-in') }}" class="mt-3 flex flex-wrap items-center gap-3">
                            @csrf @method('PUT')
                            <input type="hidden" name="sign_in" value="{{ $google->sign_in ? 0 : 1 }}">
                            @if ($google->sign_in)
                                <button type="submit" class="btn btn-light"><x-lucide-power class="size-4" /> Switch off</button>
                            @else
                                <x-ui.button type="submit" icon="log-in">Switch on Sign in with Google</x-ui.button>
                            @endif
                        </form>
                        <p class="mt-2 text-ink-600">Then try it in a private window: log in page › <b>Continue with Google</b>.</p>
                    </div></li>
                </ol>
            @endif
        </x-ui.card>

        {{-- Google Calendar for booking pages (App\Services\Calendar): the same project, two calendar permissions --}}
        <x-ui.card id="google-calendar" class="scroll-mt-24" data-google-calendar-admin>
            <h2 class="flex items-center gap-2 text-lg font-bold text-ink-900">Google Calendar for booking pages
                @if ($google)
                    <x-ui.badge color="success">Offered</x-ui.badge>
                @else
                    <x-ui.badge color="gray">Off</x-ui.badge>
                @endif
            </h2>
            <p class="mt-1 text-sm text-ink-600">Hosts connect their Google Calendar in Bookings: their booking pages skip the times they are busy, and each booking goes into their calendar. LemonJuice reads only free and busy, never what their events are.</p>
            @if (! $google)
                <p class="mt-4 text-sm text-ink-600">Set up Google Drive above first: this uses the same project and keys.</p>
            @else
                <ol class="mt-5 space-y-5 text-sm leading-6 text-ink-700">
                    <li class="flex gap-4"><span class="step">1</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Switch on the Calendar API.</b> Open {{ $link('https://console.cloud.google.com/apis/library/calendar-json.googleapis.com', 'Google Calendar API') }} (check the project at the top says LemonJuice) and press <b>Enable</b>.
                    </div></li>
                    <li class="flex gap-4"><span class="step">2</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Ask for the two permissions.</b> Open {{ $link('https://console.cloud.google.com/auth/scopes', 'Data Access') }}, press <b>Add or remove scopes</b>, tick these two, then <b>Update</b> and <b>Save</b>:
                        <code class="mt-2 block rounded bg-ink-100 px-2 py-1 break-all">{{ \App\Services\Calendar\GoogleCalendar::FREEBUSY }}</code>
                        <code class="mt-1 block rounded bg-ink-100 px-2 py-1 break-all">{{ \App\Services\Calendar\GoogleCalendar::EVENTS }}</code>
                        <span class="mt-2 block">Calendar permissions are not among Google’s basic ones: until Google has checked how LemonJuice uses them, people may see a warning that the app isn’t verified. Ask for the check in {{ $link('https://console.cloud.google.com/auth/verification', 'Verification Center') }}; the privacy policy already says what LemonJuice does with calendars.</span>
                    </div></li>
                    <li class="flex gap-4"><span class="step">3</span><div class="min-w-0 flex-1">
                        <b class="text-ink-900">Add one more address.</b> Open {{ $link('https://console.cloud.google.com/auth/clients', 'Clients') }}, open the LemonJuice client, and under <b>Authorized redirect URIs</b> press <b>Add URI</b>, paste this address, then <b>Save</b>:
                        @include('app.partials.streaming-copy', ['text' => route('bookings.calendar.callback'), 'done' => 'Address copied'])
                        <span class="mt-2 block">Then try it: Bookings › <b>Connect Google Calendar</b>.</span>
                    </div></li>
                </ol>
            @endif
        </x-ui.card>
    </div>
</x-layouts.admin>
