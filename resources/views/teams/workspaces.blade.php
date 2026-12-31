{{-- Your accounts (WorkspaceController::index): their own account and each team they may work in, as big buttons that
     switch to it (also shown right after signing in); invitations waiting for their e-mail; leave a team. --}}
@php
    $initials = fn (string $name) => collect(explode(' ', trim($name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');
@endphp
<x-layouts.app title="Your accounts" heading="Where do you want to work?" subheading="Your own account, or a team you were added to. Switch any time from the menu.">
    <div class="mx-auto max-w-2xl space-y-3">
        <form method="POST" action="{{ route('workspaces.switch') }}">
            @csrf
            <input type="hidden" name="workspace" value="own">
            <button type="submit" @class(['flex w-full items-center gap-4 rounded-3xl bg-white p-4 text-left shadow-soft ring-1 transition hover:ring-lemon-400', 'ring-2 ring-lemon-400' => ! $current, 'ring-ink-100' => $current]) data-workspace="own">
                <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-lemon-300 text-base font-bold text-ink-950">{{ $initials($person->name) }}</span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-base font-bold text-ink-900">Your own account</span>
                    <span class="block truncate text-sm text-ink-500">{{ $person->name }} · {{ $person->currentPlan()['name'] }} plan</span>
                </span>
                @if (! $current)<span class="rounded-full bg-ink-900 px-2.5 py-1 text-xs font-bold text-white">Here now</span>@else<x-lucide-arrow-right class="size-5 text-ink-400" />@endif
            </button>
        </form>

        @foreach ($workspaces as $membership)
            @php($team = $membership->team)
            <div @class(['flex items-center gap-2 rounded-3xl bg-white p-2 pr-3 shadow-soft ring-1', 'ring-2 ring-lemon-400' => $current === $membership->id, 'ring-ink-100' => $current !== $membership->id])>
                <form method="POST" action="{{ route('workspaces.switch') }}" class="min-w-0 flex-1">
                    @csrf
                    <input type="hidden" name="workspace" value="{{ $membership->id }}">
                    <button type="submit" class="flex w-full items-center gap-4 rounded-2xl p-2 text-left hover:bg-ink-50" data-workspace="{{ $membership->id }}">
                        <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-ink-900 text-base font-bold text-lemon-300">{{ $initials($team->name) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-base font-bold text-ink-900">{{ $team->name }}</span>
                            <span class="block truncate text-sm text-ink-500">{{ $team->owner->name }}’s account · {{ collect($membership->sections)->map(fn ($s) => \App\Services\Teams\Teams::SECTIONS[$s]['label'] ?? null)->filter()->implode(', ') }}</span>
                        </span>
                        @if ($current === $membership->id)<span class="rounded-full bg-ink-900 px-2.5 py-1 text-xs font-bold text-white">Here now</span>@else<x-lucide-arrow-right class="size-5 text-ink-400" />@endif
                    </button>
                </form>
                <form method="POST" action="{{ route('workspaces.leave', $membership->id) }}" data-confirm="Leave {{ $team->name }}?" data-confirm-body="You can’t open {{ $team->owner->firstName() }}’s account any more until they invite you again." data-confirm-ok="Leave">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-ghost btn-sm text-ink-500" aria-label="Leave {{ $team->name }}"><x-lucide-log-out class="size-4" /></button>
                </form>
            </div>
        @endforeach

        @foreach ($invitations as $invite)
            <div class="flex flex-wrap items-center gap-4 rounded-3xl bg-lemon-50 p-4 ring-1 ring-lemon-200" data-invitation="{{ $invite->id }}">
                <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-white text-ink-900 ring-1 ring-lemon-200"><x-lucide-mail-plus class="size-5" /></span>
                <span class="min-w-0 flex-[1_1_14rem]">
                    <span class="block text-base font-bold text-ink-900">{{ $invite->team->owner->name }} invited you to {{ $invite->team->name }}</span>
                    <span class="block text-sm text-ink-600">Join to work in their account with your own name.</span>
                </span>
                <form method="POST" action="{{ route('workspaces.accept', $invite->id) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary btn-sm"><x-lucide-user-check class="size-4" /> Join</button>
                </form>
            </div>
        @endforeach

        @if ($workspaces->isEmpty() && $invitations->isEmpty())
            <p class="rounded-3xl bg-white p-5 text-sm text-ink-600 ring-1 ring-ink-100">You’re not in anyone’s team yet. When someone adds you, their account shows up here. Want your own team? <a href="{{ route('team.index') }}" class="font-semibold text-brand-700 hover:underline">See Team</a>.</p>
        @endif
    </div>
</x-layouts.app>
