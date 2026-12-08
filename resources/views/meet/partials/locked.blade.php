{{-- A paid feature on a Free account: what it does and the way to unlock it. --}}
<x-ui.card class="text-center">
    <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-accent-50 text-accent-600"><x-lucide-lock class="size-7" /></div>
    <p class="mt-3 font-bold text-ink-900">{{ $what }}</p>
    <p class="mx-auto mt-1 max-w-md text-sm text-ink-600">This comes with the {{ \App\Support\PaidFeatures::planName() }} plan, together with your brand on join pages, booking pages, webhooks and more storage.</p>
    <a href="{{ route('billing.index') }}#plans" class="btn btn-primary mt-4"><x-lucide-rocket class="size-4" /> Upgrade to {{ \App\Support\PaidFeatures::planName() }}</a>
</x-ui.card>
