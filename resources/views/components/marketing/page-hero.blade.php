@props(['eyebrow' => null, 'title', 'lead' => null, 'crumb' => null, 'align' => 'center'])
{{-- Inner-page hero: breadcrumb, eyebrow, the page's one <h1>, lead, actions (slot). --}}
<section class="relative isolate overflow-hidden bg-gradient-to-b from-lemon-100/60 via-cream to-cream">
    <x-brand.slice class="absolute -top-28 -right-24 -z-10 size-64 -rotate-12 opacity-80 motion-safe:animate-lemon motion-safe:[animation-direction:reverse] sm:size-80" />
    <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 -top-40 -z-10 flex justify-center">
        <div class="h-[28rem] w-[56rem] rounded-full bg-gradient-to-tr from-lemon-200/70 via-lemon-100/50 to-brand-100/40 blur-3xl"></div>
    </div>
    <div aria-hidden="true" class="pointer-events-none absolute inset-0 -z-10 bg-[radial-gradient(rgb(110_91_255/0.09)_1px,transparent_1px)] [mask-image:linear-gradient(to_bottom,black,transparent_75%)] bg-[size:22px_22px]"></div>
    <div class="container-page pt-8 pb-14 sm:pt-10 sm:pb-20 lg:pb-24">
        @if ($crumb)
            <nav aria-label="Breadcrumb" class="{{ $align === 'center' ? 'flex justify-center' : '' }}">
                <ol class="flex items-center gap-1.5 text-sm text-ink-500">
                    <li><a href="{{ route('home') }}" class="font-medium hover:text-ink-800">Home</a></li>
                    <li aria-hidden="true"><x-lucide-chevron-right class="size-3.5 text-ink-400" /></li>
                    <li><span aria-current="page" class="font-semibold text-ink-700">{{ $crumb }}</span></li>
                </ol>
            </nav>
        @endif
        <div class="{{ $align === 'center' ? 'mx-auto max-w-3xl text-center' : 'max-w-3xl' }} mt-8 sm:mt-10">
            @if ($eyebrow)
                <p class="eyebrow motion-safe:animate-fade-up">{{ $eyebrow }}</p>
            @endif
            <h1 class="mt-5 text-4xl leading-[1.08] heading-display text-balance text-ink-900 motion-safe:animate-fade-up motion-safe:[animation-delay:90ms] sm:text-5xl lg:text-6xl">{!! $title !!}</h1>
            @if ($lead)
                <p class="mt-5 text-lg leading-8 text-pretty text-ink-600 motion-safe:animate-fade-up motion-safe:[animation-delay:180ms] sm:text-xl">{!! $lead !!}</p>
            @endif
            @if (! $slot->isEmpty())
                <div class="mt-8 flex flex-col gap-3 motion-safe:animate-fade-up motion-safe:[animation-delay:270ms] sm:flex-row {{ $align === 'center' ? 'sm:justify-center' : '' }}">{{ $slot }}</div>
            @endif
        </div>
        {{ $below ?? '' }}
    </div>
</section>
