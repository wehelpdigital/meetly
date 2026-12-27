<x-layouts.admin title="Admins" heading="Admins" subheading="People who can open this area and act on every account.">
    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <x-ui.card padding="p-0">
            <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">{{ $admins->count() }} {{ Str::plural('admin', $admins->count()) }}</h2>
            <ul class="mt-3 divide-y divide-ink-100">
                @foreach ($admins as $admin)
                    @php($isMe = auth()->user()->is($admin))
                    <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 sm:px-6">
                        <div class="min-w-0">
                            <a href="{{ route('admin.clients.show', $admin) }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $admin->name }}</a>
                            @if ($isMe)<x-ui.badge color="gray">You</x-ui.badge>@endif
                            @if ($admin->isSuspended())<x-ui.badge color="red">On hold</x-ui.badge>@endif
                            <p class="truncate text-xs text-ink-500">{{ $admin->email }} · last seen {{ $admin->last_seen_at?->diffForHumans() ?? 'never' }}</p>
                        </div>
                        @unless ($isMe || $admins->count() === 1)
                            <form method="POST" action="{{ route('admin.clients.admin', $admin) }}">
                                @csrf
                                <input type="hidden" name="make" value="0">
                                <input type="hidden" name="back" value="admins">
                                <button type="submit" class="btn btn-light btn-sm"><x-lucide-shield-off class="size-3.5" /> Revoke</button>
                            </form>
                        @endunless
                    </li>
                @endforeach
            </ul>
            <p class="border-t border-ink-100 px-5 py-3 text-xs text-ink-500 sm:px-6">You can't revoke yourself, and the last admin can't be revoked. On the server: <code class="rounded bg-ink-100 px-1">php artisan meetly:admin email@example.com</code></p>
        </x-ui.card>

        <x-ui.card>
            <h2 class="text-base font-bold text-ink-900">Make someone an admin</h2>
            <p class="mt-1 text-sm text-ink-600">They need a LemonJuice account first.</p>
            <form method="POST" action="{{ route('admin.admins.store') }}" class="mt-4 space-y-3">
                @csrf
                <x-ui.input name="email" type="email" label="Their e-mail" bag="grant" required maxlength="190" placeholder="name@example.com" />
                <x-ui.button type="submit" icon="shield-check">Make admin</x-ui.button>
            </form>
        </x-ui.card>
    </div>
</x-layouts.admin>
