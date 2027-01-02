{{-- GoogleSignInController@showLink: an account with this Google account's e-mail already exists; its password links them once. --}}
<x-layouts.auth title="Link your Google account" :noindex="true">
    <h1 class="text-3xl font-extrabold tracking-tight text-ink-900 shorter:text-2xl">You already have an account</h1>
    <p class="mt-2 text-ink-600 shorter:mt-1">There is a LemonJuice account for <strong class="text-ink-900">{{ $email }}</strong>. Type its password once, and from now on you can sign in with Google in one click.</p>

    <form method="POST" action="{{ route('auth.google.link') }}" class="mt-8 space-y-5 short:mt-6 shorter:mt-5 shorter:space-y-4" x-data="{ busy: false }" x-on:submit="busy = true">
        @csrf
        <div>
            <div class="mb-1.5 flex items-center justify-between">
                <label for="f-password" class="text-sm font-semibold text-ink-800">Password</label>
                <a href="{{ route('password.request') }}" class="text-sm font-semibold text-brand-700 hover:underline">Forgot password?</a>
            </div>
            <input id="f-password" name="password" type="password" required autofocus autocomplete="current-password" class="field {{ $errors->has('password') ? 'ring-red-400' : '' }}">
            @error('password')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn btn-primary btn-lg w-full" :disabled="busy">
            <x-lucide-link class="size-5" /> Link Google and sign in
        </button>
    </form>
    <p class="mt-6 text-center text-sm text-ink-600"><a href="{{ route('login') }}" class="font-bold text-brand-700 hover:underline">Back to log in</a></p>
</x-layouts.auth>
