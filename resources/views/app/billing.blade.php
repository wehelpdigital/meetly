@php
    use App\Support\Plans;
    use App\Services\Media\MediaStorage;
    $current = $summary['plan'];
    $large = $summary['largeRoom'];
    $gcashOn = (bool) ($methods['gcash']['enabled'] ?? false);
    $paypalOn = (bool) ($methods['paypal']['enabled'] ?? false);
@endphp
<x-layouts.app title="Plan & billing" heading="Plan & billing" subheading="Your plan, what you've used this month, and your payments.">
    @if (session('error'))
        <div class="mb-6 flex items-start gap-3 rounded-2xl bg-red-50 p-4 text-sm font-medium text-red-800 ring-1 ring-red-200"><x-lucide-circle-alert class="mt-0.5 size-5 shrink-0" /> {{ session('error') }}</div>
    @endif

    {{-- Current plan + usage --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-brand-600 to-brand-900 p-6 text-white shadow-glow lg:col-span-1">
            <div class="absolute -top-12 -right-12 size-44 rounded-full bg-white/10 blur-2xl"></div>
            <p class="text-xs font-bold tracking-wide text-white/70 uppercase">Current plan</p>
            <p class="mt-2 text-3xl font-extrabold">{{ $current['name'] }}</p>
            <p class="mt-1 text-white/80">{{ $current['price'] > 0 ? Plans::money($current['price']) . ' / month' : 'Free forever' }}</p>
            <ul class="mt-5 space-y-2 text-sm text-white/90">
                <li class="flex items-center gap-2"><x-lucide-users class="size-4 text-white/70" /> Up to {{ $current['maxParticipants'] }} people per meeting</li>
                <li class="flex items-center gap-2"><x-lucide-timer class="size-4 text-white/70" /> Meetings up to {{ Plans::minutesLabel($current['maxMeetingMinutes']) }}</li>
                <li class="flex items-center gap-2"><x-lucide-hard-drive class="size-4 text-white/70" /> {{ Plans::storageLabel($current['storageMb']) }} of recordings</li>
            </ul>
            @if ($user->planEndsAt())
                <div class="mt-6 rounded-2xl bg-white/10 p-3 text-sm ring-1 ring-white/15">
                    Paid until <strong>{{ $user->planEndsAt()->format('F j, Y') }}</strong>
                    <span class="text-white/70">({{ (int) max(0, now()->diffInDays($user->planEndsAt(), false)) }} days left)</span>
                </div>
            @endif
        </div>

        <x-ui.card class="lg:col-span-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-bold text-ink-900">This month's usage</h2>
                <p class="text-sm text-ink-500">{{ $summary['periodStart']->format('M j') }} – {{ $summary['periodEnd']->copy()->subDay()->format('M j, Y') }}</p>
            </div>
            <div class="mt-5 grid gap-5 sm:grid-cols-3">
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-users-round class="size-4 text-brand-600" /> Large-room hours</p>
                    @if ($large['allowance'] > 0)
                        <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ round($large['left'] / 60, 1) }} <span class="text-sm font-semibold text-ink-500">h left</span></p>
                        <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full bg-gradient-to-r from-brand-500 to-accent-500" style="width: {{ max(2, min(100, (int) round($large['used'] * 100 / max(1, $large['allowance'])))) }}%"></div></div>
                        <p class="mt-2 text-xs text-ink-500">{{ round($large['used'] / 60, 1) }} of {{ round($large['allowance'] / 60) }} h used{{ $large['creditLeft'] > 0 ? ' · includes hour packs' : '' }}</p>
                    @else
                        <p class="mt-2 text-sm text-ink-600">Rooms of 11–100 people come with Pro and Business.</p>
                    @endif
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-hard-drive class="size-4 text-brand-600" /> Storage</p>
                    <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ MediaStorage::humanBytes($summary['storage']['used']) }}</p>
                    <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full {{ $summary['storage']['percent'] > 90 ? 'bg-red-500' : 'bg-brand-500' }}" style="width: {{ max(2, $summary['storage']['percent']) }}%"></div></div>
                    <p class="mt-2 text-xs text-ink-500">of {{ Plans::storageLabel($current['storageMb']) }}</p>
                </div>
                <div class="rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                    <p class="flex items-center gap-2 text-sm font-semibold text-ink-700"><x-lucide-captions class="size-4 text-brand-600" /> AI transcripts</p>
                    <p class="mt-2 text-2xl font-extrabold text-ink-900">{{ $summary['transcription']['used'] }} <span class="text-sm font-semibold text-ink-500">min</span></p>
                    <div class="mt-2 h-2 rounded-full bg-ink-200"><div class="h-2 rounded-full bg-emerald-500" style="width: {{ max(2, $summary['transcription']['percent']) }}%"></div></div>
                    <p class="mt-2 text-xs text-ink-500">of {{ $summary['transcription']['cap'] }} min</p>
                </div>
            </div>
        </x-ui.card>
    </div>

    @if (! $paymentsOpen)
        <div class="mt-6 flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
            <x-lucide-construction class="mt-0.5 size-5 shrink-0" />
            <p>Online payments are being switched on. To upgrade today, <a href="{{ route('support.index') }}" class="font-bold underline">message us</a> and we'll set up your plan.</p>
        </div>
    @endif

    {{-- Plans --}}
    <section id="plans" class="mt-10 scroll-mt-24" x-data="{ yearly: false }">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 class="text-xl font-extrabold text-ink-900">Plans</h2>
                <p class="mt-1 text-sm text-ink-600">Pay with GCash or PayPal. No automatic charges — renew when you're ready.</p>
            </div>
            <div class="inline-flex items-center rounded-2xl bg-white p-1 shadow-soft ring-1 ring-ink-100" role="group" aria-label="Billing period">
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-semibold transition" :class="!yearly ? 'bg-ink-900 text-white' : 'text-ink-600 hover:text-ink-900'" x-on:click="yearly = false">Monthly</button>
                <button type="button" class="rounded-xl px-4 py-2 text-sm font-semibold transition" :class="yearly ? 'bg-ink-900 text-white' : 'text-ink-600 hover:text-ink-900'" x-on:click="yearly = true">Yearly <span class="ml-1 rounded-full bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700">2 months free</span></button>
            </div>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-5 md:grid-cols-2 xl:grid-cols-4">
            @foreach ($plans as $key => $plan)
                @php
                    $isCurrent = $key === $current['key'];
                    $isHighlight = $highlight === $key || (! $highlight && $key === 'starter');
                    $rank = Plans::rank($key) <=> Plans::rank($current['key']);
                @endphp
                <div @class([
                    'relative flex flex-col rounded-3xl bg-white p-6 ring-1 transition',
                    'ring-2 ring-brand-500 shadow-lift' => $isHighlight && ! $isCurrent,
                    'ring-ink-100 shadow-soft' => ! $isHighlight || $isCurrent,
                ])>
                    @if ($isCurrent)
                        <span class="absolute -top-3 left-6 rounded-full bg-ink-900 px-3 py-1 text-xs font-bold text-white">Your plan</span>
                    @elseif ($key === 'starter')
                        <span class="absolute -top-3 left-6 rounded-full bg-brand-600 px-3 py-1 text-xs font-bold text-white">Most popular</span>
                    @endif
                    <h3 class="text-lg font-bold text-ink-900">{{ $plan['name'] }}</h3>
                    <p class="mt-1 min-h-10 text-sm text-ink-600">{{ $plan['tagline'] ?? '' }}</p>
                    <div class="mt-4">
                        @if ($plan['price'] <= 0)
                            <p class="text-4xl font-extrabold text-ink-900">₱0</p>
                            <p class="text-sm text-ink-500">forever</p>
                        @else
                            <p class="text-4xl font-extrabold text-ink-900" x-text="yearly ? @js(Plans::money($plan['yearlyPrice'])) : @js(Plans::money($plan['price']))">{{ Plans::money($plan['price']) }}</p>
                            <p class="text-sm text-ink-500" x-text="yearly ? 'per year (≈ {{ Plans::money(round($plan['yearlyPrice'] / 12)) }}/mo)' : 'per month'">per month</p>
                        @endif
                    </div>
                    <ul class="mt-5 flex-1 space-y-2.5 text-sm text-ink-700">
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>Up to <strong>{{ $plan['maxParticipants'] }}</strong> people</span></li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Meetings up to {{ Plans::minutesLabel($plan['maxMeetingMinutes']) }}</li>
                        @if ($plan['largeRoomMinutes'] > 0)
                            <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> {{ intdiv($plan['largeRoomMinutes'], 60) }} large-room hours / month</li>
                        @endif
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> Live Studio, recording &amp; editor</li>
                        <li class="flex gap-2"><x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>{{ Plans::storageLabel($plan['storageMb']) }} storage · {{ $plan['transcriptionMinutes'] }} min AI transcripts</span></li>
                        <li class="flex gap-2">
                            @if ($plan['aiClips'])
                                <x-lucide-check class="mt-0.5 size-4 shrink-0 text-emerald-600" /> <span>AI highlight clips</span>
                            @else
                                <x-lucide-minus class="mt-0.5 size-4 shrink-0 text-ink-300" /> <span class="text-ink-500">Recordings show a small Meetly mark</span>
                            @endif
                        </li>
                    </ul>
                    <div class="mt-6">
                        @if ($key === 'free')
                            <button type="button" class="btn btn-light w-full" disabled>{{ $isCurrent ? 'Current plan' : 'Included' }}</button>
                        @else
                            <form method="POST" action="{{ route('billing.checkout') }}">
                                @csrf
                                <input type="hidden" name="type" value="plan">
                                <input type="hidden" name="plan" value="{{ $key }}">
                                <input type="hidden" name="months" :value="yearly ? 12 : 1" value="1">
                                <button type="submit" @class(['btn w-full', 'btn-primary' => $rank >= 0, 'btn-light' => $rank < 0]) @disabled(! $paymentsOpen || ! $plan['active'])>
                                    @if ($isCurrent) Renew @elseif ($rank > 0) Upgrade to {{ $plan['name'] }} @else Switch to {{ $plan['name'] }} @endif
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <p class="mt-4 text-xs text-ink-500">Switching plans before your paid time ends? We add the unused value of your current plan as extra days on the new one.</p>
    </section>

    {{-- Hour packs --}}
    @if ($canBuyHours)
        <section class="mt-10" x-data="{ packs: 1, price: {{ (float) $hourPack['price'] }}, hours: {{ (int) $hourPack['hours'] }} }">
            <x-ui.card>
                <div class="grid gap-6 md:grid-cols-[1fr_auto] md:items-center">
                    <div>
                        <h2 class="text-lg font-bold text-ink-900">Need more large-room hours?</h2>
                        <p class="mt-1 text-sm text-ink-600">Add {{ $hourPack['hours'] }} hours for {{ Plans::money($hourPack['price']) }}. Used after your monthly hours, valid for {{ $hourPack['validDays'] }} days.</p>
                        @if ($credits->isNotEmpty())
                            <ul class="mt-3 space-y-1 text-sm text-ink-700">
                                @foreach ($credits as $credit)
                                    <li class="flex items-center gap-2"><x-lucide-package class="size-4 text-brand-600" /> {{ round(($credit->minutes - $credit->used_minutes) / 60, 1) }} h left · expires {{ $credit->expires_at->format('M j, Y') }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('billing.checkout') }}" class="flex flex-wrap items-center gap-3">
                        @csrf
                        <input type="hidden" name="type" value="hours">
                        <label class="sr-only" for="packs">Packs</label>
                        <div class="flex items-center rounded-xl ring-1 ring-ink-200">
                            <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900" x-on:click="packs = Math.max(1, packs - 1)" aria-label="Fewer"><x-lucide-minus class="size-4" /></button>
                            <input id="packs" name="packs" type="number" min="1" max="10" x-model.number="packs" class="w-12 border-0 p-0 text-center text-sm font-bold focus:ring-0">
                            <button type="button" class="px-3 py-2.5 text-ink-600 hover:text-ink-900" x-on:click="packs = Math.min(10, packs + 1)" aria-label="More"><x-lucide-plus class="size-4" /></button>
                        </div>
                        <button type="submit" class="btn btn-primary" @disabled(! $paymentsOpen)>
                            Buy <span x-text="packs * hours"></span>&nbsp;h · ₱<span x-text="(packs * price).toLocaleString()"></span>
                        </button>
                    </form>
                </div>
            </x-ui.card>
        </section>
    @endif

    {{-- Methods + history --}}
    <section class="mt-10 grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card>
            <h2 class="text-base font-bold text-ink-900">How you can pay</h2>
            <ul class="mt-4 space-y-4 text-sm">
                <li class="flex gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#007DFE] text-xs font-extrabold text-white">G</span>
                    <div>
                        <p class="font-semibold text-ink-900">GCash {!! $gcashOn ? '' : '<span class="text-xs font-medium text-ink-500">(not open just now)</span>' !!}</p>
                        <p class="text-ink-600">Send the amount, upload the receipt screenshot and Ref No. Our AI checks it in seconds; a person checks the rest.</p>
                    </div>
                </li>
                <li class="flex gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#003087] text-xs font-extrabold text-white">P</span>
                    <div>
                        <p class="font-semibold text-ink-900">PayPal {!! $paypalOn ? '' : '<span class="text-xs font-medium text-ink-500">(not open just now)</span>' !!}</p>
                        <p class="text-ink-600">PayPal balance, or a debit/credit card. Your plan starts as soon as PayPal confirms.</p>
                    </div>
                </li>
            </ul>
        </x-ui.card>

        <x-ui.card padding="p-0" class="lg:col-span-2">
            <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Payments</h2>
            @if ($payments->isEmpty())
                <p class="px-6 pt-2 pb-6 text-sm text-ink-600">No payments yet.</p>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full min-w-[560px] text-left text-sm">
                        <thead class="border-y border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase">
                            <tr><th class="px-6 py-2.5">Date</th><th class="px-3 py-2.5">Item</th><th class="px-3 py-2.5">Amount</th><th class="px-3 py-2.5">Method</th><th class="px-3 py-2.5">Status</th><th class="px-6 py-2.5"></th></tr>
                        </thead>
                        <tbody>
                            @foreach ($payments as $payment)
                                <tr class="border-b border-ink-100 last:border-0">
                                    <td class="px-6 py-3 whitespace-nowrap text-ink-700">{{ $payment->created_at->format('M j, Y') }}</td>
                                    <td class="px-3 py-3 font-semibold text-ink-900">{{ $payment->title }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-900">{{ Plans::money($payment->amount) }}</td>
                                    <td class="px-3 py-3 text-ink-700">{{ $payment->method ? ($payment->method === 'gcash' ? 'GCash' : 'PayPal') : '—' }}</td>
                                    <td class="px-3 py-3"><x-ui.badge :color="$payment->statusColor()">{{ $payment->statusLabel() }}</x-ui.badge></td>
                                    <td class="px-6 py-3 text-right">
                                        @if ($payment->isOpen())
                                            <a href="{{ route('pay.show', $payment->token) }}" class="font-semibold text-brand-700 hover:underline">Open</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
    </section>
</x-layouts.app>
