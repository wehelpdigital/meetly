{{-- A webinar that may need more webinar time than its owner has ($room['short'] minutes, if everyone stays to the end). --}}
<p class="mt-2 flex items-start gap-2 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200" data-needs-time>
    <x-lucide-hourglass class="mt-0.5 size-4 shrink-0" />
    <span>It may need {{ \App\Support\Plans::minutesLabel($room['short']) }} more webinar time than you have. Without it, only {{ $people }} people can come in.
        @if ($time['canBuy'])<a href="{{ $time['buyUrl'] }}?packs={{ \App\Support\WebinarTime::packsFor($room['short']) }}#webinar-time" class="font-semibold underline">Buy webinar time</a>@endif
    </span>
</p>
