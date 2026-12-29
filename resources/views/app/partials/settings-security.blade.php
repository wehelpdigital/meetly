{{-- Settings › Security (SettingsController::security → $security; SecurityController makes the changes): two-step sign-in
     with an authenticator app and/or codes by e-mail, recovery codes (shown once, from session('recoveryCodes')), and Google sign-in. --}}
@php
    $on = $security['appOn'] || $security['emailOn'];
    $codes = (array) session('recoveryCodes', []);
@endphp
<section id="security" x-show="tab === 'security'" x-cloak class="scroll-mt-24 space-y-6">
    @if ($codes)
        <x-ui.card class="ring-amber-300" data-recovery-codes>
            <div x-data="{ copied: false, codes: @js($codes) }">
                <h2 class="flex items-center gap-2 text-lg font-bold text-ink-900"><x-lucide-life-buoy class="size-5 text-amber-600" /> Save your recovery codes</h2>
                <p class="mt-1 text-sm text-ink-600">If you lose your phone, each of these codes signs you in once. Keep them somewhere safe, like a note on your computer or on paper. We show them only now.</p>
                <ul class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach ($codes as $code)
                        <li class="rounded-xl bg-ink-50 px-3 py-2 text-center font-mono text-sm font-bold tracking-wide text-ink-900 ring-1 ring-ink-100">{{ $code }}</li>
                    @endforeach
                </ul>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" class="btn btn-light btn-sm" x-on:click="navigator.clipboard.writeText(codes.join('\n')).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                        <x-lucide-copy class="size-4" /> <span x-text="copied ? 'Copied' : 'Copy them'">Copy them</span>
                    </button>
                    <a class="btn btn-light btn-sm" download="meetly-recovery-codes.txt" :href="'data:text/plain;charset=utf-8,' + encodeURIComponent('LemonJuice recovery codes for {{ $user->email }}\n\n' + codes.join('\n'))">
                        <x-lucide-download class="size-4" /> Download
                    </a>
                </div>
            </div>
        </x-ui.card>
    @endif

    <x-ui.card>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="flex items-center gap-2 text-lg font-bold text-ink-900">Two-step sign-in
                    @if ($on)<x-ui.badge color="success">On</x-ui.badge>@else<x-ui.badge color="gray">Off</x-ui.badge>@endif
                </h2>
                <p class="mt-1 max-w-2xl text-sm text-ink-600">After your password, LemonJuice asks for a 6-digit code from your phone or your e-mail. Someone who learns your password still can't get in. Good for paid accounts.</p>
            </div>
        </div>

        {{-- The authenticator app --}}
        <div class="mt-6 rounded-2xl p-5 ring-1 ring-ink-100" data-two-factor-app>
            <h3 class="flex items-center gap-2 font-bold text-ink-900"><x-lucide-smartphone class="size-5 text-brand-600" /> Authenticator app
                @if ($security['appOn'])<x-ui.badge color="success">On</x-ui.badge>@endif
            </h3>
            @if ($security['appOn'])
                <p class="mt-1 text-sm text-ink-600">Your app makes a new code every 30 seconds. LemonJuice asks for it when you sign in.</p>
                <div x-data="{ open: @js($errors->getBag('off-app')->any()) }" class="mt-4">
                    <button type="button" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50" x-show="!open" x-on:click="open = true"><x-lucide-trash-2 class="size-4" /> Remove the app</button>
                    <form method="POST" action="{{ route('security.app.destroy') }}" class="flex flex-wrap items-end gap-3" x-show="open" x-cloak>
                        @csrf @method('DELETE')
                        @include('app.partials.security-password', ['bag' => 'off-app'])
                        <x-ui.button type="submit" variant="danger" icon="trash-2">Remove</x-ui.button>
                    </form>
                </div>
            @else
                <p class="mt-1 text-sm text-ink-600">Use a free app on your phone, like Google Authenticator or Microsoft Authenticator.</p>
                <ol class="mt-4 grid gap-5 text-sm text-ink-700 md:grid-cols-[auto_minmax(0,1fr)]">
                    <li class="flex flex-col items-center gap-2">
                        <div class="rounded-2xl bg-white p-2 ring-1 ring-ink-200 [&_svg]:size-44" data-two-factor-qr>{!! $security['qr'] !!}</div>
                        <span class="text-xs text-ink-500">Scan with your app</span>
                    </li>
                    <li class="min-w-0 space-y-3">
                        <p><b class="text-ink-900">1.</b> In the app, press <b>+</b> and scan this code. On this phone? <a href="{{ \App\Services\Account\TwoFactor::otpauthUrl($user, (string) $security['secret']) }}" class="font-semibold text-brand-700 hover:underline">Open it in the app</a>.</p>
                        <p><b class="text-ink-900">Can't scan?</b> Choose “Enter a setup key” and type:
                            <span class="mt-1 block w-fit rounded-lg bg-ink-50 px-3 py-1.5 font-mono text-sm font-bold tracking-wider text-ink-900 ring-1 ring-ink-100 select-all" data-two-factor-key>{{ \App\Services\Account\TwoFactor::spaced((string) $security['secret']) }}</span>
                        </p>
                        <form method="POST" action="{{ route('security.app.confirm') }}" class="space-y-3">
                            @csrf @method('PUT')
                            <p><b class="text-ink-900">2.</b> Type the 6-digit code the app shows for LemonJuice.</p>
                            <div class="flex flex-wrap items-start gap-3">
                                <x-ui.input name="code" id="app-code" bag="app" required inputmode="numeric" autocomplete="one-time-code" maxlength="12" placeholder="123456" class="w-40" />
                                @include('app.partials.security-password', ['bag' => 'app', 'class' => 'w-56'])
                            </div>
                            <x-ui.button type="submit" icon="shield-check">Turn on</x-ui.button>
                        </form>
                    </li>
                </ol>
            @endif
        </div>

        {{-- Codes by e-mail --}}
        @if ($security['emailOn'] || $security['emailAvailable'])
            <div class="mt-4 rounded-2xl p-5 ring-1 ring-ink-100" data-two-factor-email>
                <h3 class="flex items-center gap-2 font-bold text-ink-900"><x-lucide-mail class="size-5 text-brand-600" /> Codes by e-mail
                    @if ($security['emailOn'])<x-ui.badge color="success">On</x-ui.badge>@endif
                </h3>
                @if ($security['emailOn'])
                    <p class="mt-1 text-sm text-ink-600">We e-mail a code to {{ $user->email }} each time you sign in.</p>
                    <div x-data="{ open: @js($errors->getBag('off-email')->any()) }" class="mt-4">
                        <button type="button" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50" x-show="!open" x-on:click="open = true"><x-lucide-mail-x class="size-4" /> Stop e-mail codes</button>
                        <form method="POST" action="{{ route('security.email.destroy') }}" class="flex flex-wrap items-end gap-3" x-show="open" x-cloak>
                            @csrf @method('DELETE')
                            @include('app.partials.security-password', ['bag' => 'off-email'])
                            <x-ui.button type="submit" variant="danger" icon="mail-x">Stop</x-ui.button>
                        </form>
                    </div>
                @else
                    <p class="mt-1 text-sm text-ink-600">No app? We can e-mail the code to {{ $user->email }} instead. We send you one now to check it arrives.</p>
                    <form method="POST" action="{{ route('security.email.code') }}" class="mt-4 flex flex-wrap items-end gap-3">
                        @csrf
                        @include('app.partials.security-password', ['bag' => 'email'])
                        <x-ui.button type="submit" variant="light" icon="send">{{ $security['emailWaiting'] ? 'Send a new code' : 'Send me a code' }}</x-ui.button>
                    </form>
                    @if ($security['emailWaiting'] || $errors->getBag('emailCode')->any())
                        <form method="POST" action="{{ route('security.email.confirm') }}" class="mt-4 flex flex-wrap items-end gap-3">
                            @csrf @method('PUT')
                            <x-ui.input name="code" id="email-code" label="The code we e-mailed you" bag="emailCode" required inputmode="numeric" autocomplete="one-time-code" maxlength="12" placeholder="123456" class="w-48" />
                            <x-ui.button type="submit" icon="shield-check">Turn on</x-ui.button>
                        </form>
                    @endif
                @endif
            </div>
        @endif

        {{-- Recovery codes --}}
        @if ($on)
            <div class="mt-4 rounded-2xl p-5 ring-1 ring-ink-100" data-two-factor-recovery>
                <h3 class="flex items-center gap-2 font-bold text-ink-900"><x-lucide-life-buoy class="size-5 text-brand-600" /> Recovery codes</h3>
                <p class="mt-1 text-sm text-ink-600">
                    {{ $security['recoveryLeft'] }} {{ $security['recoveryLeft'] === 1 ? 'code is' : 'codes are' }} left. Each one signs you in once if you can't get a code.
                    @if ($security['recoveryLeft'] <= 2) <b class="text-amber-700">Make new ones soon.</b> @endif
                </p>
                <form method="POST" action="{{ route('security.recovery') }}" class="mt-4 flex flex-wrap items-end gap-3">
                    @csrf
                    @include('app.partials.security-password', ['bag' => 'recovery'])
                    <x-ui.button type="submit" variant="light" icon="refresh-cw">Make new codes</x-ui.button>
                </form>
            </div>
        @endif
    </x-ui.card>

    @if ($security['googleOn'] || $security['googleLinked'])
        <x-ui.card data-google-account>
            <h2 class="flex items-center gap-2 text-lg font-bold text-ink-900">Sign in with Google
                @if ($security['googleLinked'])<x-ui.badge color="success">Linked</x-ui.badge>@endif
            </h2>
            @if ($security['googleLinked'])
                <p class="mt-1 text-sm text-ink-600">Your Google account signs in to LemonJuice in one click{{ $on ? ', then LemonJuice asks for your code' : '' }}.</p>
                @if ($user->password_unset)
                    <p class="mt-3 text-sm text-ink-600">To stop using Google, first <a href="#password" x-on:click="tab = 'password'" class="font-semibold text-brand-700 hover:underline">choose a password</a>.</p>
                @else
                    <form method="POST" action="{{ route('security.google.destroy') }}" class="mt-4 flex flex-wrap items-end gap-3">
                        @csrf @method('DELETE')
                        @include('app.partials.security-password', ['bag' => 'google'])
                        <x-ui.button type="submit" variant="light" icon="unlink">Stop signing in with Google</x-ui.button>
                    </form>
                @endif
            @else
                <p class="mt-1 text-sm text-ink-600">To use Google, log out, then press <b>Continue with Google</b> on the log-in page with the Google account for {{ $user->email }}.</p>
            @endif
        </x-ui.card>
    @endif
</section>
