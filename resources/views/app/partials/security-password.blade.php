{{-- The password a Settings › Security change asks for ($bag: its error bag). An account made with Google that has no password yet is asked nothing. --}}
@unless ($user->password_unset)
    <x-ui.input name="current_password" type="password" :id="'pw-'.$bag" label="Your password" :bag="$bag" required autocomplete="current-password" :class="$class ?? 'max-w-xs'" />
@endunless
