<x-layouts.auth title="Reset your password" noindex>
    <a href="{{ route('login') }}" class="inline-flex items-center gap-1 text-sm font-semibold text-ink-600 hover:text-ink-900"><x-lucide-arrow-left class="size-4" /> Back to log in</a>
    <h1 class="mt-6 text-3xl font-extrabold tracking-tight text-ink-900">Forgot your password?</h1>
    <p class="mt-2 text-ink-600">Type your e-mail and we'll send you a link to choose a new one.</p>
    @if (session('status'))
        <div class="mt-6 flex items-start gap-3 rounded-2xl bg-emerald-50 p-4 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200">
            <x-lucide-mail-check class="mt-0.5 size-5 shrink-0" /> {{ session('status') }}
        </div>
    @endif
    <form method="POST" action="{{ route('password.email') }}" class="mt-8 space-y-5">
        @csrf
        <x-ui.input name="email" type="email" label="E-mail" autocomplete="email" required autofocus />
        <button type="submit" class="btn btn-primary btn-lg w-full">Send reset link</button>
    </form>
</x-layouts.auth>
