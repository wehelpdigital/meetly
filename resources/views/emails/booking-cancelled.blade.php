<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])
# Booking cancelled

Hi {{ $firstName }},

@if ($forHost)
**{{ $guestName }}** cancelled their **{{ $title }}** on {{ $when }}. The time is free again on your booking page.

<x-mail::button :url="$bookingsUrl">
See your bookings
</x-mail::button>

LemonJuice
@else
{{ $hostName }} cancelled your **{{ $title }}** on {{ $when }}. Sorry for the change.

@if ($rebookUrl)
<x-mail::button :url="$rebookUrl">
Pick another time
</x-mail::button>
@endif

{{ $hostName }}
@endif
</x-mail::message>
