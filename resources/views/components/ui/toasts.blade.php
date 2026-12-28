{{-- The toast stack: Meetly.toast(message, type) from JS (type: success | error | warning | info); session('success'|'error'|'warning'|'status') from PHP. --}}
<div x-data="toasts" x-on:toast.window="push($event.detail)"
    x-init="@if (session('success')) push({ message: @js(session('success')) }); @endif @if (session('status')) push({ message: @js(session('status')) }); @endif @if (session('error')) push({ message: @js(session('error')), type: 'error' }); @endif @if (session('warning')) push({ message: @js(session('warning')), type: 'warning' }); @endif"
    class="pointer-events-none fixed inset-x-0 bottom-20 z-[60] m-0 flex flex-col items-center gap-2 px-4 sm:bottom-6" aria-live="polite">
    <template x-for="t in items" :key="t.id">
        <div x-transition.opacity.duration.200ms
            class="pointer-events-auto flex max-w-md items-center gap-3 rounded-2xl px-4 py-3 text-sm font-semibold shadow-lift dark:ring-1 dark:ring-white/15"
            :class="{ 'bg-red-600 text-white': t.type === 'error', 'bg-amber-500 text-ink-950': t.type === 'warning', 'bg-ink-900 text-white': t.type !== 'error' && t.type !== 'warning' }"
            :role="t.type === 'error' ? 'alert' : 'status'">
            <template x-if="t.type === 'error'"><x-lucide-circle-alert class="size-5 shrink-0" /></template>
            <template x-if="t.type === 'warning'"><x-lucide-triangle-alert class="size-5 shrink-0" /></template>
            <template x-if="t.type === 'info'"><x-lucide-info class="size-5 shrink-0 text-lemon-300" /></template>
            <template x-if="!['error', 'warning', 'info'].includes(t.type)"><x-lucide-circle-check class="size-5 shrink-0 text-emerald-400" /></template>
            <span x-text="t.message"></span>
            <button type="button" class="ml-1 rounded p-0.5 opacity-90 hover:opacity-100" x-on:click="remove(t.id)" aria-label="Dismiss"><x-lucide-x class="size-4" /></button>
        </div>
    </template>
</div>
