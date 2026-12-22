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
**{{ $name }}**@if ($price) · **{{ $price }}**@endif
@if ($price && $oldPrice)
 <s style="color:#8a8fb0;">{{ $oldPrice }}</s>@if ($off) <span style="display:inline-block;padding:1px 7px;border-radius:9px;background:#fde047;color:#0f1024;font-weight:700;">−{{ $off }}%</span>@endif
@endif
@if ($description)
<br>{{ $description }}
@endif
</x-mail::panel>

<x-mail::button :url="$url">
{{ $button }}
</x-mail::button>

Thanks,<br>
{{ $hostName }}
</x-mail::message>
