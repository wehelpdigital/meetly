{{-- A booking page that isn't taking bookings (switched off, deleted, or the owner's plan no longer includes booking
     pages): PublicBookingController@closed, status 404. In the host's brand when the page still exists. --}}
<x-layouts.guest-page title="Not taking bookings" :brand="$brand">
    <div class="card overflow-hidden p-0">
        <div class="h-1.5 bg-ink-200"></div>
        <div class="p-6 text-center sm:p-8 short:sm:p-7 shorter:p-5 shorter:sm:p-6">
            <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-ink-100 text-ink-500"><x-lucide-calendar-x class="size-7" /></span>
            <h1 class="mt-4 text-2xl font-extrabold tracking-tight text-ink-900">This booking page isn’t taking bookings right now</h1>
            <p class="mt-2 text-ink-600">The link may be old, or the host has paused it. If you were sent here, ask them for a new link.</p>
            <p class="mt-4 text-sm text-ink-500">Already booked? Your booking still stands: use the link in your confirmation e-mail.</p>
        </div>
    </div>
</x-layouts.guest-page>
