{{-- A meeting e-mail in the host's own words (MeetEmails): the body is EmailMarkup's safe HTML, one block per line, so
     the Markdown mail layout passes it through as it is. --}}
<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])

{!! $bodyHtml !!}
</x-mail::message>
