<x-mail::message>
@include('emails.partials.meet-brand', ['brand' => $brand])
# {{ $name }}

Hi {{ $firstName }},

You asked for this during **{{ $title }}**. Here it is:

@if ($image)
<div style="text-align:center;margin:0 0 16px;">
<img src="{{ $image }}" alt="{{ $name }}" style="max-width:280px;max-height:280px;border-radius:12px;">
</div>
@endif

<x-mail::panel>
**{{ $name }}**@if ($price) · {{ $price }}@endif
@if ($description)
<br>{{ $description }}
@endif
</x-mail::panel>

<x-mail::button :url="$url">
Get it here
</x-mail::button>

Thanks,<br>
{{ $hostName }}
</x-mail::message>
