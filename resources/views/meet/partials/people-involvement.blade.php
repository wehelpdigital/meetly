{{-- On a meeting's People tab: how each of its people who are in the owner's contacts took part (App\Services\Crm\Involvement
     ::forRoom): each visit in and out, minutes and share of the run, products clicked with the time, and a link to
     their contact. $involvement, $room, $crm (RoomContactsController::forPage). --}}
<x-ui.card padding="p-0" data-people-involvement>
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
        <div>
            <h2 class="text-base font-bold text-ink-900">How each one took part</h2>
            <p class="text-sm text-ink-600">People in your contacts: each visit, how much of it they stayed, what they clicked. Times are Philippine time.</p>
        </div>
        @if ($involvement !== [])
            <a href="{{ route('contacts.index', ['meeting' => $room->id]) }}" class="btn btn-light btn-sm"><x-lucide-contact-round class="size-3.5" /> See them in Contacts</a>
        @endif
    </div>
    @if ($involvement === [])
        <p class="px-5 py-8 text-center text-sm text-ink-500">
            @if (! $crm['settings']['on'])
                This {{ $room->isWebinar() ? 'webinar' : 'meeting' }} doesn’t add its people to your contacts: turn it on in its <a href="#crm" x-on:click="tab = 'crm'" class="font-semibold text-brand-700 hover:underline">Contacts step</a>.
            @else
                Nobody here is in your contacts yet. People with an e-mail (from the join form, a booking, or signed in to LemonJuice) show here once they register or come in.
            @endif
        </p>
    @else
        <ul class="divide-y divide-ink-100">
            @foreach ($involvement as $row)
                <li class="grid gap-3 px-5 py-4 md:grid-cols-[minmax(0,14rem)_minmax(0,1fr)_minmax(0,14rem)]" data-person="{{ $row['contact']['id'] }}">
                    <div class="min-w-0">
                        <a href="{{ $row['contact']['url'] }}" class="block truncate font-semibold text-ink-900 hover:text-brand-700">{{ $row['contact']['name'] }}</a>
                        <p class="truncate text-xs text-ink-500">{{ $row['contact']['email'] }}</p>
                        @if ($row['visits'] === [])
                            <x-ui.badge color="amber" class="mt-1">{{ $row['registered'] ? 'Registered, didn’t come' : 'Didn’t come in' }}</x-ui.badge>
                        @endif
                    </div>
                    <div class="min-w-0 text-sm text-ink-700">
                        @if ($row['visits'] !== [])
                            <p class="font-semibold text-ink-900 tabular-nums">{{ $row['minutes'] }} min @if ($row['percent'] !== null)<span class="font-medium text-ink-500">· {{ $row['percent'] }}% of it</span>@endif</p>
                            @if ($row['percent'] !== null)
                                <div class="mt-1 h-1.5 w-full max-w-60 overflow-hidden rounded-full bg-ink-100" aria-hidden="true"><div class="h-full rounded-full bg-brand-500" style="width: {{ $row['percent'] }}%"></div></div>
                            @endif
                            <ul class="mt-1.5 space-y-0.5 text-xs text-ink-600">
                                @foreach ($row['visits'] as $visit)
                                    <li class="tabular-nums"><x-lucide-log-in class="inline size-3 text-ink-500" /> {{ $visit['in'] }} → {{ $visit['out'] ?? 'still in' }} · {{ $visit['minutes'] }} min</li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <div class="min-w-0 text-xs text-ink-600">
                        @foreach ($row['clicks'] as $click)
                            <p class="truncate"><x-lucide-mouse-pointer-click class="inline size-3 text-ink-500" /> {{ $click['product'] }} · {{ $click['at'] }}</p>
                        @endforeach
                        @php($more = array_filter([
                            $row['codes'] ? $row['codes'] . ' ' . ($row['codes'] === 1 ? 'code' : 'codes') . ' typed' : null,
                            $row['polls'] ? $row['polls'] . ' ' . ($row['polls'] === 1 ? 'poll answer' : 'poll answers') : null,
                            $row['chat'] ? $row['chat'] . ' ' . ($row['chat'] === 1 ? 'chat message' : 'chat messages') : null,
                            $row['hands'] ? $row['hands'] . ' ' . ($row['hands'] === 1 ? 'raised hand' : 'raised hands') : null,
                        ]))
                        @if ($more)
                            <p class="mt-0.5">{{ implode(' · ', $more) }}</p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</x-ui.card>
