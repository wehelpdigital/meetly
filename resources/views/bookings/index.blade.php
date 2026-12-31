{{-- Bookings (/bookings, BookingPagesController@index): the host's booking pages (copy the link, open, edit, delete)
     and the times people booked, each in its page's time zone (Philippine time by default), 10 a page with a search
     (who booked, their e-mail, the page) that loads only that list, in place (fragment "bookings"), and the host's
     Google Calendar (bookings.partials.calendar). --}}
<x-layouts.app title="Bookings" heading="Bookings" subheading="Let clients book a time on their own. They see your free times in their time zone; you get them in yours.">
    <x-slot:actions>
        <a href="{{ route('bookings.create') }}" class="btn btn-primary {{ $suspended ? 'pointer-events-none opacity-55' : '' }}"><x-lucide-calendar-plus class="size-4" /> New booking page</a>
    </x-slot:actions>

    <div class="grid gap-8 xl:grid-cols-5">
        {{-- Upcoming bookings --}}
        <section class="xl:col-span-3" aria-labelledby="upcoming-h">
            <x-ui.live-list name="bookings">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 id="upcoming-h" class="text-base font-bold text-ink-900">Upcoming bookings</h2>
                    @if ($anyUpcoming)
                        <form method="GET" action="{{ route('bookings.index') }}" class="w-full sm:w-72" role="search" data-live-form>
                            <x-ui.list-search :value="$search" placeholder="Search by name, e-mail or page" label="Search upcoming bookings" />
                        </form>
                    @endif
                </div>
                <div class="scroll-mt-24 transition-opacity" :class="busy && 'opacity-60'" :aria-busy="busy" data-live-region>
                    @fragment('bookings')
                    <x-ui.card padding="p-0">
                        @forelse ($upcoming as $b)
                            <div class="flex flex-col gap-3 border-b border-ink-100 px-4 py-4 last:border-0 sm:flex-row sm:items-start sm:gap-4 sm:px-5" data-booking="{{ $b['id'] }}" x-data="{ more: false }">
                                <div class="grid w-14 shrink-0 place-items-center rounded-2xl bg-ink-50 py-2 text-center ring-1 ring-ink-100">
                                    <span class="text-[11px] font-bold tracking-wide text-accent-700 uppercase">{{ $b['monthLabel'] }}</span>
                                    <span class="text-xl leading-none font-extrabold text-ink-900">{{ $b['dayNumber'] }}</span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-semibold text-ink-900">{{ $b['name'] }} <span class="font-normal text-ink-500">· {{ $b['pageTitle'] }}</span></p>
                                    <p class="mt-0.5 text-sm text-ink-600"><x-lucide-clock class="inline size-3.5" /> {{ $b['dayLabel'] }}, {{ $b['timeLabel'] }} <span class="text-ink-500">({{ $b['zoneLabel'] }})</span></p>
                                    @if ($b['guestTime'])<p class="text-xs text-ink-500">Their time: {{ $b['guestTime'] }}</p>@endif
                                    <button type="button" class="mt-1 text-xs font-semibold text-brand-700 hover:underline" x-on:click="more = !more" x-text="more ? 'Hide details' : 'Details'">Details</button>
                                    <dl class="mt-2 space-y-1 text-sm text-ink-700" x-show="more" x-cloak>
                                        <div><dt class="inline font-semibold">E-mail:</dt> <dd class="inline"><a href="mailto:{{ $b['email'] }}" class="hover:underline">{{ $b['email'] }}</a></dd></div>
                                        @if ($b['phone'])<div><dt class="inline font-semibold">Phone:</dt> <dd class="inline">{{ $b['phone'] }}</dd></div>@endif
                                        @foreach ($b['answers'] as $question => $answer)
                                            <div><dt class="inline font-semibold">{{ $question }}:</dt> <dd class="inline">{{ $answer !== '' ? $answer : '—' }}</dd></div>
                                        @endforeach
                                        @if ($b['notes'])<div><dt class="font-semibold">Notes:</dt> <dd class="whitespace-pre-line">{{ $b['notes'] }}</dd></div>@endif
                                    </dl>
                                </div>
                                <div class="flex shrink-0 flex-wrap items-center gap-2">
                                    @if ($b['cancellable'])
                                        <form method="POST" action="{{ route('bookings.cancel', $b['id']) }}" data-confirm="Cancel the booking with {{ $b['name'] }}?" data-confirm-body="We’ll e-mail them to say it’s cancelled." data-confirm-ok="Cancel booking" data-confirm-cancel="Keep it">
                                            @csrf
                                            <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-x class="size-3.5" /> Cancel</button>
                                        </form>
                                    @endif
                                    @if ($b['roomUrl'])
                                        <a href="{{ $b['roomUrl'] }}" class="btn btn-primary btn-sm">Start <x-lucide-arrow-right class="size-3.5" /></a>
                                    @endif
                                </div>
                            </div>
                        @empty
                            @if ($search !== '')
                                <div class="px-5 py-6 text-sm text-ink-500" data-no-match>
                                    No upcoming bookings match “{{ $search }}”.
                                    <a href="{{ route('bookings.index') }}" class="font-semibold text-brand-700 hover:underline" x-on:click.prevent="clearSearch()">Clear the search</a>
                                </div>
                            @else
                                <div class="px-6 py-10 text-center">
                                    <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600"><x-lucide-calendar-check class="size-7" /></div>
                                    <p class="mt-3 font-semibold text-ink-900">No bookings yet</p>
                                    <p class="mx-auto mt-1 max-w-sm text-sm text-ink-600">Share your booking page link. When someone books, it shows up here and in your inbox.</p>
                                </div>
                            @endif
                        @endforelse
                        <x-ui.pager :items="$upcoming" noun="upcoming booking" class="border-t border-ink-100 px-4 py-3 sm:px-5" />
                    </x-ui.card>
                    @endfragment
                </div>
            </x-ui.live-list>

            @if ($cancelled)
                <h3 class="mt-6 mb-2 text-sm font-bold text-ink-700">Recently cancelled</h3>
                <x-ui.card padding="p-0">
                    @foreach ($cancelled as $b)
                        <div class="flex items-center justify-between gap-3 border-b border-ink-100 px-4 py-3 text-sm last:border-0 sm:px-5">
                            <span class="min-w-0 truncate text-ink-600"><span class="font-semibold text-ink-800 line-through">{{ $b['name'] }}</span> · {{ $b['dayLabel'] }}, {{ $b['timeLabel'] }}</span>
                            <x-ui.badge color="gray">{{ $b['cancelledBy'] === 'host' ? 'You cancelled' : 'They cancelled' }}</x-ui.badge>
                        </div>
                    @endforeach
                </x-ui.card>
            @endif
        </section>

        {{-- Booking pages --}}
        <section class="xl:col-span-2" aria-labelledby="pages-h">
            @include('bookings.partials.calendar')
            <h2 id="pages-h" class="mb-3 text-base font-bold text-ink-900">Your booking pages</h2>
            @forelse ($pages as $page)
                <div class="card mb-3 p-4" data-page="{{ $page->slug }}">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-ink-900">{{ $page->title }}</p>
                            <p class="mt-0.5 text-xs text-ink-500">{{ \App\Models\BookingPage::DURATIONS[$page->durationMinutes] ?? $page->durationMinutes . ' minutes' }} · {{ \App\Support\MeetTime::zoneName($page->zone()) }}</p>
                        </div>
                        @if (! $page->isActive)
                            <x-ui.badge color="gray">Off</x-ui.badge>
                        @elseif ($suspended)
                            <x-ui.badge color="amber">Paused</x-ui.badge>
                        @else
                            <x-ui.badge color="success">{{ (int) ($counts[$page->id] ?? 0) }} upcoming</x-ui.badge>
                        @endif
                    </div>
                    <p class="mt-2 truncate font-mono text-xs text-ink-500">{{ $page->publicUrl() }}</p>
                    <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-ink-100 pt-3">
                        <button type="button" class="btn btn-ghost btn-sm" x-on:click="Meetly.copy(@js($page->publicUrl()), 'Booking link copied')"><x-lucide-link class="size-3.5" /> Copy link</button>
                        <a href="{{ $page->publicUrl() }}" target="_blank" rel="noopener" class="btn btn-ghost btn-sm"><x-lucide-external-link class="size-3.5" /> Open</a>
                        <a href="{{ route('bookings.edit', $page->id) }}" class="btn btn-ghost btn-sm"><x-lucide-pencil class="size-3.5" /> Edit</a>
                        <form method="POST" action="{{ route('bookings.destroy', $page->id) }}" data-confirm="Delete “{{ $page->title }}”?" data-confirm-body="Its link will stop taking bookings. Meetings already booked stay." data-confirm-ok="Delete page">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700" aria-label="Delete {{ $page->title }}"><x-lucide-trash-2 class="size-3.5" /></button>
                        </form>
                    </div>
                </div>
            @empty
                <x-ui.card class="text-center">
                    <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-accent-50 text-accent-600"><x-lucide-link class="size-7" /></div>
                    <p class="mt-3 font-semibold text-ink-900">No booking pages yet</p>
                    <p class="mt-1 text-sm text-ink-600">Make one for each kind of meeting: a 15-minute intro, a 1-hour consultation…</p>
                    @unless ($suspended)
                        <a href="{{ route('bookings.create') }}" class="btn btn-light btn-sm mt-4"><x-lucide-calendar-plus class="size-3.5" /> New booking page</a>
                    @endunless
                </x-ui.card>
            @endforelse
        </section>
    </div>
</x-layouts.app>
