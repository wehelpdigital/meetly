<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])
# You’re registered

Hi {{ $firstName }},

You’re registered for **{{ $title }}**, hosted by {{ $hostName }}.

@if ($yourTime)
<x-mail::panel>
**{{ $yourTime }}**
@if ($hostTime)
<br>{{ $hostTime }}
@endif
@if ($repeats ?? null)
<br>{{ $repeats }} (Philippine time). Your link works for every date.
@endif
</x-mail::panel>
@endif

<x-mail::button :url="$joinUrl">
Your join link
</x-mail::button>

This link is yours: it takes you straight in without the form.
@if ($googleUrl)
Add it to your calendar: [Google Calendar]({{ $googleUrl }}) · [Apple / Outlook]({{ $icsUrl }})
@endif

@if ($reminders)
We’ll remind you {{ $reminders }}.
@endif

See you there,<br>
{{ $hostName }}
</x-mail::message>
