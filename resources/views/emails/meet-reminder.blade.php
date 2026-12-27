<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])
# {{ $title }} starts {{ $soon }}

Hi {{ $firstName }},

@if ($forHost)
Your meeting **{{ $title }}**{{ $guestName ? ' with ' . $guestName : '' }} starts {{ $soon }}.
@else
This is your reminder: **{{ $title }}**, hosted by {{ $hostName }}, starts {{ $soon }}.
@endif

@if ($yourTime)
<x-mail::panel>
**{{ $yourTime }}**
</x-mail::panel>
@endif

<x-mail::button :url="$joinUrl">
{{ $forHost ? 'Open the meeting' : 'Join the meeting' }}
</x-mail::button>

@if (! $forHost)
No download needed: the link opens in your browser.
@endif

{{ $forHost ? 'LemonJuice' : $hostName }}
</x-mail::message>
