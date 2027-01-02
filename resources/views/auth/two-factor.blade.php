{{-- The code page of two-step sign-in (TwoFactorChallengeController@show): $appOn, $emailOn, $method (app | email | recovery), $email (masked). --}}
<x-layouts.auth title="Your sign-in code" :noindex="true">
    <h1 class="text-3xl font-extrabold tracking-tight text-ink-900 shorter:text-2xl shortest:text-xl">One more step</h1>
    <p class="mt-2 text-ink-600 shorter:mt-1 shortest:hidden">Two-step sign-in is on for this account, so type your code to finish.</p>

    <div class="mt-8 short:mt-6 shorter:mt-5 shortest:mt-3" x-data="{ method: @js($method), busy: false }">
        @if ($appOn + $emailOn > 0)
            <div class="mb-5 flex flex-wrap gap-2 max-sm:gap-1.5 shorter:mb-4 shortest:mb-3" role="tablist" aria-label="How to get your code">
                @if ($appOn)
                    <button type="button" role="tab" class="inline-flex items-center gap-2 rounded-full px-3.5 py-2 text-sm font-semibold ring-1 transition max-sm:gap-1.5 max-sm:px-3" :class="method === 'app' ? 'bg-brand-50 text-brand-800 ring-brand-300' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" :aria-selected="method === 'app'" x-on:click="method = 'app'"><x-lucide-smartphone class="size-4" /> Authenticator app</button>
                @endif
                @if ($emailOn)
                    <button type="button" role="tab" class="inline-flex items-center gap-2 rounded-full px-3.5 py-2 text-sm font-semibold ring-1 transition max-sm:gap-1.5 max-sm:px-3" :class="method === 'email' ? 'bg-brand-50 text-brand-800 ring-brand-300' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" :aria-selected="method === 'email'" x-on:click="method = 'email'"><x-lucide-mail class="size-4" /> E-mail</button>
                @endif
                <button type="button" role="tab" class="inline-flex items-center gap-2 rounded-full px-3.5 py-2 text-sm font-semibold ring-1 transition max-sm:gap-1.5 max-sm:px-3" :class="method === 'recovery' ? 'bg-brand-50 text-brand-800 ring-brand-300' : 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-400'" :aria-selected="method === 'recovery'" x-on:click="method = 'recovery'"><x-lucide-life-buoy class="size-4" /> Recovery code</button>
            </div>
        @endif

        <form method="POST" action="{{ route('two-factor.store') }}" class="space-y-5 short:space-y-4 shorter:space-y-3" x-on:submit="busy = true" data-two-factor-form>
            @csrf
            <input type="hidden" name="method" :value="method" value="{{ $method }}">
            <div>
                <label for="f-code" class="field-label">
                    <span x-show="method === 'app'" @if ($method !== 'app') x-cloak @endif>The 6-digit code in your authenticator app</span>
                    <span x-show="method === 'email'" @if ($method !== 'email') x-cloak @endif>The 6-digit code we e-mailed to {{ $email }}</span>
                    <span x-show="method === 'recovery'" @if ($method !== 'recovery') x-cloak @endif>One of your recovery codes (like abcde-12345)</span>
                </label>
                <input id="f-code" name="code" required autofocus autocomplete="one-time-code" maxlength="40" spellcheck="false"
                    :inputmode="method === 'recovery' ? 'text' : 'numeric'" inputmode="{{ $method === 'recovery' ? 'text' : 'numeric' }}"
                    class="field text-center text-2xl font-bold tracking-[0.3em] {{ $errors->has('code') ? 'ring-red-400' : '' }}" placeholder="••••••"
                    @if ($errors->has('code')) aria-invalid="true" aria-describedby="f-code-error" @endif>
                @error('code')<p id="f-code-error" class="field-error">{{ $message }}</p>@enderror
            </div>
            <label class="flex items-center gap-3 text-sm text-ink-700">
                <input type="checkbox" name="trust" value="1" class="checkbox"> Don’t ask again on this device for 30 days
            </label>
            <button type="submit" class="btn btn-primary btn-lg w-full shorter:py-2.5" :disabled="busy">
                <span x-show="!busy">Finish signing in</span>
                <span x-show="busy" x-cloak class="inline-flex items-center gap-2"><x-lucide-loader-circle class="size-5 animate-spin" /> Checking…</span>
            </button>
        </form>

        @if ($emailOn)
            <form method="POST" action="{{ route('two-factor.email') }}" class="mt-4 text-center" x-show="method === 'email'" @if ($method !== 'email') x-cloak @endif>
                @csrf
                <button type="submit" class="text-sm font-semibold text-brand-700 hover:underline">Send me a new code</button>
            </form>
        @endif
    </div>

    <div class="mt-8 rounded-2xl bg-ink-50 p-4 text-sm text-ink-700 ring-1 ring-ink-100 short:mt-6 shorter:mt-5 shorter:py-3 shortest:mt-3">
        <p class="font-semibold text-ink-900">Lost your phone?</p>
        <p class="mt-1">Use one of the recovery codes you saved when you turned this on. No codes left? <a href="{{ route('contact') }}" class="font-bold text-brand-700 hover:underline">Contact support</a> and we’ll help you back in.</p>
    </div>
    <p class="mt-6 text-center text-sm text-ink-600 shorter:mt-4 shortest:mt-3"><a href="{{ route('login') }}" class="font-bold text-brand-700 hover:underline">Back to log in</a></p>
</x-layouts.auth>
