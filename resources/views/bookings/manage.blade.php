{{-- The booker's page (/book/manage/{token}, PublicBookingController@manage), in the host's brand: when (in their
     time zone, and the host's when it differs), their personal join link, add to calendar, cancel. Right after
     booking it says "You're booked"; once cancelled it says so and links back to the booking page. --}}
@php
    use App\Services\Meet\MeetJoinForms;
    $cancelled = ! $booking->isConfirmed();
    $past = ! $cancelled && $booking->endsAt->isPast();
    $reminders = $cancelled || $past ? [] : $page->reminderOffsets();
@endphp
<x-layouts.guest-page :title="($cancelled ? 'Cancelled: ' : 'Your booking: ') . $page->title" :brand="$brand" width="max-w-3xl">
    <div class="card overflow-hidden p-0">
        <div class="h-1.5 {{ $cancelled ? 'bg-ink-200' : 'bg-(--brand)' }}"></div>
        <div class="p-6 text-center sm:p-8 short:sm:p-7 shorter:p-5 shorter:sm:p-6 shortest:p-4">
            @if ($cancelled)
                <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-ink-100 text-ink-500 shorter:size-11 shortest:hidden"><x-lucide-calendar-x class="size-7 shorter:size-6" /></span>
                <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl shorter:mt-3 shorter:sm:text-2xl shortest:mt-0">Booking cancelled</h1>
                <p class="mt-1 text-ink-600">
                    <strong class="text-ink-900">{{ $page->title }}</strong> with {{ $hostName }}
                    {{ $booking->cancelledBy === 'host' ? 'was cancelled by the host.' : 'is cancelled.' }}
                </p>
            @else
                <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-(--brand) text-(--brand-ink) shadow-lift shorter:size-11 shortest:hidden"><x-lucide-calendar-check class="size-7 shorter:size-6" /></span>
                <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl shorter:mt-3 shorter:sm:text-2xl shortest:mt-0">{{ session('booked') ? 'You’re booked' : 'Your booking' }}</h1>
                <p class="mt-1 text-ink-600"><strong class="text-ink-900">{{ $page->title }}</strong> with {{ $hostName }}.</p>
            @endif

            <div class="mx-auto mt-5 max-w-md rounded-2xl bg-ink-50 p-4 text-sm ring-1 ring-ink-100 shorter:mt-3 shorter:py-3 shortest:py-2">
                <p class="flex items-center justify-center gap-1.5 font-semibold {{ $cancelled ? 'text-ink-500 line-through' : 'text-ink-900' }}"><x-lucide-calendar-days class="size-4 shrink-0 text-ink-400" /> {{ $whenLabel }}</p>
                @if ($hostWhenLabel)
                    <p class="mt-1 text-ink-600">{{ $hostName }}’s time: {{ $hostWhenLabel }}</p>
                @endif
                <p class="mt-1 text-ink-500">{{ $lengthLabel }} · online meeting</p>
            </div>

            @if (! $cancelled && ! $past && $joinUrl)
                <div class="mx-auto mt-6 max-w-md text-left short:mt-5 shorter:mt-4 shortest:mt-3">
                    <label class="field-label" for="my-link">Your meeting link</label>
                    <div class="flex gap-2">
                        <input id="my-link" class="field font-mono text-xs" value="{{ $joinUrl }}" readonly onclick="this.select()">
                        <button type="button" class="btn btn-light shrink-0" x-data x-on:click="Meetly.copy(@js($joinUrl), 'Link copied')"><x-lucide-copy class="size-4" /> Copy</button>
                    </div>
                    <p class="field-hint">Open it at the time of the meeting. Keep it to yourself: it’s yours.</p>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-2 sm:flex sm:justify-center short:mt-5 shorter:mt-4 shortest:mt-3">
                    <a href="{{ $googleUrl }}" target="_blank" rel="noopener" class="btn btn-light max-sm:px-3 shortest:py-2"><x-lucide-calendar-plus class="size-4 max-sm:hidden" /> Google Calendar</a>
                    <a href="{{ $icsUrl }}" class="btn btn-light max-sm:px-3 shortest:py-2"><x-lucide-download class="size-4 max-sm:hidden" /> Apple / Outlook<span class="max-sm:hidden"> (.ics)</span></a>
                </div>

                <p class="mt-6 text-sm text-ink-600 short:mt-5 shorter:mt-4 shortest:mt-3 shortest:text-xs">
                    We sent the details to <strong class="text-ink-900">{{ $booking->email }}</strong>.
                    @if ($reminders)
                        You’ll get a reminder {{ collect($reminders)->map(fn ($m) => MeetJoinForms::REMINDER_OFFSETS[$m] ?? '')->filter()->join(', ', ' and ') }}.
                    @endif
                </p>
            @elseif ($past)
                <p class="mt-6 text-sm text-ink-600">This meeting has already taken place.</p>
            @endif

            @if ($booking->isCancellable())
                <div class="mt-8 border-t border-ink-100 pt-6 short:mt-6 short:pt-5 shorter:mt-4 shorter:pt-3 shortest:mt-3 shortest:pt-2" x-data="{ sure: false }">
                    <button type="button" class="btn btn-ghost btn-sm text-red-700" x-show="!sure" x-on:click="sure = true"><x-lucide-calendar-x class="size-4" /> Can’t make it? Cancel this booking</button>
                    <form method="POST" action="{{ route('book.cancel', $booking->cancelToken) }}" class="mx-auto max-w-sm" x-show="sure" x-cloak>
                        @csrf
                        <p class="text-sm text-ink-700">Cancel your booking? We’ll let {{ $hostName }} know and free up the time.</p>
                        <div class="mt-3 flex justify-center gap-2">
                            <button type="button" class="btn btn-light btn-sm" x-on:click="sure = false">Keep it</button>
                            <button type="submit" class="btn btn-sm bg-red-600 text-white hover:bg-red-700">Yes, cancel</button>
                        </div>
                    </form>
                </div>
            @endif

            @if (($cancelled || $past) && $rebookUrl)
                <a href="{{ $rebookUrl }}" class="btn btn-lg mt-6 bg-(--brand) text-(--brand-ink) hover:opacity-90"><x-lucide-calendar-plus class="size-5" /> Book another time</a>
            @endif
        </div>
    </div>
</x-layouts.guest-page>
