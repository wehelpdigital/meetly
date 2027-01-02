@props(['title', 'crumb', 'updated', 'lead' => null, 'toc' => []])
{{-- Legal pages: a compact hero, a table of contents (desktop) and readable prose. --}}
<section class="relative isolate overflow-hidden border-b border-ink-100 bg-gradient-to-b from-lemon-50/70 to-white">
    <div class="container-page pt-8 pb-12 sm:pt-10 sm:pb-14">
        <nav aria-label="Breadcrumb">
            <ol class="flex items-center gap-1.5 text-sm text-ink-500">
                <li><a href="{{ route('home') }}" class="font-medium hover:text-ink-800">Home</a></li>
                <li aria-hidden="true"><x-lucide-chevron-right class="size-3.5 text-ink-400" /></li>
                <li><span aria-current="page" class="font-semibold text-ink-700">{{ $crumb }}</span></li>
            </ol>
        </nav>
        <h1 class="mt-8 text-4xl heading-display text-ink-900 sm:text-5xl">{{ $title }}</h1>
        @if ($lead)
            <p class="mt-4 max-w-3xl text-lg leading-8 text-ink-600">{{ $lead }}</p>
        @endif
        <p class="mt-4 text-sm text-ink-500">Last updated: {{ $updated }}</p>
    </div>
</section>
<section class="py-10 sm:py-16">
    <div class="container-page grid grid-cols-1 gap-10 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-16">
        @if ($toc)
            <nav aria-label="On this page" class="hidden lg:block">
                <div class="sticky top-28">
                    <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">On this page</p>
                    <ol class="mt-3 space-y-2 border-l border-ink-100 text-sm">
                        @foreach ($toc as $id => $label)
                            <li><a href="#{{ $id }}" class="-ml-px block border-l border-transparent pl-4 text-ink-600 hover:border-brand-500 hover:text-ink-900">{{ $label }}</a></li>
                        @endforeach
                    </ol>
                </div>
            </nav>
        @endif
        <article class="prose-meetly max-w-3xl [&_h2]:scroll-mt-28 [&>:first-child]:mt-0">
            {{ $slot }}
        </article>
    </div>
</section>
