<x-mail::message>
# Join {{ $team->name }} on LemonJuice

{{ $owner->name }} added you to **{{ $team->name }}**, so you can work in their LemonJuice account: their meetings, webinars and the other parts they chose for you.

You sign in with your own LemonJuice account (or make one, free, with this e-mail address), then switch between your own account and {{ $team->name }} any time.

<x-mail::button :url="$url">
Join {{ $team->name }}
</x-mail::button>

If you weren't expecting this, you can ignore this e-mail.

Thanks,<br>
The LemonJuice team
</x-mail::message>
