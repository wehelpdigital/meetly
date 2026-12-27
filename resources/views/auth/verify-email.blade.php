<x-layouts.auth title="Confirm your e-mail" noindex>
    <div class="grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600"><x-lucide-mail class="size-7" /></div>
    <h1 class="mt-6 text-3xl font-extrabold tracking-tight text-ink-900">Check your inbox</h1>
    <p class="mt-2 text-ink-600">We sent a confirmation link to <strong class="text-ink-900">{{ auth()->user()->email }}</strong>. Click it to start using LemonJuice.</p>
    @if (session('status'))
        <div class="mt-6 rounded-2xl bg-emerald-50 p-4 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200">{{ session('status') }}</div>
    @endif
    <div class="mt-8 flex flex-wrap items-center gap-3">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <button type="submit" class="btn btn-primary">Send the link again</button>
        </form>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn btn-ghost">Log out</button>
        </form>
    </div>
</x-layouts.auth>
