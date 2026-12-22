{{-- The host's logo and name at the top of a guest e-mail (only when their plan includes branding). The blank line
     after it ends the HTML block, so the e-mail's "# heading" that follows is read as a heading. --}}
@if ($brand)
<div style="text-align:center;margin:0 0 24px;">
@if ($brand['logoUrl'])
<img src="{{ $brand['logoUrl'] }}" alt="{{ $brand['name'] }}" style="max-height:48px;max-width:200px;">
@else
<span style="display:inline-block;padding:8px 14px;border-radius:12px;background:{{ $brand['primary'] }};color:{{ $brand['primaryInk'] }};font-weight:800;">{{ $brand['name'] }}</span>
@endif
</div>

@endif
