<x-layouts.auth title="Log in" description="Log in to LemonJuice to start or schedule a meeting, open your recordings and manage your plan.">
    <x-slot:corner><span class="hidden sm:inline lg:hidden xl:inline">New to LemonJuice?</span> <a href="{{ route('register') }}" class="font-bold text-brand-700 hover:underline">Sign up<span class="hidden sm:inline"> free</span></a></x-slot:corner>
    <h1 class="text-3xl font-extrabold tracking-tight text-ink-900 shorter:text-2xl shortest:text-xl">Welcome back</h1>
    <p class="mt-2 text-ink-600 shorter:mt-1 shortest:hidden">Log in to start a meeting or open your recordings.</p>

    @if (session('status'))
        <div class="mt-6 flex items-start gap-3 rounded-2xl bg-brand-50 p-4 text-sm font-medium text-brand-800 ring-1 ring-brand-200 short:mt-5 shorter:mt-4 shorter:py-2.5">
            <x-lucide-circle-check class="mt-0.5 size-5 shrink-0" /> {{ session('status') }}
        </div>
    @endif

    @if ($google ?? false)
        <div class="mt-8 short:mt-6 shorter:mt-5 shortest:mt-3">@include('auth.partials.google')</div>
    @endif

    <form method="POST" action="{{ route('login') }}" @class(['space-y-5 short:space-y-4 shorter:space-y-3', 'mt-8 short:mt-6 shorter:mt-5' => ! ($google ?? false)]) x-data="{ show: false, busy: false }" x-on:submit="busy = true">
        @csrf
        <x-ui.input name="email" type="email" label="E-mail" autocomplete="email" required autofocus placeholder="you@example.com" />
        <div>
            <div class="mb-1.5 flex items-center justify-between">
                <label for="f-password" class="text-sm font-semibold text-ink-800">Password</label>
                <a href="{{ route('password.request') }}" class="text-sm font-semibold text-brand-700 hover:underline">Forgot password?</a>
            </div>
            <div class="relative">
                <input id="f-password" name="password" :type="show ? 'text' : 'password'" type="password" required autocomplete="current-password" class="field pr-11">
                <button type="button" class="absolute inset-y-0 right-0 grid w-11 place-items-center text-ink-400 hover:text-ink-700" x-on:click="show = !show" :aria-label="show ? 'Hide password' : 'Show password'">
                    <x-lucide-eye class="size-5" x-show="!show" />
                    <x-lucide-eye-off class="size-5" x-show="show" x-cloak />
                </button>
            </div>
        </div>
        <label class="flex items-center gap-3 text-sm text-ink-700">
            <input type="checkbox" name="remember" value="1" class="checkbox" checked> Keep me logged in
        </label>
        <button type="submit" class="btn btn-primary btn-lg w-full shorter:py-2.5" :disabled="busy">
            <span x-show="!busy">Log in</span>
            <span x-show="busy" x-cloak class="inline-flex items-center gap-2"><x-lucide-loader-circle class="size-5 animate-spin" /> Logging in…</span>
        </button>
    </form>

    {{-- on a low window a message (or a mistake to fix) takes this box's room: whoever reads one has an account --}}
    <div @class(['mt-8 rounded-2xl bg-ink-50 p-4 text-center text-sm text-ink-700 ring-1 ring-ink-100 short:mt-6 short:py-3 shorter:mt-5', 'shorter:hidden' => session('status') || $errors->any()])>
        Joining someone's meeting? You don't need an account — <a href="{{ route('join') }}" class="font-bold text-brand-700 hover:underline">enter the meeting code</a>.
    </div>
</x-layouts.auth>
