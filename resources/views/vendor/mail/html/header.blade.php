@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if (trim($slot) === 'LemonJuice.io')
<img src="{{ asset('brand/lemonjuice-mark-192.png') }}" width="36" height="36" alt="" style="vertical-align: middle; border: 0; border-radius: 10px;">&nbsp;<span style="vertical-align: middle; letter-spacing: -0.02em;">LemonJuice<span style="color: #278a3b;">.io</span></span>
@else
{!! $slot !!}
@endif
</a>
</td>
</tr>
