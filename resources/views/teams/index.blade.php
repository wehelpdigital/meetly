{{-- Team (TeamController): the owner's side of team accounts. Not running: what it is and buy it (Billing's checkout,
     type team, 1 or 12 months). Running or ended: the name, the seats, invite by e-mail with what they may open, and each
     member or invitation (what they may open, a new link, remove). --}}
@php
    use App\Support\Currency;
    use App\Support\TeamPack;
    $seatsUsed = $members->count();
    $everything = array_keys($sections);
@endphp
<x-layouts.app title="Team" heading="Team" subheading="Let the people you work with use your account: meetings, webinars, bookings and the rest, as you allow each one.">
    @if (! $running)
        <x-ui.card class="mb-6" data-team-offer>
            <div class="flex flex-wrap items-start gap-5">
                <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-lemon-100 text-ink-900"><x-lucide-users-round class="size-6" /></span>
                <div class="min-w-0 flex-[1_1_18rem]">
                    <h2 class="text-lg font-bold text-ink-900">{{ $team ? 'Your team accounts ended' : 'Team accounts' }}</h2>
                    @if ($team && $endsAt)
                        <p class="mt-1 text-sm text-ink-600">They ended on {{ $endsAt->format('M j, Y') }}. Your members can’t switch to your account until you renew; nothing in it was removed.</p>
                    @else
                        <p class="mt-1 text-sm text-ink-600">An upgrade on top of your plan. Add up to {{ TeamPack::seatsLabel($pack['seats']) }}: each signs in with their own LemonJuice account and switches to yours to work in it, with their own name in meetings. You choose what each one may open; billing, settings and the team stay yours alone.</p>
                    @endif
                    <ul class="mt-4 grid gap-2 text-sm text-ink-700 sm:grid-cols-2">
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> Members use your plan, your brand and your AI credits</li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> In several teams? One click switches between them</li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> Meetings, bookings, contacts, recordings… pick for each person</li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-brand-600" /> Remove someone and their access ends at once</li>
                    </ul>
                </div>
                <div class="w-full rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100 sm:w-64">
                    @if ($pack['enabled'])
                        <p class="text-3xl font-extrabold text-ink-900">{{ Currency::price($pack) }}</p>
                        <p class="text-sm text-ink-500">a month, on any plan</p>
                        <div class="mt-4 grid gap-2">
                            @foreach ([1, 12] as $months)
                                <form method="POST" action="{{ route('billing.checkout') }}">
                                    @csrf
                                    <input type="hidden" name="type" value="team">
                                    <input type="hidden" name="teamMonths" value="{{ $months }}">
                                    <button type="submit" @class(['btn w-full', 'btn-primary' => $months === 1, 'btn-light' => $months === 12]) @disabled($suspended)>
                                        {{ $months === 1 ? 'Buy 1 month' : 'Buy 12 months' }} · {{ Currency::money(TeamPack::priceFor($months)) }}
                                    </button>
                                </form>
                            @endforeach
                        </div>
                        <p class="mt-3 text-xs text-ink-500">No automatic charges: renew when you’re ready.</p>
                    @else
                        <p class="text-sm text-ink-600">Team accounts are not on sale just now. Please try again later.</p>
                    @endif
                </div>
            </div>
        </x-ui.card>
    @endif

    @if ($team || $running)
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
                @if ($link)
                    <x-ui.card data-team-link>
                        <p class="text-sm font-bold text-ink-900">The link for {{ $link['email'] }}</p>
                        <p class="mt-1 text-sm text-ink-600">We e-mailed it. You can also send it yourself (a chat, a text): it works only for {{ $link['email'] }}, and only until they join.</p>
                        @include('app.partials.streaming-copy', ['text' => $link['url'], 'done' => 'Link copied'])
                    </x-ui.card>
                @endif

                {{-- members and invitations --}}
                <x-ui.card id="members" class="scroll-mt-24">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-lg font-bold text-ink-900">Members</h2>
                        <span class="text-sm font-semibold text-ink-500" data-team-seats>{{ $seatsUsed }} of {{ TeamPack::seatsLabel($pack['seats']) }}</span>
                    </div>
                    @forelse ($members as $member)
                        @php($name = $member->user?->name)
                        <div class="mt-4 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" data-team-member="{{ $member->email }}">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-bold text-ink-900">{{ $name ?? $member->email }}</p>
                                    <p class="truncate text-xs text-ink-500">
                                        @if ($member->isActive())
                                            {{ $member->email }} · joined {{ $member->joined_at?->format('M j, Y') }}{{ $member->last_seen_at ? ' · last here '.$member->last_seen_at->diffForHumans() : '' }}
                                        @else
                                            Invited {{ $member->invited_at?->diffForHumans() }} · hasn’t joined yet
                                        @endif
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @unless ($member->isActive())
                                        <form method="POST" action="{{ route('team.members.link', $member->id) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-light btn-sm" @disabled(! $running)><x-lucide-send class="size-4" /> New link</button>
                                        </form>
                                    @endunless
                                    <form method="POST" action="{{ route('team.members.destroy', $member->id) }}" data-confirm="Remove {{ $name ?? $member->email }} from your team?" data-confirm-body="They can’t open your account any more. What they made in it stays." data-confirm-ok="Remove">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-user-minus class="size-4" /> Remove</button>
                                    </form>
                                </div>
                            </div>
                            <form method="POST" action="{{ route('team.members.update', $member->id) }}" class="mt-3" x-data="{ changed: false }" x-on:change="changed = true">
                                @csrf @method('PUT')
                                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Can open</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($sections as $key => $section)
                                        <label class="inline-flex cursor-pointer items-center gap-2 rounded-full bg-white px-3 py-1.5 text-sm font-semibold text-ink-700 ring-1 ring-ink-200 has-checked:bg-lemon-100 has-checked:ring-lemon-400">
                                            <input type="checkbox" name="sections[]" value="{{ $key }}" class="checkbox" @checked($member->may($key))>
                                            {{ $section['label'] }}
                                        </label>
                                    @endforeach
                                </div>
                                <button type="submit" class="btn btn-primary btn-sm mt-3" x-show="changed" x-cloak>Save</button>
                            </form>
                        </div>
                    @empty
                        <p class="mt-3 text-sm text-ink-600">Nobody yet. Invite the people you work with: they join with their own LemonJuice account.</p>
                    @endforelse
                </x-ui.card>
            </div>

            <div class="space-y-6">
                {{-- invite --}}
                <x-ui.card id="invite" class="scroll-mt-24">
                    <h2 class="text-lg font-bold text-ink-900">Invite someone</h2>
                    @if (! $running)
                        <p class="mt-2 text-sm text-ink-600">Renew team accounts to invite people.</p>
                    @elseif ($seatsUsed >= $pack['seats'])
                        <p class="mt-2 text-sm text-ink-600">Your team is full. Remove someone to invite another person.</p>
                    @else
                        <form method="POST" action="{{ route('team.members.store') }}" class="mt-3 space-y-4" x-data="{ all: @js($everything), picked: @js(old('sections', $everything)) }">
                            @csrf
                            <div>
                                <label class="field-label" for="invite-email">Their e-mail</label>
                                <input id="invite-email" type="email" name="email" value="{{ old('email') }}" class="field" required maxlength="190" placeholder="name@company.com">
                                @error('email')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <div class="flex items-center justify-between">
                                    <p class="field-label mb-0">They can open</p>
                                    <button type="button" class="text-xs font-bold text-brand-700 hover:underline" x-on:click="picked = picked.length === all.length ? [] : [...all]" x-text="picked.length === all.length ? 'None' : 'Everything'">None</button>
                                </div>
                                <div class="mt-2 space-y-2">
                                    @foreach ($sections as $key => $section)
                                        <label class="flex cursor-pointer items-start gap-3">
                                            <input type="checkbox" name="sections[]" value="{{ $key }}" class="checkbox mt-0.5" x-model="picked">
                                            <span>
                                                <span class="block text-sm font-bold text-ink-900">{{ $section['label'] }}</span>
                                                <span class="block text-xs text-ink-500">{{ $section['hint'] }}</span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                                @error('sections')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                                <p class="mt-3 text-xs text-ink-500">Billing, settings and this page are always yours alone.</p>
                            </div>
                            <button type="submit" class="btn btn-primary w-full" @disabled($suspended)><x-lucide-user-plus class="size-4" /> Send the invitation</button>
                        </form>
                    @endif
                </x-ui.card>

                {{-- name and how long --}}
                <x-ui.card>
                    <h2 class="text-lg font-bold text-ink-900">Your team</h2>
                    <form method="POST" action="{{ route('team.update') }}" class="mt-3 space-y-3">
                        @csrf @method('PUT')
                        <div>
                            <label class="field-label" for="team-name">Name members see</label>
                            <input id="team-name" type="text" name="name" value="{{ old('name', $team?->name ?? $owner->firstName().'’s team') }}" class="field" required maxlength="80">
                            @error('name')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>
                        <button type="submit" class="btn btn-light btn-sm">Save</button>
                    </form>
                    @if ($running)
                        <div class="mt-5 border-t border-ink-100 pt-4 text-sm text-ink-600" data-team-ends>
                            <p>Paid until <strong class="text-ink-900">{{ $endsAt->format('M j, Y') }}</strong>.</p>
                            @if ($pack['enabled'])
                                <form method="POST" action="{{ route('billing.checkout') }}" class="mt-3">
                                    @csrf
                                    <input type="hidden" name="type" value="team">
                                    <input type="hidden" name="teamMonths" value="1">
                                    <button type="submit" class="btn btn-light btn-sm" @disabled($suspended)>Add a month · {{ Currency::money(TeamPack::priceFor(1)) }}</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </x-ui.card>
            </div>
        </div>
    @endif
</x-layouts.app>
