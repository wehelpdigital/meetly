{{-- A list that searches and turns its pages in place (App\Support\LiveList, liveList in resources/js/app.js).
     $name: the view's @fragment that holds the list. Inside: a GET form marked data-live-form (the search, filters)
     and an element marked data-live-region around the @fragment. Tells a screen reader how many were found. --}}
@props(['name'])
<div {{ $attributes }} x-data="liveList(@js($name))" data-live-list="{{ $name }}">
    {{ $slot }}
    <p class="sr-only" aria-live="polite" x-text="status"></p>
</div>
