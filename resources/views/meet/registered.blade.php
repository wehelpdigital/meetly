{{-- "You're registered" (/m/{code}/r/{token}, MeetRegistrationController@done): when (in the guest's own time too),
     their personal link, add to calendar, and the reminders they'll get. --}}
@php
    use App\Services\Meet\MeetJoinForms;
    $what = $room->isWebinar() ? 'webinar' : 'meeting';
@endphp
<x-layouts.guest-page :title="'You’re registered: ' . $room->title" :brand="$brand">
    <div class="card overflow-hidden p-0">
        <div class="h-1.5 bg-(--brand)"></div>
        <div class="p-6 text-center sm:p-8 short:sm:p-7 shorter:p-5 shorter:sm:p-6 shortest:p-4">
            <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-(--brand) text-(--brand-ink) shadow-lift shorter:size-11 shortest:hidden"><x-lucide-check class="size-7 shorter:size-6" /></span>
            <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl shorter:mt-3 shorter:sm:text-2xl shortest:mt-0">You’re registered</h1>
            <p class="mt-1 text-ink-600">for <strong class="text-ink-900">{{ $room->title }}</strong>, hosted by {{ $hostName }}.</p>

            @if ($whenLabel)
                <div class="mx-auto mt-5 max-w-md rounded-2xl bg-ink-50 p-4 text-sm ring-1 ring-ink-100 shorter:mt-4 shorter:py-3 shortest:mt-3 shortest:py-2">
                    <p class="flex items-center justify-center gap-1.5 font-semibold text-ink-900"><x-lucide-calendar-days class="size-4 text-ink-400" /> {{ $whenLabel }}</p>
                    <p class="mt-1 hidden text-ink-700" data-local-time="{{ $startsAtMs }}">Your time: <strong><span></span></strong></p>
                    @if ($lengthLabel)<p class="mt-1 text-ink-500">{{ $lengthLabel }}</p>@endif
                    @if ($repeatLabel ?? null)
                        <p class="mt-2 flex items-center justify-center gap-1.5 text-ink-700" data-repeat-label><x-lucide-repeat class="size-4 text-ink-400" /> {{ $repeatLabel }} (Philippine time). Your link works for every date.</p>
                    @endif
                </div>
            @endif

            <div class="mx-auto mt-6 max-w-md text-left short:mt-5 shorter:mt-4 shortest:mt-3">
                <label class="field-label" for="my-link">Your personal link</label>
                <div class="flex gap-2">
                    <input id="my-link" class="field font-mono text-xs" value="{{ $joinUrl }}" readonly onclick="this.select()">
                    <button type="button" class="btn btn-light shrink-0" x-data x-on:click="Meetly.copy(@js($joinUrl), 'Link copied')"><x-lucide-copy class="size-4" /> Copy</button>
                </div>
                <p class="field-hint">Use it to come in without the form. Keep it to yourself: it’s yours.</p>
            </div>

            {{-- on a phone the two calendar buttons share a row --}}
            <div class="mt-6 grid grid-cols-2 gap-2 sm:flex sm:justify-center short:mt-5 shorter:mt-4 shortest:mt-3">
                @if ($straightIn)
                    <a href="{{ $joinUrl }}" class="btn btn-lg col-span-2 bg-(--brand) text-(--brand-ink) hover:opacity-90 shorter:py-2.5"><x-lucide-log-in class="size-5" /> Join the {{ $what }} now</a>
                @endif
                @if ($googleUrl)
                    <a href="{{ $googleUrl }}" target="_blank" rel="noopener" @class(['btn btn-light max-sm:px-3 shortest:py-2', 'col-span-2' => ! $icsUrl])><x-lucide-calendar-plus class="size-4 max-sm:hidden" /> Google Calendar</a>
                @endif
                @if ($icsUrl)
                    <a href="{{ $icsUrl }}" @class(['btn btn-light max-sm:px-3 shortest:py-2', 'col-span-2' => ! $googleUrl])><x-lucide-download class="size-4 max-sm:hidden" /> Apple / Outlook<span class="max-sm:hidden"> (.ics)</span></a>
                @endif
            </div>

            <p class="mt-6 text-sm text-ink-600 short:mt-5 shorter:mt-4 shortest:mt-3 shortest:text-xs">
                @if ($room->scheduledAt)We sent the link to <strong class="text-ink-900">{{ $registration->email }}</strong>.@endif
                @if ($reminders)
                    You’ll get a reminder {{ collect($reminders)->map(fn ($m) => MeetJoinForms::offsetLabel((int) $m))->join(', ', ' and ') }}.
                @endif
            </p>
        </div>
    </div>

    <x-slot:scripts>
        <script>
            (function () {
                const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
                document.querySelectorAll('[data-local-time]').forEach((el) => {
                    if (!tz || tz === 'Asia/Manila') return;
                    el.querySelector('span').textContent = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }).format(new Date(Number(el.dataset.localTime)));
                    el.classList.remove('hidden');
                });
            })();
        </script>
    </x-slot:scripts>
</x-layouts.guest-page>
