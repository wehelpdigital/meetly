<x-layouts.auth title="Create your free account" description="Sign up for LemonJuice — free 1-on-1 video meetings, with a live studio and recording built in.">
    <x-slot:corner><span class="hidden sm:inline lg:hidden xl:inline">Already have an account?</span> <a href="{{ route('login') }}" class="font-bold text-brand-700 hover:underline">Log in</a></x-slot:corner>
    <h1 class="text-3xl font-extrabold tracking-tight text-ink-900 shorter:text-2xl shortest:text-xl">Create your free account</h1>
    {{-- the free plan's line goes on the smallest phones; a picked plan's stays --}}
    <p @class(['mt-2 text-ink-600 shorter:mt-1 shorter:text-sm shortest:text-xs', 'shortest:hidden' => ! ($plan && $plan['key'] !== 'free')])>
        @if ($plan && $plan['key'] !== 'free')
            You picked <strong class="text-ink-900">{{ $plan['name'] }}</strong>. Create your account, then pay for your plan.
        @else
            Free forever for 1-on-1 meetings, {{ number_format(\App\Support\Plans::get('free')['monthlyMinutes']) }} minutes a month. No card needed.
        @endif
    </p>

    @if ($google ?? false)
        <div class="mt-8 short:mt-6 shorter:mt-5 shortest:mt-3">@include('auth.partials.google', ['label' => 'Sign up with Google', 'or' => 'sign up with your e-mail'])</div>
    @endif

    <form method="POST" action="{{ route('register') }}" @class(['space-y-5 short:space-y-4 shorter:space-y-3 shortest:space-y-2', 'mt-8 short:mt-6 shorter:mt-5 shortest:mt-3' => ! ($google ?? false)]) x-data="{ show: false, busy: false }" x-on:submit="busy = true">
        @csrf
        <x-ui.input name="name" label="Your name" autocomplete="name" required autofocus placeholder="Juan Dela Cruz" />
        <x-ui.input name="email" type="email" label="Work or personal e-mail" autocomplete="email" required placeholder="you@example.com" />
        {{-- the two passwords side by side once there is room, so the form fits a laptop screen (and the smallest phones) --}}
        <div class="grid gap-5 short:gap-4 shorter:gap-3 shortest:grid-cols-2 shortest:gap-2 sm:grid-cols-2">
            <div>
                <label for="f-password" class="field-label">Password</label>
                <div class="relative">
                    <input id="f-password" name="password" :type="show ? 'text' : 'password'" type="password" required autocomplete="new-password" minlength="8"
                        class="field pr-11 {{ $errors->has('password') ? 'ring-red-400' : '' }}" placeholder="8+ characters">
                    <button type="button" class="absolute inset-y-0 right-0 grid w-11 place-items-center text-ink-400 hover:text-ink-700" x-on:click="show = !show" :aria-label="show ? 'Hide password' : 'Show password'">
                        <x-lucide-eye class="size-5" x-show="!show" />
                        <x-lucide-eye-off class="size-5" x-show="show" x-cloak />
                    </button>
                </div>
                @error('password')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <x-ui.input name="password_confirmation" type="password" label="Confirm password" autocomplete="new-password" required />
        </div>
        <label class="flex items-start gap-3 text-sm text-ink-700">
            <input type="checkbox" name="terms" value="1" class="checkbox mt-0.5" @checked(old('terms')) required>
            <span>I agree to the <a href="{{ route('terms') }}" class="font-semibold text-brand-700 hover:underline" target="_blank">Terms</a> and <a href="{{ route('privacy') }}" class="font-semibold text-brand-700 hover:underline" target="_blank">Privacy Policy</a>.</span>
        </label>
        @error('terms')<p class="field-error -mt-3">{{ $message }}</p>@enderror
        <button type="submit" class="btn btn-primary btn-lg w-full shorter:py-2.5" :disabled="busy">
            <span x-show="!busy">Create account</span>
            <span x-show="busy" x-cloak class="inline-flex items-center gap-2"><x-lucide-loader-circle class="size-5 animate-spin" /> Creating…</span>
        </button>
    </form>
</x-layouts.auth>
