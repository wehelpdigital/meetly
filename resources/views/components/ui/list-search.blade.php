{{-- The search box of a list (name "q"). Inside a liveList's form (data-live-form) the list follows as one types;
     a little spinner shows while it loads. --}}
@props(['value' => '', 'placeholder' => 'Search', 'label' => 'Search'])
<div {{ $attributes->merge(['class' => 'relative']) }}>
    <x-lucide-search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-ink-400" />
    <input type="search" name="q" value="{{ $value }}" class="field pr-10 pl-10" placeholder="{{ $placeholder }}" aria-label="{{ $label }}" autocomplete="off" maxlength="{{ \App\Support\LiveList::MAX_SEARCH }}" enterkeyhint="search" data-live-search>
    <x-lucide-loader-circle class="pointer-events-none absolute top-1/2 right-3.5 size-4 -translate-y-1/2 animate-spin text-ink-400" x-show="busy" x-cloak aria-hidden="true" />
</div>
