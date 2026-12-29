@props(['plans', 'compact' => false])
{{--
    The plans on sale (Plans::onSale(): Free and Starter; retired plans are
    skipped), with a monthly/yearly switch (Alpine). They differ in people,
    monthly minutes, the LemonJuice mark, storage, and what only paid plans have
    (live streaming, products on screen, pre-recorded webinars, customer analytics); the rest is
    listed on both. Guests go to sign-up with the plan pre-picked; signed-in
    users go to Billing.
--}}
@use('App\Support\Currency')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $plans = array_filter($plans, fn (array $p) => $p['key'] === 'free' || $p['active']);
    $webinar = WebinarTime::pricing();
    $everyPlan = [
        'Live Studio & recording to your computer',
        'Video editor, video converter & sound editor',
        'Videos online with a link',
        'Screen sharing, whiteboard & chat files',
        'Your brand on join pages: logo & colours',
        'Join forms, reminders, attendance export & webhooks',
        'Booking pages that create meetings',
        'Contacts saved by themselves, with tags & each person’s timeline',
    ];
    if ($webinar['enabled']) {
        $everyPlan[] = 'Webinars for up to ' . $webinar['maxPeople'] . ' people, with webinar time (' . WebinarTime::offer() . ')';
    }
    $badges = ['starter' => 'Best value'];
    $maxMonthsFree = collect($plans)->filter(fn ($p) => $p['price'] > 0 && $p['yearlyPrice'] > 0)->map(fn ($p) => (int) round(12 - $p['yearlyPrice'] / $p['price']))->max() ?? 0;
@endphp
<div x-data="{ yearly: false }" {{ $attributes }}>
    @unless ($compact)
        <div class="flex justify-center">
            <div class="inline-flex items-center rounded-2xl bg-ink-100/80 p-1 ring-1 ring-ink-200/70" role="group" aria-label="Billing period">
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-bold transition" :class="!yearly ? 'bg-white text-ink-900 shadow-soft' : 'text-ink-600 hover:text-ink-900'" :aria-pressed="(!yearly).toString()" x-on:click="yearly = false">Monthly</button>
                <button type="button" class="flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-bold transition" :class="yearly ? 'bg-white text-ink-900 shadow-soft' : 'text-ink-600 hover:text-ink-900'" :aria-pressed="yearly.toString()" x-on:click="yearly = true">
                    Yearly @if ($maxMonthsFree > 0)<span class="rounded-full bg-brand-100 px-2 py-0.5 text-[11px] font-extrabold text-brand-700">{{ $maxMonthsFree }} months free</span>@endif
                </button>
            </div>
        </div>
    @endunless

    <div @class(['grid grid-cols-1 gap-5 sm:grid-cols-2', 'mt-10' => ! $compact, 'mx-auto max-w-4xl' => count($plans) <= 2, 'xl:grid-cols-4' => count($plans) > 3, 'lg:grid-cols-3' => count($plans) === 3])>
        @foreach ($plans as $plan)
            @php
                $key = $plan['key'];
                $featured = $key === 'starter';
                $paid = $plan['price'] > 0;
                $monthsFree = $paid && $plan['yearlyPrice'] > 0 ? (int) round(12 - $plan['yearlyPrice'] / $plan['price']) : 0;
                $href = auth()->check() ? route('billing.index') : route('register', ['plan' => $key]);
                $limits = [
                    [true, '<strong>' . Plans::peopleLabel($plan['maxParticipants']) . '</strong>' . ($plan['maxParticipants'] <= 2 ? ': you and one guest' : ' in a meeting')],
                    [true, $plan['monthlyMinutes'] > 0 ? Plans::monthlyLabel($plan['monthlyMinutes']) . ', counted only while you are both in' : '<strong>' . Plans::monthlyLabel($plan['monthlyMinutes']) . '</strong>'],
                    [true, Plans::meetingLengthLabel($plan['maxMeetingMinutes']) . ' on a meeting'],
                    [true, Plans::storageLabel($plan['storageMb']) . ' storage for your library'],
                    [! $plan['watermark'], $plan['watermark'] ? 'Small LemonJuice mark on meetings, recordings & edited videos' : 'No LemonJuice mark on meetings, recordings or live streams'],
                    [$paid, $paid ? 'Go live on Facebook, YouTube, TikTok & more, with their comments on screen' : 'No live streaming to Facebook, YouTube or TikTok'],
                    [$paid, $paid ? 'Products on screen with links & comment codes' : 'No products on screen'],
                    [$paid, $paid ? 'Pre-recorded webinars that play by themselves' : 'No pre-recorded webinars'],
                    [$paid, $paid ? 'Customer analytics: who came, stayed and clicked' : 'No customer analytics'],
                ];
            @endphp
            <div @class([
                'relative flex flex-col rounded-3xl p-6 sm:p-7',
                'bg-ink-950 text-white shadow-lift ring-1 ring-brand-500/40' => $featured,
                'bg-white shadow-soft ring-1 ring-ink-100' => ! $featured,
                'opacity-60' => ! $plan['active'],
            ])>
                @if (isset($badges[$key]))
                    <span class="absolute -top-3 left-6 rounded-full px-3 py-1 text-xs font-extrabold {{ $featured ? 'bg-accent-500 text-ink-950' : 'bg-brand-100 text-brand-800 ring-1 ring-brand-200' }}">{{ $badges[$key] }}</span>
                @endif
                <h3 class="text-lg font-extrabold {{ $featured ? 'text-white' : 'text-ink-900' }}">{{ $plan['name'] }}</h3>
                <p class="mt-1 min-h-10 text-sm {{ $featured ? 'text-ink-300' : 'text-ink-500' }}">{{ $plan['tagline'] ?? '' }}</p>

                <div class="mt-5 min-h-[4.5rem]">
                    @if ($paid)
                        <div x-show="!yearly">
                            <p class="flex items-baseline gap-1"><span class="text-4xl font-extrabold tracking-tight">{{ Currency::price($plan) }}</span><span class="text-sm font-semibold {{ $featured ? 'text-ink-300' : 'text-ink-500' }}">/month</span></p>
                            <p class="mt-1 text-xs {{ $featured ? 'text-ink-400' : 'text-ink-500' }}">or {{ Currency::price($plan, 'yearlyPrice') }} a year</p>
                        </div>
                        <div x-show="yearly" x-cloak>
                            <p class="flex items-baseline gap-1"><span class="text-4xl font-extrabold tracking-tight">{{ Currency::price($plan, 'yearlyPrice') }}</span><span class="text-sm font-semibold {{ $featured ? 'text-ink-300' : 'text-ink-500' }}">/year</span></p>
                            <p class="mt-1 text-xs font-semibold {{ $featured ? 'text-brand-300' : 'text-brand-700' }}">
                                ≈ {{ Currency::money(Currency::roundUp(Currency::amount($plan, 'yearlyPrice') / 12)) }}/month @if ($monthsFree > 0)· {{ $monthsFree }} {{ $monthsFree === 1 ? 'month' : 'months' }} free @endif
                            </p>
                        </div>
                    @else
                        <p class="flex items-baseline gap-1"><span class="text-4xl font-extrabold tracking-tight">{{ Currency::money(0) }}</span><span class="text-sm font-semibold text-ink-500">forever</span></p>
                        <p class="mt-1 text-xs text-ink-500">No card needed</p>
                    @endif
                </div>

                <a href="{{ $href }}" @class([
                    'btn mt-6 w-full py-3',
                    'btn-primary' => $featured,
                    'btn-dark' => ! $featured && $paid,
                    'btn-light' => ! $paid,
                ])>
                    @auth
                        {{ $paid ? 'Choose ' . $plan['name'] : 'Manage your plan' }}
                    @else
                        {{ $paid ? 'Get ' . $plan['name'] : 'Start free' }}
                    @endauth
                </a>

                <ul class="mt-6 space-y-3 text-sm {{ $featured ? 'text-ink-200' : 'text-ink-700' }}">
                    @foreach ($limits as [$yes, $label])
                        <li class="flex gap-2.5">
                            @if ($yes)
                                <x-lucide-check class="mt-0.5 size-4 shrink-0 {{ $featured ? 'text-brand-400' : 'text-brand-600' }}" />
                            @else
                                <x-lucide-minus class="mt-0.5 size-4 shrink-0 text-ink-400" />
                            @endif
                            <span class="{{ $yes ? '' : 'text-ink-500' }}">{!! $label !!}</span>
                        </li>
                    @endforeach
                </ul>

                <p class="mt-6 border-t pt-5 text-sm font-extrabold {{ $featured ? 'border-white/10 text-white' : 'border-ink-100 text-ink-900' }}">On every plan</p>
                <ul class="mt-3 space-y-3 text-sm {{ $featured ? 'text-ink-200' : 'text-ink-700' }}">
                    @foreach ($everyPlan as $label)
                        <li class="flex gap-2.5">
                            <x-lucide-check class="mt-0.5 size-4 shrink-0 {{ $featured ? 'text-brand-400' : 'text-brand-600' }}" />
                            <span>{{ $label }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
</div>
