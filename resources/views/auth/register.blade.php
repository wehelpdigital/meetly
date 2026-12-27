<x-layouts.auth title="Create your free account" description="Sign up for LemonJuice — free 1-on-1 video meetings, with a live studio and recording built in.">
    <h1 class="text-3xl font-extrabold tracking-tight text-ink-900">Create your free account</h1>
    <p class="mt-2 text-ink-600">
        @if ($plan && $plan['key'] !== 'free')
            You picked <strong class="text-ink-900">{{ $plan['name'] }}</strong>. Create your account, then pay with GCash or PayPal.
        @else
            Free forever for 1-on-1 meetings, {{ number_format(\App\Support\Plans::get('free')['monthlyMinutes']) }} minutes a month. No card needed.
        @endif
    </p>

    @if ($google ?? false)
        <div class="mt-8">@include('auth.partials.google', ['label' => 'Sign up with Google', 'or' => 'sign up with your e-mail'])</div>
    @endif

    <form method="POST" action="{{ route('register') }}" @class(['space-y-5', 'mt-8' => ! ($google ?? false)]) x-data="{ show: false, busy: false }" x-on:submit="busy = true">
        @csrf
        <x-ui.input name="name" label="Your name" autocomplete="name" required autofocus placeholder="Juan Dela Cruz" />
        <x-ui.input name="email" type="email" label="Work or personal e-mail" autocomplete="email" required placeholder="you@example.com" />
        <div>
            <label for="f-password" class="field-label">Password</label>
            <div class="relative">
                <input id="f-password" name="password" :type="show ? 'text' : 'password'" type="password" required autocomplete="new-password" minlength="8"
                    class="field pr-11 {{ $errors->has('password') ? 'ring-red-400' : '' }}" placeholder="At least 8 characters">
                <button type="button" class="absolute inset-y-0 right-0 grid w-11 place-items-center text-ink-400 hover:text-ink-700" x-on:click="show = !show" :aria-label="show ? 'Hide password' : 'Show password'">
                    <x-lucide-eye class="size-5" x-show="!show" />
                    <x-lucide-eye-off class="size-5" x-show="show" x-cloak />
                </button>
            </div>
            @error('password')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <x-ui.input name="password_confirmation" type="password" label="Confirm password" autocomplete="new-password" required />
        <label class="flex items-start gap-3 text-sm text-ink-700">
            <input type="checkbox" name="terms" value="1" class="checkbox mt-0.5" @checked(old('terms')) required>
            <span>I agree to the <a href="{{ route('terms') }}" class="font-semibold text-brand-700 hover:underline" target="_blank">Terms</a> and <a href="{{ route('privacy') }}" class="font-semibold text-brand-700 hover:underline" target="_blank">Privacy Policy</a>.</span>
        </label>
        @error('terms')<p class="field-error -mt-3">{{ $message }}</p>@enderror
        <button type="submit" class="btn btn-primary btn-lg w-full" :disabled="busy">
            <span x-show="!busy">Create account</span>
            <span x-show="busy" x-cloak class="inline-flex items-center gap-2"><x-lucide-loader-circle class="size-5 animate-spin" /> Creating…</span>
        </button>
    </form>

    <p class="mt-8 text-center text-sm text-ink-600">Already have an account? <a href="{{ route('login') }}" class="font-bold text-brand-700 hover:underline">Log in</a></p>
</x-layouts.auth>
