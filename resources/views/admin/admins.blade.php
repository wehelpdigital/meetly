{{-- Admin › Admins (Admin\AdminsController@index), 20 a page; past 8 admins a search by name or e-mail. Both load only
     the list, in place (App\Support\LiveList, fragment "admins"). --}}
<x-layouts.admin title="Admins" heading="Admins" subheading="People who can open this area and act on every account.">
    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <x-ui.card padding="p-0">
            <x-ui.live-list name="admins">
                <div class="flex flex-wrap items-end justify-between gap-3 px-5 pt-5 sm:px-6">
                    <h2 class="text-base font-bold text-ink-900">{{ number_format($adminCount) }} {{ Str::plural('admin', $adminCount) }}</h2>
                    @if ($searchable)
                        <form method="GET" action="{{ route('admin.admins.index') }}" class="w-full sm:w-64" role="search" data-live-form>
                            <x-ui.list-search :value="$search" placeholder="Search admins" label="Search admins" />
                        </form>
                    @endif
                </div>
                <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
                    @fragment('admins')
                    @if ($admins->isEmpty())
                        <p class="mt-3 border-t border-ink-100 px-5 py-5 text-sm text-ink-500 sm:px-6" data-no-match>
                            No admins match “{{ $search }}”.
                            <a href="{{ route('admin.admins.index') }}" class="font-semibold text-brand-700 hover:underline" x-on:click.prevent="clearSearch()">Clear the search</a>
                        </p>
                    @endif
                    <ul class="mt-3 divide-y divide-ink-100 empty:hidden">
                        @foreach ($admins as $admin)
                            @php($isMe = auth()->user()->is($admin))
                            <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 sm:px-6">
                                <div class="min-w-0">
                                    <a href="{{ route('admin.clients.show', $admin) }}" class="font-semibold text-ink-900 hover:text-brand-700">{{ $admin->name }}</a>
                                    @if ($isMe)<x-ui.badge color="gray">You</x-ui.badge>@endif
                                    @if ($admin->isSuspended())<x-ui.badge color="red">On hold</x-ui.badge>@endif
                                    <p class="truncate text-xs text-ink-500">{{ $admin->email }} · last seen {{ $admin->last_seen_at?->diffForHumans() ?? 'never' }}</p>
                                </div>
                                @unless ($isMe || $adminCount === 1)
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
                    <x-ui.pager :items="$admins" noun="admin" class="border-t border-ink-100 px-5 py-3 sm:px-6" />
                    @endfragment
                </div>
            </x-ui.live-list>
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
