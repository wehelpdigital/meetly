{{-- An invitation link (WorkspaceController::join): who invited them and to what. Signed in with the invited e-mail: Join.
     Another account: which e-mail it is for. Not signed in: log in or make an account (they come back here after). --}}
<x-layouts.auth title="Join a team" noindex>
    <div class="grid size-14 place-items-center rounded-2xl bg-lemon-100 text-ink-900"><x-lucide-users-round class="size-7" /></div>
    @if (! $invite || ! $open)
        <h1 class="mt-6 text-3xl font-extrabold tracking-tight text-ink-900">This invitation can’t be used</h1>
        <p class="mt-2 text-ink-600">{{ $invite ? 'That team is not open just now.' : 'It was already used, or a newer link replaced it.' }} Ask whoever invited you for a new link.</p>
        <a href="{{ $person ? route('workspaces.index') : route('login') }}" class="btn btn-light mt-8">{{ $person ? 'Your accounts' : 'Log in' }}</a>
    @else
        @php($team = $invite->team)
        <h1 class="mt-6 text-3xl font-extrabold tracking-tight text-ink-900">Join {{ $team->name }}</h1>
        <p class="mt-2 text-ink-600">{{ $team->owner->name }} invited <strong class="text-ink-900">{{ $invite->email }}</strong> to work in their LemonJuice account. You keep your own account and switch between the two any time.</p>
        @if ($person && $matches)
            <form method="POST" action="{{ route('team.accept', $token) }}" class="mt-8">
                @csrf
                <button type="submit" class="btn btn-primary"><x-lucide-user-check class="size-4" /> Join {{ $team->name }}</button>
            </form>
        @elseif ($person)
            <div class="mt-6 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">You’re signed in as {{ $person->email }}. This invitation is for {{ $invite->email }}: log out and sign in with that e-mail, or ask {{ $team->owner->firstName() }} to invite {{ $person->email }}.</div>
            <form method="POST" action="{{ route('logout') }}" class="mt-6">
                @csrf
                <button type="submit" class="btn btn-light">Log out</button>
            </form>
        @else
            <div class="mt-8 flex flex-wrap gap-3">
                <a href="{{ route('login') }}" class="btn btn-primary"><x-lucide-log-in class="size-4" /> Log in to join</a>
                <a href="{{ route('register') }}" class="btn btn-light">Make a free account</a>
            </div>
            <p class="mt-4 text-sm text-ink-500">Use {{ $invite->email }}. After you log in (or confirm a new account’s e-mail) you come straight back here.</p>
        @endif
    @endif
</x-layouts.auth>
