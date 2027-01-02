{{-- The tabs above an admin list (Orders, Support tickets, Subscriptions): radios of the list's live form
     (App\Support\LiveList), so picking one loads only the list, in place, keeping the search; the Filter button sends
     them without the script. The chosen tab is dark (lemon in the dark look, where dark would not stand out). Picking
     one says so to the page ('list-tab', {name, value}), before the list loads.
     $options: value => label; $counts: value => how many, beside the label; $alert: [value, classes] for a count that
     wants attention (orders a person must look at). --}}
@props(['name', 'options', 'value' => '', 'counts' => [], 'alert' => null, 'label' => 'Show'])
@php
    $value = (string) $value;
    // bg-ink-900 keeps its light colours in the dark look (dark.css), so dark: makes it lemon there
    $on = 'bg-ink-900 text-white ring-ink-900 dark:bg-lemon-400 dark:text-ink-950 dark:ring-lemon-400';
    $off = 'bg-white text-ink-700 ring-ink-200 hover:ring-ink-300';
@endphp
<fieldset {{ $attributes->merge(['class' => 'relative flex min-w-0 gap-2 overflow-x-auto p-1']) }} x-data="{ tab: @js($value) }" data-list-tabs="{{ $name }}">
    <legend class="sr-only">{{ $label }}</legend>
    @foreach ($options as $key => $text)
        @php
            $key = (string) $key;
            $chosen = $key === $value;
            $count = $counts[$key] ?? null;
            $rest = $alert && (string) $alert[0] === $key && $count > 0 ? $alert[1] : 'bg-ink-100';
        @endphp
        <label class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-full px-4 py-2 text-sm font-semibold ring-1 transition select-none has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-brand-500 {{ $chosen ? $on : $off }}"
            :class="{ @js($on): tab === @js($key), @js($off): tab !== @js($key) }">
            <input type="radio" name="{{ $name }}" value="{{ $key }}" class="sr-only" x-model="tab" @checked($chosen)
                x-on:change="$dispatch('list-tab', { name: @js($name), value: $el.value })">
            {{ $text }}
            @if ($count !== null)
                <span class="rounded-full px-2 py-0.5 text-xs {{ $chosen ? 'bg-white/20' : $rest }}" :class="{ 'bg-white/20': tab === @js($key), @js($rest): tab !== @js($key) }">{{ number_format((int) $count) }}</span>
            @endif
        </label>
    @endforeach
</fieldset>
