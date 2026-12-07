<x-layouts.auth title="Choose a new password" noindex>
    <h1 class="text-3xl font-extrabold tracking-tight text-ink-900">Choose a new password</h1>
    <form method="POST" action="{{ route('password.update') }}" class="mt-8 space-y-5">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <x-ui.input name="email" type="email" label="E-mail" :value="$email" autocomplete="email" required />
        <x-ui.input name="password" type="password" label="New password" autocomplete="new-password" required hint="At least 8 characters." />
        <x-ui.input name="password_confirmation" type="password" label="Confirm new password" autocomplete="new-password" required />
        <button type="submit" class="btn btn-primary btn-lg w-full">Save new password</button>
    </form>
</x-layouts.auth>
