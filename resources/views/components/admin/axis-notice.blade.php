@props(['message' => null])
{{-- Shown where a page needs DS AXIS and it did not answer: the rest of the page still works. --}}
<div {{ $attributes->merge(['class' => 'flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200']) }} role="status">
    <x-lucide-triangle-alert class="mt-0.5 size-5 shrink-0" />
    <p><strong>DS AXIS didn't answer.</strong> {{ $message ?: 'Please try again in a moment.' }}</p>
</div>
