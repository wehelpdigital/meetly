{{-- The two lists of the Meetings and Webinars pages: upcoming (with a date) and recent. $noun: "meeting" | "webinar";
     $recentEmpty: what to say when nothing was made yet. --}}
<div class="grid gap-8 xl:grid-cols-5">
    {{-- Upcoming --}}
    <section class="xl:col-span-3" aria-labelledby="upcoming-h">
        <div class="mb-3 flex items-center justify-between">
            <h2 id="upcoming-h" class="text-base font-bold text-ink-900">Upcoming</h2>
            <span class="text-xs font-semibold text-ink-500">Philippine time</span>
        </div>
        <x-ui.card padding="p-0">
            @forelse ($upcoming as $room)
                <div class="flex gap-4 border-b border-ink-100 px-4 py-4 last:border-0 sm:px-5" data-room="{{ $room['code'] }}">
                    <div class="grid h-fit w-14 shrink-0 place-items-center rounded-2xl bg-ink-50 py-2 text-center ring-1 ring-ink-100">
                        <span class="text-[11px] font-bold tracking-wide text-accent-600 uppercase">{{ $room['monthLabel'] }}</span>
                        <span class="text-xl leading-none font-extrabold text-ink-900">{{ $room['dayNumber'] }}</span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold text-ink-900">{{ $room['title'] }}</p>
                        <p class="mt-0.5 flex items-center gap-1 text-sm text-ink-600"><x-lucide-clock class="size-3.5 shrink-0" /> {{ $room['whenLabel'] }}</p>
                        @if ($room['repeatLabel'] ?? null)
                            <p class="mt-0.5 flex items-center gap-1 text-xs text-ink-500" data-repeat-label><x-lucide-repeat class="size-3 shrink-0" /> {{ $room['repeatLabel'] }}</p>
                        @endif
                        <p class="mt-1.5 flex flex-wrap items-center gap-1.5 empty:hidden">@include('meet.partials.room-badges', ['room' => $room])</p>
                        @if (($room['short'] ?? 0) > 0)
                            @include('meet.partials.webinar-short', ['room' => $room])
                        @endif
                        <div class="mt-3">@include('meet.partials.room-actions', ['room' => $room])</div>
                    </div>
                </div>
            @empty
                <div class="px-6 py-10 text-center">
                    <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-brand-50 text-brand-600"><x-lucide-calendar class="size-7" /></div>
                    <p class="mt-3 font-semibold text-ink-900">Nothing scheduled</p>
                    <p class="mx-auto mt-1 max-w-sm text-sm text-ink-600">Schedule a {{ $noun }} to get its link now — send it ahead, and start it from here when it's time.</p>
                    <button type="button" class="btn btn-light btn-sm mt-4" x-on:click="show('new')" @disabled($suspended)><x-lucide-calendar-plus class="size-3.5" /> Schedule a {{ $noun }}</button>
                </div>
            @endforelse
        </x-ui.card>
    </section>

    {{-- Recent --}}
    <section class="xl:col-span-2" aria-labelledby="recent-h">
        <h2 id="recent-h" class="mb-3 text-base font-bold text-ink-900">Recent</h2>
        @if ($recent->isEmpty())
            <x-ui.card class="text-center">
                <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-accent-50 text-accent-600"><x-dynamic-component :component="$noun === 'webinar' ? 'lucide-presentation' : 'lucide-video'" class="size-7" /></div>
                <p class="mt-3 font-semibold text-ink-900">No {{ $noun }}s yet</p>
                <p class="mt-1 text-sm text-ink-600">{{ $recentEmpty }}</p>
            </x-ui.card>
        @else
            <div class="space-y-3">
                @foreach ($recent as $room)
                    <div class="card p-4" data-room="{{ $room['code'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="flex items-center gap-2 truncate font-semibold text-ink-900">
                                    @if ($room['live'] > 0)<span class="live-dot shrink-0"></span>@endif
                                    <span class="truncate">{{ $room['title'] }}</span>
                                </p>
                                <p class="mt-0.5 text-xs text-ink-500">{{ $room['whenLabel'] ?? $room['lastLabel'] }}</p>
                            </div>
                            <span class="shrink-0 font-mono text-xs text-ink-400">{{ $room['prettyCode'] }}</span>
                        </div>
                        <p class="mt-2 flex flex-wrap items-center gap-1.5 empty:hidden">@include('meet.partials.room-badges', ['room' => $room])</p>
                        <div class="mt-3 border-t border-ink-100 pt-3">@include('meet.partials.room-actions', ['room' => $room])</div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>
</div>
