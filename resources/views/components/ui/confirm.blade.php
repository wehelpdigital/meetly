{{-- The "are you sure?" dialog: Meetly.confirm({ title, body, ok, danger }) from JS, or a form with data-confirm="…". --}}
<div x-data="confirmDialog" x-cloak
    x-on:confirm-dialog.window="show($event.detail)"
    x-on:keydown.escape.window="open && finish(false)"
    x-show="open" class="fixed inset-0 z-[70] m-0 flex items-end justify-center p-0 sm:items-center sm:p-6"
    role="alertdialog" aria-modal="true" aria-labelledby="confirm-dialog-title" aria-describedby="confirm-dialog-body">
    <div x-show="open" x-transition.opacity class="absolute inset-0 bg-ink-950/60 backdrop-blur-sm" x-on:click="finish(false)"></div>
    <div x-show="open" x-trap.noscroll="open"
        x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-6 sm:translate-y-0 sm:scale-95" x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
        x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0 translate-y-6 sm:translate-y-0 sm:scale-95"
        class="relative w-full max-w-md rounded-t-3xl bg-white p-6 shadow-lift sm:rounded-3xl">
        <div class="flex items-start gap-4">
            <span class="grid size-11 shrink-0 place-items-center rounded-2xl" :class="danger ? 'bg-red-50 text-red-600' : 'bg-brand-50 text-brand-700'">
                <template x-if="danger"><x-lucide-triangle-alert class="size-5" /></template>
                <template x-if="!danger"><x-lucide-circle-help class="size-5" /></template>
            </span>
            <div class="min-w-0 flex-1">
                <h2 id="confirm-dialog-title" class="text-lg font-bold text-ink-900" x-text="title"></h2>
                <p id="confirm-dialog-body" class="mt-1.5 text-sm leading-6 text-ink-600" x-show="body" x-text="body"></p>
            </div>
        </div>
        <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" class="btn btn-light" x-ref="cancelButton" x-on:click="finish(false)" x-text="cancel"></button>
            <button type="button" class="btn" :class="danger ? 'btn-danger' : 'btn-primary'" x-ref="okButton" x-on:click="finish(true)" x-text="ok"></button>
        </div>
    </div>
</div>
