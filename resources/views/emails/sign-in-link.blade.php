<x-mail::message>
# Sign in to LemonJuice

Hi {{ $firstName }},

Here is the sign-in link our support team sent you. It works once and stops working in {{ $minutes }} minutes.

<x-mail::button :url="$url">
Sign in now
</x-mail::button>

Once you're in, you can set a new password in **Settings**.

If you didn't ask for this, you can ignore this e-mail. Nobody can use the link without your inbox.

Thanks,<br>
The LemonJuice team
</x-mail::message>
