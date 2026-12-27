<x-mail::message>
# We replied to your message

Hi {{ $firstName }},

{{ $staffName }} from LemonJuice support wrote{{ $number ? ' about ticket ' . $number : '' }}:

<x-mail::panel>
{!! nl2br(e($body)) !!}
</x-mail::panel>

@if ($ticketUrl)
<x-mail::button :url="$ticketUrl">
See the conversation
</x-mail::button>

You can answer on that page, or just reply to this e-mail.
@else
Just reply to this e-mail if you have more questions.
@endif

Thanks,<br>
The LemonJuice team
</x-mail::message>
