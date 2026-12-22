<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])
# Your certificate

Hi {{ $firstName }},

Thank you for joining **{{ $event }}** on {{ $date }}. Here is your certificate of attendance.

<x-mail::button :url="$url">
See your certificate
</x-mail::button>

On its page you can print it or save it as a PDF. Anyone can check it is genuine there, with the code **{{ $code }}**.

Thanks,<br>
{{ $hostName }}
</x-mail::message>
