{{-- Bookings › Google Calendar (CalendarLinkController, CalendarLinks): the host's calendar for their booking pages.
     Connected: which account, the last problem, skip busy times / add bookings, connect again, disconnect. Not connected:
     what it does and Connect (when an admin set up LemonJuice's Google project; else nothing shows).
     $calendar = ['offered' => bool, 'link' => CalendarLink|null]. --}}
@php($link = $calendar['link'])
@if ($link || $calendar['offered'])
    <x-ui.card id="calendar" class="mb-6 scroll-mt-24" data-calendar-card>
        <div class="flex flex-wrap items-start gap-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><x-lucide-calendar-sync class="size-5" /></span>
            <div class="min-w-0 flex-[1_1_12rem]">
                <h2 class="text-base font-bold text-ink-900">{{ $link ? 'Google Calendar connected' : 'Your Google Calendar' }}</h2>
                @if ($link)
                    <p class="truncate text-sm text-ink-600">{{ $link->account_email ?: 'Your Google account' }}</p>
                    @if ($link->last_error)
                        <p class="mt-2 text-sm text-red-700" data-calendar-error><x-lucide-circle-alert class="mr-1 inline size-4" />{{ $link->last_error }}</p>
                    @endif
                @else
                    <p class="mt-0.5 text-sm text-ink-600">Your booking pages skip the times you are busy in Google Calendar, and each booking goes into it.</p>
                @endif
            </div>
            @if ($link)
                <a href="{{ route('bookings.calendar.connect') }}" class="btn btn-light btn-sm"><x-lucide-refresh-cw class="size-4" /> Connect again</a>
            @endif
        </div>

        @if ($link)
            <form method="POST" action="{{ route('bookings.calendar.update') }}" class="mt-4 space-y-3 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100" x-data>
                @csrf @method('PUT')
                <input type="hidden" name="check_busy" value="0">
                <input type="hidden" name="add_events" value="0">
                <label class="flex cursor-pointer items-start gap-3">
                    <input type="checkbox" name="check_busy" value="1" class="checkbox mt-0.5" @checked($link->check_busy) x-on:change="$el.form.submit()">
                    <span>
                        <span class="block text-sm font-bold text-ink-900">Skip the times I’m busy</span>
                        <span class="block text-sm text-ink-600">Only free and busy is read, never what your events are.</span>
                    </span>
                </label>
                <label @class(['flex items-start gap-3', 'cursor-pointer' => $link->can_add_events, 'opacity-60' => ! $link->can_add_events])>
                    <input type="checkbox" name="add_events" value="1" class="checkbox mt-0.5" @checked($link->addsEvents()) @disabled(! $link->can_add_events) x-on:change="$el.form.submit()">
                    <span>
                        <span class="block text-sm font-bold text-ink-900">Add each booking to my calendar</span>
                        <span class="block text-sm text-ink-600">{{ $link->can_add_events ? 'With the join link. A cancelled booking comes off it. Nobody gets an invitation from Google.' : 'Google was not allowed to. Press Connect again and tick that box.' }}</span>
                    </span>
                </label>
                <noscript><button type="submit" class="btn btn-light btn-sm">Save</button></noscript>
            </form>
            <form method="POST" action="{{ route('bookings.calendar.destroy') }}" class="mt-3" data-confirm="Disconnect Google Calendar?" data-confirm-body="Your booking pages stop checking it. Bookings already in it stay there." data-confirm-ok="Disconnect">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-ghost btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"><x-lucide-unplug class="size-4" /> Disconnect</button>
            </form>
        @else
            <a href="{{ route('bookings.calendar.connect') }}" class="btn btn-primary btn-sm mt-4" data-calendar-connect><x-lucide-plug class="size-4" /> Connect Google Calendar</a>
        @endif
    </x-ui.card>
@endif
