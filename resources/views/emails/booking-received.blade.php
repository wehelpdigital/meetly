<x-mail::message>
# New booking: {{ $name }}

Hi {{ $firstName }},

**{{ $name }}** booked **{{ $title }}**.

<x-mail::panel>
**{{ $yourTime }}**
@if ($guestTime)
<br>Their time: {{ $guestTime }}
@endif
</x-mail::panel>

- **E-mail:** {{ $email }}
@if ($phone)
- **Phone:** {{ $phone }}
@endif
@foreach ($answers as $question => $answer)
- **{{ $question }}:** {{ $answer !== '' ? $answer : '—' }}
@endforeach

@if ($notes)
**Notes from {{ $name }}:**

{{ $notes }}
@endif

@if ($roomUrl)
<x-mail::button :url="$roomUrl">
Open the meeting
</x-mail::button>
@endif

It’s on your [Bookings]({{ $bookingsUrl }}) page. Reply to this e-mail to write to {{ $name }}.

LemonJuice
</x-mail::message>
