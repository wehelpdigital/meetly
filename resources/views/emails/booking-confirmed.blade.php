<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])
# You’re booked

Hi {{ $firstName }},

Your **{{ $title }}** with {{ $hostName }} is confirmed.

<x-mail::panel>
**{{ $yourTime }}**
@if ($hostTime)
<br>{{ $hostTime }}
@endif
<br>{{ $lengthLabel }}, online on LemonJuice
</x-mail::panel>

<x-mail::button :url="$joinUrl">
Your join link
</x-mail::button>

The link opens in your browser, no download needed. It’s yours: keep it to yourself.

Add it to your calendar: [Google Calendar]({{ $googleUrl }}) · [Apple / Outlook]({{ $icsUrl }})

@if ($reminders)
We’ll remind you {{ $reminders }}.
@endif

Can’t make it? [Cancel this booking]({{ $manageUrl }}).

See you then,<br>
{{ $hostName }}
</x-mail::message>
