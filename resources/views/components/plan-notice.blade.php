@props(['minutes'])
{{-- What a Free account should know before its next call: the limits that change soon (accounts from before the December
     2026 price list), and the month's minutes when they run low or out. $minutes: UsageMeter::meetingMinutes(). --}}
@php
    use App\Support\Plans;
    $changesOn = Plans::changesOn(auth()->user());
    $free = Plans::get('free');
    $starter = Plans::get('starter');
    $renews = $minutes['periodEnd']->timezone('Asia/Manila')->format('F j');
    $low = $minutes['cap'] !== null && $minutes['left'] <= 60;
    $box = 'mb-6 flex flex-col gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200 sm:flex-row sm:items-center sm:justify-between';
@endphp
@if ($changesOn)
    <div {{ $attributes->class($box) }} data-plan-change>
        <p class="flex items-start gap-3">
            <x-lucide-calendar-clock class="mt-0.5 size-5 shrink-0" />
            <span><strong>The {{ $free['name'] }} plan changes on {{ $changesOn->format('F j, Y') }}:</strong> {{ Plans::peopleLabel($free['maxParticipants']) }}, {{ Plans::monthlyLabel($free['monthlyMinutes']) }}, with the studio, recording and webinars included. Until then your meetings stay as they are. To meet with more people, get {{ $starter['name'] }}: {{ \App\Support\Currency::price($starter) }} a month, up to {{ $starter['maxParticipants'] }} people, unlimited.</span>
        </p>
        <a href="{{ route('billing.index') }}#plans" class="btn btn-primary btn-sm shrink-0"><x-lucide-rocket class="size-3.5" /> See {{ $starter['name'] }}</a>
    </div>
@elseif ($low)
    <div {{ $attributes->class($box) }} data-minutes-low>
        <p class="flex items-start gap-3">
            <x-lucide-hourglass class="mt-0.5 size-5 shrink-0" />
            <span>
                @if ($minutes['left'] === 0)
                    <strong>Your {{ number_format($minutes['cap']) }} free minutes for this month are used up.</strong> Guests can't join until {{ $renews }}, when you get new ones.
                @else
                    <strong>{{ $minutes['left'] }} of your {{ number_format($minutes['cap']) }} free minutes are left</strong> until {{ $renews }}. A meeting that is running when they end can finish.
                @endif
                {{ $starter['name'] }} has no monthly limit.
            </span>
        </p>
        <a href="{{ route('billing.index') }}#plans" class="btn btn-primary btn-sm shrink-0"><x-lucide-rocket class="size-3.5" /> Get {{ $starter['name'] }}</a>
    </div>
@endif
