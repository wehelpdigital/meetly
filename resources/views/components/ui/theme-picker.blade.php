{{-- Light / Dark / System as three buttons side by side (no menu): changes the look at once and keeps it (Meetly.theme).
     Without script it is a form to POST /theme. --}}
@php($current = \App\Support\Theme::choice())
<form method="POST" action="{{ route('theme.update') }}" x-data="themePicker" x-on:submit.prevent {{ $attributes->class('grid grid-cols-3 gap-1 rounded-2xl bg-ink-100 p-1') }} role="radiogroup" aria-label="Appearance">
    @csrf
    @foreach (['light' => ['Light', 'sun'], 'dark' => ['Dark', 'moon'], 'system' => ['System', 'monitor']] as $choice => [$label, $icon])
        <button type="submit" name="theme" value="{{ $choice }}" role="radio"
            @if ($current === $choice) aria-checked="true" @else aria-checked="false" @endif
            x-on:click.prevent="choose('{{ $choice }}')" x-bind:aria-checked="theme === '{{ $choice }}' ? 'true' : 'false'"
            class="flex min-h-10 items-center justify-center gap-1.5 rounded-xl px-2 text-sm font-semibold text-ink-600 transition hover:text-ink-900 aria-checked:bg-(--lj-white) aria-checked:text-ink-900 aria-checked:shadow-soft aria-checked:ring-1 aria-checked:ring-ink-200">
            <x-dynamic-component :component="'lucide-' . $icon" class="size-4" />
            {{ $label }}
        </button>
    @endforeach
</form>
