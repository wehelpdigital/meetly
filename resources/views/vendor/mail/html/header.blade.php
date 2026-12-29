@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if (trim($slot) === 'LemonJuice.io')
<img src="{{ asset('brand/lemonjuice-mark-192.png') }}" width="36" height="36" alt="" style="vertical-align: middle; border: 0; border-radius: 10px;">&nbsp;<span style="vertical-align: middle; font-family: 'Lemon Milk', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size: 17px; font-weight: bold; letter-spacing: 0.5px; text-transform: uppercase;">LemonJuice<span style="font-family: 'Lemon Milk', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #278a3b;">.io</span></span>
@else
{!! $slot !!}
@endif
</a>
</td>
</tr>
