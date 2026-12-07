@props(['items', 'title' => 'Questions, answered', 'eyebrow' => 'FAQ', 'lead' => null])
{{-- FAQ accordion (native <details>: works without JS). The matching FAQPage JSON-LD is built in the controller. --}}
@php
    $faqLead = $lead ?? 'Still curious? <a href="' . e(route('contact')) . '" class="font-semibold text-brand-700 hover:underline">Send us a message</a> and a real person will answer.';
@endphp
<section {{ $attributes->merge(['class' => 'py-20 sm:py-28']) }} aria-labelledby="faq-title">
    <div class="container-page grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] lg:gap-16">
        <div>
            <x-marketing.section-heading :eyebrow="$eyebrow" :title="$title" align="left" id="faq-title" :lead="$faqLead" />
        </div>
        <div class="divide-y divide-ink-100 rounded-3xl bg-white px-5 shadow-soft ring-1 ring-ink-100 sm:px-8">
            @foreach ($items as $i => $faq)
                <details class="group py-5 [&_summary::-webkit-details-marker]:hidden" @if ($i === 0) open @endif>
                    <summary class="flex cursor-pointer list-none items-start justify-between gap-6 rounded-lg text-left">
                        <h3 class="text-base font-bold text-ink-900 sm:text-lg">{{ $faq['q'] }}</h3>
                        <span class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-full bg-ink-50 text-ink-600 ring-1 ring-ink-100 transition group-open:rotate-45 group-open:bg-brand-600 group-open:text-white group-open:ring-brand-600">
                            <x-lucide-plus class="size-4" />
                        </span>
                    </summary>
                    <p class="mt-3 pr-10 text-[0.95rem] leading-7 text-ink-600">{{ $faq['a'] }}</p>
                </details>
            @endforeach
        </div>
    </div>
</section>
