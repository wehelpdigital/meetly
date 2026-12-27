<x-mail::message>
# {{ $setup ? 'Your code to turn on e-mail codes' : 'Your sign-in code' }}

Hi {{ $firstName }},

{{ $setup ? 'Type this code in LemonJuice’s Settings › Security to get your sign-in codes by e-mail:' : 'Type this code in LemonJuice to finish signing in:' }}

<x-mail::panel>
<span style="font-size: 28px; font-weight: 800; letter-spacing: 6px;">{{ $code }}</span>
</x-mail::panel>

It works once, for {{ $minutes }} minutes.

{{ $setup ? 'If you didn’t ask for this, someone may be signed in to your account: change your password in Settings' : 'If you didn’t just try to sign in, someone may know your password: change it in Settings' }}, or write to us at {{ $supportEmail }}.

Thanks,<br>
The LemonJuice team
</x-mail::message>
