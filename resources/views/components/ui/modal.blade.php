@props(['name', 'title' => null, 'maxWidth' => 'max-w-lg'])
{{-- Open with: $dispatch('open-modal', '{{ $name }}'); close with $dispatch('close-modal', '{{ $name }}') or Esc.
     m-0: a modal often sits inside a space-y-* list, whose bottom margin would leave a strip of the page uncovered. --}}
<div x-data="{ open: false }" x-cloak
    x-on:open-modal.window="if ($event.detail === '{{ $name }}') open = true"
    x-on:close-modal.window="if ($event.detail === '{{ $name }}') open = false"
    x-on:keydown.escape.window="open = false"
    x-show="open" class="fixed inset-0 z-50 m-0 flex items-end justify-center p-0 sm:items-center sm:p-6" role="dialog" aria-modal="true"
    @if ($title) aria-label="{{ $title }}" @endif>
    <div x-show="open" x-transition.opacity class="absolute inset-0 bg-ink-950/60 backdrop-blur-sm" x-on:click="open = false"></div>
    <div x-show="open" x-trap.noscroll="open"
        x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-6 sm:translate-y-0 sm:scale-95" x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
        x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0 translate-y-6 sm:translate-y-0 sm:scale-95"
        class="relative max-h-[92vh] w-full {{ $maxWidth }} overflow-y-auto rounded-t-3xl bg-white p-6 shadow-lift sm:rounded-3xl">
        @if ($title)
            <div class="mb-4 flex items-start justify-between gap-4">
                <h2 class="text-lg font-bold text-ink-900">{{ $title }}</h2>
                <button type="button" class="-m-1.5 rounded-lg p-1.5 text-ink-500 hover:bg-ink-100 hover:text-ink-900" x-on:click="open = false" aria-label="Close">
                    <x-lucide-x class="size-5" />
                </button>
            </div>
        @endif
        {{ $slot }}
    </div>
</div>
