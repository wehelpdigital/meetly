<x-mail::message>
# Your password was changed

Hi {{ $firstName }},

Our support team set a new password on your Meetly account, as you asked. You were signed out on every device, so please log in again with the new password.

<x-mail::button :url="$loginUrl">
Log in to Meetly
</x-mail::button>

If you didn't ask for this, write to us right away at {{ $supportEmail }} and we'll lock the account.

Thanks,<br>
The Meetly team
</x-mail::message>
