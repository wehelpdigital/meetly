@php
    use App\Support\Plans;
    use App\Support\WebinarTime;
    $state = [
        'status' => $data['status'] ?? $payment->status,
        'data' => $data,
        'applied' => (bool) $payment->applied_at,
        'autoReturn' => $autoReturn,
        'statusUrl' => route('pay.status', $payment->token),
        'uploadUrl' => route('pay.gcash', $payment->token),
        'paypalUrl' => route('pay.paypal', $payment->token),
        'dashboardUrl' => route('dashboard'),
    ];
    // Every account DS AXIS offers (Settings > Payments there), GCash and bank; an older
    // answer has only the main GCash account ("gcash").
    $gcash = $data['gcash'] ?? null;
    $list = fn (string $kind) => array_values(array_filter((array) ($data['accounts'][$kind] ?? []), 'is_array'));
    $accounts = ['gcash' => $list('gcash'), 'bank' => $list('bank')];
    if ($accounts['gcash'] === [] && is_array($gcash) && ! isset($data['accounts'])) {
        $accounts['gcash'] = [$gcash + ['id' => null]];
    }
    $gcashOn = $accounts['gcash'] !== [];
    $bankOn = $accounts['bank'] !== [];
    $gcashOnly = (bool) ($data['gcashOnly'] ?? false);
    $paypalOn = (bool) ($data['paypalEnabled'] ?? false) && ! $gcashOnly;
    $amount = (float) ($data['amount'] ?? $payment->amount);
    // A payment in US dollars (a buyer outside the Philippines) is paid with PayPal only: no GCash, no bank.
    $currency = strtoupper((string) ($data['currency'] ?? $payment->currency ?? 'PHP'));
    $dollars = $currency === 'USD';
    if ($dollars) {
        [$gcashOn, $bankOn] = [false, false];
    }
    $title = $data['title'] ?? $payment->title;
    $shown = fn (array $a) => (string) ($a['accountNumberShown'] ?? $a['accountNumber'] ?? '');
    $state['method'] = $gcashOn ? 'gcash' : ($bankOn ? 'bank' : ($paypalOn ? 'paypal' : null));
    $state['picked'] = ['gcash' => $accounts['gcash'][0]['id'] ?? null, 'bank' => $accounts['bank'][0]['id'] ?? null];
@endphp
<x-layouts.app title="Checkout" heading="Checkout" subheading="{{ $title }}">
    <x-slot:actions>
        <x-ui.button variant="light" size="sm" icon="arrow-left" :href="route('billing.index')">Plan &amp; billing</x-ui.button>
    </x-slot:actions>

    <div x-data="payPage(@js($state))" x-cloak class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_360px] lg:items-start">
        <div class="order-2 space-y-6 lg:order-1">
            @if ($problem)
                <div class="flex items-start gap-3 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200">
                    <x-lucide-wifi-off class="mt-0.5 size-5 shrink-0" />
                    <p>{{ $problem }} The page will keep trying.</p>
                </div>
            @endif
            @if ($notice)
                <div class="flex items-start gap-3 rounded-2xl bg-brand-50 p-4 text-sm text-brand-900 ring-1 ring-brand-100">
                    <x-lucide-info class="mt-0.5 size-5 shrink-0" />
                    <p>{{ $notice }}</p>
                </div>
            @endif

            {{-- Paid --}}
            <template x-if="status === 'paid'">
                <x-ui.card class="text-center">
                    <div class="mx-auto grid size-16 place-items-center rounded-full bg-brand-100 text-brand-600"><x-lucide-party-popper class="size-8" /></div>
                    <h2 class="mt-4 text-2xl font-extrabold text-ink-900">Payment received — thank you!</h2>
                    <p class="mx-auto mt-2 max-w-md text-ink-600" x-text="applied ? 'It\'s all set on your account. Enjoy LemonJuice!' : 'We\'re adding it to your account now. This takes a few seconds.'"></p>
                    <p class="mx-auto mt-2 max-w-md text-sm text-ink-600" x-show="Number(data.refundedAmount) > 0" x-cloak>Part of this payment was refunded, so the same share of what it bought was taken off your account.</p>
                    <div class="mt-6 flex flex-wrap justify-center gap-3">
                        <x-ui.button :href="route('dashboard')" icon="layout-dashboard">Go to dashboard</x-ui.button>
                        <x-ui.button variant="light" :href="route('billing.index')">See my plan</x-ui.button>
                    </div>
                </x-ui.card>
            </template>

            {{-- PayPal took it but holds it for now (DS AXIS asks PayPal again every few minutes): nobody checks anything --}}
            <template x-if="status === 'review' && data.method === 'paypal'">
                <x-ui.card data-paypal-held>
                    <div class="flex items-start gap-4">
                        <div class="grid size-12 shrink-0 place-items-center rounded-2xl bg-amber-100 text-amber-600"><x-lucide-hourglass class="size-6" /></div>
                        <div>
                            <h2 class="text-lg font-bold text-ink-900">PayPal is still confirming your payment</h2>
                            <p class="mt-1 text-sm text-ink-600">PayPal took your payment and is holding it for a moment before it reaches us. We ask PayPal again every few minutes, and your account is updated by itself as soon as PayPal releases it. Nobody needs to check anything, and you can leave this page.</p>
                            <p class="mt-3 flex items-center gap-2 text-xs font-semibold text-ink-500"><span class="live-dot"></span> Checking for updates…</p>
                        </div>
                    </div>
                </x-ui.card>
            </template>

            {{-- Being checked: a GCash receipt --}}
            <template x-if="status === 'review' && data.method !== 'paypal' && !resend">
                <x-ui.card>
                    <div class="flex items-start gap-4">
                        <div class="grid size-12 shrink-0 place-items-center rounded-2xl bg-amber-100 text-amber-600"><x-lucide-scan-search class="size-6" /></div>
                        <div>
                            <h2 class="text-lg font-bold text-ink-900">We're checking your payment</h2>
                            <p class="mt-1 text-sm text-ink-600">We have your receipt. Most are confirmed within minutes; if our AI can't read everything, a person checks it (usually within a few hours, 8am–10pm). You can leave this page — we'll update your account as soon as it's confirmed.</p>
                            <p class="mt-3 flex items-center gap-2 text-xs font-semibold text-ink-500"><span class="live-dot"></span> Checking for updates…</p>
                            <button type="button" class="mt-4 text-sm font-semibold text-brand-700 hover:underline" x-on:click="resend = true; method = data.method === 'bank' ? 'bank' : 'gcash'">Uploaded the wrong picture? Send it again</button>
                        </div>
                    </div>
                </x-ui.card>
            </template>

            {{-- Refunded --}}
            <template x-if="status === 'refunded'">
                <x-ui.card>
                    <div class="flex items-start gap-4">
                        <div class="grid size-12 shrink-0 place-items-center rounded-2xl bg-ink-100 text-ink-700"><x-lucide-undo-2 class="size-6" /></div>
                        <div>
                            <h2 class="text-lg font-bold text-ink-900">This payment was refunded</h2>
                            <p class="mt-1 text-sm text-ink-600" x-show="data.note" x-text="data.note"></p>
                            <p class="mt-1 text-sm text-ink-600">The money goes back the way you paid, and what it bought was taken off your account. Questions? <a href="{{ route('support.index') }}" class="font-semibold text-brand-700 hover:underline">Message support</a>.</p>
                        </div>
                    </div>
                </x-ui.card>
            </template>

            {{-- Closed: rejected / cancelled / expired --}}
            <template x-if="['rejected', 'cancelled', 'expired'].includes(status)">
                <x-ui.card>
                    <div class="flex items-start gap-4">
                        <div class="grid size-12 shrink-0 place-items-center rounded-2xl bg-red-100 text-red-600"><x-lucide-circle-x class="size-6" /></div>
                        <div>
                            <h2 class="text-lg font-bold text-ink-900" x-text="status === 'rejected' ? 'We couldn\'t accept this payment' : (status === 'expired' ? 'This checkout has expired' : 'This checkout was cancelled')"></h2>
                            <p class="mt-1 text-sm text-ink-600" x-show="data.note" x-text="data.note"></p>
                            <p class="mt-1 text-sm text-ink-600">If you already sent money, <a href="{{ route('support.index') }}" class="font-semibold text-brand-700 hover:underline">message support</a> with your Ref No. and we'll sort it out.</p>
                            <div class="mt-4"><x-ui.button :href="route('billing.index').'#'.$payment->billingSection()" size="sm">Start a new checkout</x-ui.button></div>
                        </div>
                    </div>
                </x-ui.card>
            </template>

            {{-- Choose how to pay --}}
            <template x-if="status === 'pending' || (status === 'review' && resend)">
                <div class="space-y-6">
                    <x-ui.card>
                        <h2 class="text-base font-bold text-ink-900">How would you like to pay?</h2>
                        @if ($dollars)
                            <p class="mt-1 text-sm text-ink-600">You're paying in US dollars, with PayPal.</p>
                        @endif
                        <div @class(['mt-4 grid gap-3', 'sm:grid-cols-3' => $bankOn, 'sm:grid-cols-2' => ! $bankOn && ! $dollars]) role="radiogroup" aria-label="Payment method">
                            @unless ($dollars)
                            <button type="button" role="radio" :aria-checked="method === 'gcash'" @disabled(! $gcashOn)
                                class="flex items-center gap-3 rounded-2xl p-4 text-left ring-1 transition disabled:cursor-not-allowed disabled:opacity-50"
                                :class="method === 'gcash' ? 'bg-brand-50 ring-2 ring-brand-500' : 'bg-white ring-ink-200 hover:ring-ink-300'"
                                x-on:click="method = 'gcash'">
                                <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-[#007DFE] text-sm font-extrabold text-white" aria-hidden="true">G</span>
                                <span><span class="block font-bold text-ink-900">GCash</span><span class="block text-xs text-ink-500">{{ $gcashOn ? 'Send, then upload the receipt' : 'Not available right now' }}</span></span>
                            </button>
                            @endunless
                            @if ($bankOn)
                                <button type="button" role="radio" :aria-checked="method === 'bank'"
                                    class="flex items-center gap-3 rounded-2xl p-4 text-left ring-1 transition"
                                    :class="method === 'bank' ? 'bg-brand-50 ring-2 ring-brand-500' : 'bg-white ring-ink-200 hover:ring-ink-300'"
                                    x-on:click="method = 'bank'" data-pay-bank>
                                    <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-600 text-white" aria-hidden="true"><x-lucide-landmark class="size-5" /></span>
                                    <span><span class="block font-bold text-ink-900">Bank transfer</span><span class="block text-xs text-ink-500">InstaPay or PESONet, then upload the receipt</span></span>
                                </button>
                            @endif
                            <button type="button" role="radio" :aria-checked="method === 'paypal'" @disabled(! $paypalOn)
                                class="flex items-center gap-3 rounded-2xl p-4 text-left ring-1 transition disabled:cursor-not-allowed disabled:opacity-50"
                                :class="method === 'paypal' ? 'bg-brand-50 ring-2 ring-brand-500' : 'bg-white ring-ink-200 hover:ring-ink-300'"
                                x-on:click="method = 'paypal'">
                                <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-[#003087] text-sm font-extrabold text-white">P</span>
                                <span><span class="block font-bold text-ink-900">PayPal or card</span><span class="block text-xs text-ink-500">{{ $paypalOn ? 'Pay on PayPal, come straight back' : ($gcashOnly ? ($bankOn ? 'Not for this pack: pay with GCash or a bank transfer' : 'Not for this pack: pay with GCash') : 'Not available right now') }}</span></span>
                            </button>
                        </div>
                        @if (! $gcashOn && ! $bankOn && ! $paypalOn)
                            <p class="mt-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Online payment isn't open at the moment. Please <a class="font-semibold underline" href="{{ route('support.index') }}">contact support</a> and we'll help you upgrade.</p>
                        @endif
                    </x-ui.card>

                    @if ($gcashOn || $bankOn)
                        <div x-show="method === 'gcash' || method === 'bank'" class="space-y-6" data-pay-transfer>
                            <x-ui.card>
                                <ol class="space-y-6">
                                    <li class="flex gap-4">
                                        <span class="grid size-8 shrink-0 place-items-center rounded-full bg-ink-900 text-sm font-bold text-white">1</span>
                                        <div class="min-w-0 flex-1">
                                            <h3 class="font-bold text-ink-900">Send exactly <span class="text-brand-700">{{ Plans::money($amount, $currency) }}</span> <span x-text="method === 'bank' ? 'by bank transfer' : 'with GCash'">with GCash</span></h3>
                                            @foreach (['gcash', 'bank'] as $kind)
                                                @if (count($accounts[$kind]) > 1)
                                                    <div x-show="method === '{{ $kind }}'" class="mt-3">
                                                        <p class="text-xs font-semibold text-ink-500">{{ $kind === 'bank' ? 'Choose the bank account you\'ll send to' : 'Choose the GCash account you\'ll send to' }}</p>
                                                        <div class="mt-2 grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label="{{ $kind === 'bank' ? 'Bank account' : 'GCash account' }}">
                                                            @foreach ($accounts[$kind] as $a)
                                                                <button type="button" role="radio" :aria-checked="picked.{{ $kind }} === @js($a['id'] ?? null)" x-on:click="picked.{{ $kind }} = @js($a['id'] ?? null)"
                                                                    class="rounded-2xl p-3 text-left ring-1 transition"
                                                                    :class="picked.{{ $kind }} === @js($a['id'] ?? null) ? 'bg-brand-50 ring-2 ring-brand-500' : 'bg-white ring-ink-200 hover:ring-ink-300'">
                                                                    <span class="block font-semibold text-ink-900">{{ $kind === 'bank' ? ($a['bankName'] ?? 'Bank') : 'GCash' }}</span>
                                                                    <span class="block font-mono text-xs text-ink-700">{{ $shown($a) }}</span>
                                                                    <span class="block truncate text-xs text-ink-500">{{ $a['accountName'] ?? '' }}</span>
                                                                </button>
                                                            @endforeach
                                                        </div>
                                                    </div>
                                                @endif
                                            @endforeach
                                            @foreach (['gcash', 'bank'] as $kind)
                                                @foreach ($accounts[$kind] as $a)
                                                    @php $digits = preg_replace('/\s+/', '', $shown($a)); @endphp
                                                    <div x-show="method === '{{ $kind }}' && picked.{{ $kind }} === @js($a['id'] ?? null)" data-pay-account="{{ $kind }}-{{ $a['id'] ?? 'main' }}">
                                                        <div class="mt-3 grid gap-4 sm:grid-cols-[1fr_auto] sm:items-center">
                                                            <div class="space-y-2 rounded-2xl bg-ink-50 p-4 ring-1 ring-ink-100">
                                                                @if ($kind === 'bank')
                                                                    <div><p class="text-xs text-ink-500">Bank</p><p class="font-semibold text-ink-900">{{ $a['bankName'] ?? '' }}{{ ! empty($a['branch']) ? ' · ' . $a['branch'] : '' }}</p></div>
                                                                @endif
                                                                <div class="flex items-center justify-between gap-3">
                                                                    <div><p class="text-xs text-ink-500">{{ $kind === 'bank' ? 'Account number' : 'GCash number' }}</p><p class="font-mono text-lg font-bold tracking-wide text-ink-900">{{ $shown($a) }}</p></div>
                                                                    <button type="button" class="btn btn-light btn-sm" x-on:click="Meetly.copy(@js($digits), 'Number copied')"><x-lucide-copy class="size-4" /> Copy</button>
                                                                </div>
                                                                <div><p class="text-xs text-ink-500">Account name</p><p class="font-semibold text-ink-900">{{ $a['accountName'] ?? '' }}</p></div>
                                                                <div class="flex items-center justify-between gap-3">
                                                                    <div><p class="text-xs text-ink-500">Amount</p><p class="font-semibold text-ink-900">{{ Plans::money($amount, $currency) }}</p></div>
                                                                    <button type="button" class="btn btn-light btn-sm" x-on:click="Meetly.copy(@js(number_format($amount, 2, '.', '')), 'Amount copied')"><x-lucide-copy class="size-4" /> Copy</button>
                                                                </div>
                                                            </div>
                                                            @if (! empty($a['qrUrl']))
                                                                <figure class="mx-auto text-center">
                                                                    <img src="{{ $a['qrUrl'] }}" alt="{{ $kind === 'bank' ? 'QR code for ' . ($a['bankName'] ?? 'the bank account') : 'GCash QR code for ' . ($a['accountName'] ?? 'LemonJuice') }}" class="size-40 rounded-2xl bg-white object-contain p-2 ring-1 ring-ink-200" loading="lazy">
                                                                    <figcaption class="mt-1 text-xs text-ink-500">{{ $kind === 'bank' ? 'Or scan with your bank app (QR Ph)' : 'Or scan with GCash' }}</figcaption>
                                                                </figure>
                                                            @endif
                                                        </div>
                                                        @if (! empty($a['note']))
                                                            <p class="mt-3 text-sm text-ink-600">{{ $a['note'] }}</p>
                                                        @endif
                                                    </div>
                                                @endforeach
                                            @endforeach
                                        </div>
                                    </li>
                                    <li class="flex gap-4">
                                        <span class="grid size-8 shrink-0 place-items-center rounded-full bg-ink-900 text-sm font-bold text-white">2</span>
                                        <div>
                                            <h3 class="font-bold text-ink-900" x-text="method === 'bank' ? 'Take a screenshot of the transfer' : 'Take a screenshot of the receipt'">Take a screenshot of the receipt</h3>
                                            <p class="mt-1 text-sm text-ink-600" x-show="method !== 'bank'">The one GCash shows after sending — with the amount, date and <strong>Ref No.</strong> visible.</p>
                                            <p class="mt-1 text-sm text-ink-600" x-show="method === 'bank'">The confirmation your bank app shows after sending — with the amount, date, the account you sent to and the <strong>reference number</strong> visible.</p>
                                        </div>
                                    </li>
                                    <li class="flex gap-4">
                                        <span class="grid size-8 shrink-0 place-items-center rounded-full bg-ink-900 text-sm font-bold text-white">3</span>
                                        <div class="min-w-0 flex-1">
                                            <h3 class="font-bold text-ink-900">Upload it here</h3>
                                            <form class="mt-4 space-y-4" x-on:submit.prevent="upload($el)">
                                                <input type="hidden" name="method" :value="method">
                                                <input type="hidden" name="accountId" :value="picked[method] ?? ''">
                                                <label class="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed p-6 text-center transition"
                                                    :class="dragging ? 'border-brand-500 bg-brand-50' : 'border-ink-200 hover:border-brand-400 hover:bg-ink-50'"
                                                    x-on:dragover.prevent="dragging = true" x-on:dragleave.prevent="dragging = false" x-on:drop.prevent="dragging = false; pick($event.dataTransfer.files[0])">
                                                    <input type="file" name="proof" accept="image/jpeg,image/png,image/webp" class="sr-only" x-ref="proof" x-on:change="pick($event.target.files[0])">
                                                    <template x-if="preview"><img :src="preview" alt="Your receipt" class="max-h-64 rounded-xl ring-1 ring-ink-200"></template>
                                                    <template x-if="!preview">
                                                        <div class="flex flex-col items-center gap-2">
                                                            <x-lucide-image-up class="size-8 text-brand-500" />
                                                            <p class="text-sm font-semibold text-ink-900">Tap to choose the screenshot</p>
                                                            <p class="text-xs text-ink-500">JPG, PNG or WebP · up to 8 MB</p>
                                                        </div>
                                                    </template>
                                                    <p x-show="preview" class="text-xs font-semibold text-brand-700">Tap to change</p>
                                                </label>
                                                <div class="grid gap-4 sm:grid-cols-2">
                                                    <div>
                                                        <label for="reference" class="field-label" x-text="method === 'bank' ? 'Reference number' : 'Ref No.'">Ref No.</label>
                                                        <input id="reference" name="reference" class="field font-mono" autocomplete="off" :placeholder="method === 'bank' ? 'As your bank app shows it' : 'e.g. 1234 567 890123'" placeholder="e.g. 1234 567 890123" required :minlength="method === 'bank' ? 4 : 6" maxlength="64">
                                                    </div>
                                                    <div x-show="method !== 'bank'">
                                                        <label for="senderNumber" class="field-label">GCash number you sent from</label>
                                                        <input id="senderNumber" name="senderNumber" class="field" inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" required maxlength="20" value="{{ auth()->user()->phone }}" :disabled="method === 'bank'">
                                                    </div>
                                                </div>
                                                <div>
                                                    <label for="senderName" class="field-label"><span x-text="method === 'bank' ? 'Name on the account you sent from' : 'Name on that GCash account'">Name on that GCash account</span> <span class="font-normal text-ink-500">(optional)</span></label>
                                                    <input id="senderName" name="senderName" class="field" autocomplete="name" maxlength="100" :placeholder="method === 'bank' ? 'As your bank shows it' : 'As shown in GCash, e.g. JU** D.'" placeholder="As shown in GCash, e.g. JU** D.">
                                                </div>
                                                <p x-show="error" x-text="error" class="rounded-xl bg-red-50 p-3 text-sm font-medium text-red-700" role="alert"></p>
                                                <button type="submit" class="btn btn-primary btn-lg w-full sm:w-auto" :disabled="busy">
                                                    <x-lucide-loader-circle class="size-5 animate-spin" x-show="busy" />
                                                    <span x-text="busy ? 'Sending…' : 'Send receipt'">Send receipt</span>
                                                </button>
                                                <p class="text-xs text-ink-500">Our AI reads the receipt and confirms most payments right away. Pictures are only used to check this payment.</p>
                                            </form>
                                        </div>
                                    </li>
                                </ol>
                            </x-ui.card>
                        </div>
                    @endif

                    @if ($paypalOn)
                        <div x-show="method === 'paypal'">
                            <x-ui.card>
                                <h3 class="font-bold text-ink-900">Pay with PayPal</h3>
                                <p class="mt-1 text-sm text-ink-600">You'll go to PayPal to pay {{ Plans::money($amount, $currency) }} with your PayPal balance or a card, then come straight back here. {{ ['hours' => 'Your webinar time is added', 'ai' => 'Your AI credits are added', 'team' => 'Your team accounts start', 'storage' => 'Your storage is added'][$payment->item_type] ?? 'Your plan starts' }} the moment PayPal confirms.</p>
                                <p x-show="error" x-text="error" class="mt-4 rounded-xl bg-red-50 p-3 text-sm font-medium text-red-700" role="alert"></p>
                                <button type="button" class="mt-5 inline-flex w-full items-center justify-center gap-2 rounded-2xl bg-[#FFC439] px-6 py-3.5 text-base font-bold text-[#003087] shadow-soft transition hover:brightness-95 disabled:opacity-60 sm:w-auto" x-on:click="paypal()" :disabled="busy">
                                    <x-lucide-loader-circle class="size-5 animate-spin" x-show="busy" />
                                    <span x-text="busy ? 'Opening PayPal…' : 'Continue to PayPal'"></span>
                                </button>
                            </x-ui.card>
                        </div>
                    @endif
                </div>
            </template>
        </div>

        {{-- Order summary --}}
        <aside class="order-1 lg:sticky lg:top-24 lg:order-2">
            <x-ui.card>
                <p class="text-xs font-bold tracking-wide text-ink-500 uppercase">Order summary</p>
                <p class="mt-2 text-lg font-bold text-ink-900">{{ $title }}</p>
                @if ($payment->item_type === 'plan' && $payment->plan && Plans::exists($payment->plan))
                    @php $plan = Plans::get($payment->plan); @endphp
                    <ul class="mt-3 space-y-1.5 text-sm text-ink-600">
                        <li class="flex gap-2"><x-lucide-users class="mt-0.5 size-4 text-brand-600" /> {{ Plans::peopleLabel($plan['maxParticipants']) }} in a meeting, {{ lcfirst(Plans::monthlyLabel($plan['monthlyMinutes'])) }}</li>
                        <li class="flex gap-2"><x-lucide-calendar class="mt-0.5 size-4 text-brand-600" /> {{ $payment->months == 12 ? '12 months' : '1 month' }} of {{ $plan['name'] }}</li>
                    </ul>
                @elseif ($payment->item_type === 'hours')
                    <ul class="mt-3 space-y-1.5 text-sm text-ink-600">
                        <li class="flex gap-2"><x-lucide-hourglass class="mt-0.5 size-4 text-brand-600" /> {{ Plans::minutesLabel($payment->hours * 60) }} of webinars with up to {{ WebinarTime::pricing()['maxPeople'] }} people</li>
                        <li class="flex gap-2"><x-lucide-calendar class="mt-0.5 size-4 text-brand-600" /> Use it within {{ WebinarTime::validityLabel() }}, in one webinar or many</li>
                    </ul>
                @elseif ($payment->item_type === 'ai')
                    <ul class="mt-3 space-y-1.5 text-sm text-ink-600">
                        <li class="flex gap-2"><x-lucide-sparkles class="mt-0.5 size-4 text-brand-600" /> {{ \App\Support\AiCreditPack::creditsLabel((int) $payment->credits) }} for AI clips and captions</li>
                        <li class="flex gap-2"><x-lucide-calendar class="mt-0.5 size-4 text-brand-600" /> Use them within {{ \App\Support\AiCreditPack::validityLabel() }}, after your plan’s own each month</li>
                    </ul>
                @elseif ($payment->item_type === 'team')
                    <ul class="mt-3 space-y-1.5 text-sm text-ink-600">
                        <li class="flex gap-2"><x-lucide-users-round class="mt-0.5 size-4 text-brand-600" /> Up to {{ \App\Support\TeamPack::seatsLabel() }} working in your account, each with what you allow</li>
                        <li class="flex gap-2"><x-lucide-calendar class="mt-0.5 size-4 text-brand-600" /> {{ (int) $payment->months === 12 ? '12 months' : '1 month' }}, added to any time you have left</li>
                    </ul>
                @elseif ($payment->item_type === 'storage')
                    <p class="mt-3 flex gap-2 text-sm text-ink-600"><x-lucide-hard-drive class="mt-0.5 size-4 text-brand-600" /> {{ Plans::storageLabel((int) $payment->storage_mb) }} more for your library, as soon as it is paid</p>
                @elseif ($payment->item_type === 'credits')
                    <p class="mt-3 flex gap-2 text-sm text-ink-600"><x-lucide-hourglass class="mt-0.5 size-4 text-brand-600" /> {{ $payment->credits }} credits, given as {{ Plans::minutesLabel($payment->credits * WebinarTime::MINUTES_PER_OLD_CREDIT) }} of webinar time</p>
                @endif
                <div class="mt-5 flex items-end justify-between border-t border-ink-100 pt-4">
                    <span class="text-sm font-semibold text-ink-600">Total</span>
                    <span class="text-3xl font-extrabold text-ink-900">{{ Plans::money($amount, $currency) }}</span>
                </div>
                <div class="mt-4 flex items-center justify-between text-sm">
                    <span class="text-ink-500">Status</span>
                    <span class="badge" :class="badge" x-text="label"></span>
                </div>
                @if (! empty($data['expiresAt']))
                    <p class="mt-2 text-xs text-ink-500" x-show="status === 'pending'">Checkout open until {{ \Illuminate\Support\Carbon::parse($data['expiresAt'])->timezone(config('app.timezone'))->format('M j, g:i A') }}</p>
                @endif
                <p class="mt-4 text-xs text-ink-500">Ref {{ \Illuminate\Support\Str::limit($payment->token, 12, '') }}</p>
                @if ($payment->status === 'pending')
                    <form method="POST" action="{{ route('pay.cancel', $payment->token) }}" class="mt-4 border-t border-ink-100 pt-4" x-show="status === 'pending'" data-confirm="Cancel this checkout?" data-confirm-body="Nothing is charged. You can start a new checkout any time." data-confirm-ok="Cancel checkout" data-confirm-cancel="Keep it">
                        @csrf
                        <button type="submit" class="text-sm font-semibold text-ink-500 hover:text-red-600">Cancel this checkout</button>
                    </form>
                @endif
            </x-ui.card>
            <div class="mt-4 flex items-center gap-2 px-2 text-xs text-ink-500"><x-lucide-shield-check class="size-4 text-brand-600" /> No automatic charges. You only pay what you see here.</div>
        </aside>
    </div>

    <x-slot:scripts>
        <script>
            window.payPage = (initial) => ({
                status: initial.status,
                data: initial.data || {},
                applied: initial.applied,
                method: initial.method,
                picked: initial.picked || { gcash: null, bank: null },
                busy: false,
                error: '',
                preview: null,
                file: null,
                dragging: false,
                resend: false,
                timer: null,
                labels: { pending: 'Waiting for payment', review: 'Being checked', paid: 'Paid', rejected: 'Not accepted', cancelled: 'Cancelled', expired: 'Expired' },
                colors: { pending: 'bg-lemon-100 text-ink-800 ring-lemon-300', review: 'bg-amber-50 text-amber-700 ring-amber-200', paid: 'bg-brand-50 text-brand-700 ring-brand-200', rejected: 'bg-red-50 text-red-700 ring-red-200' },
                get label() { return this.status === 'review' && this.data.method === 'paypal' ? 'Waiting for PayPal' : (this.labels[this.status] || this.status); },
                get badge() { return this.colors[this.status] || 'bg-ink-100 text-ink-600 ring-ink-200'; },
                init() {
                    this.schedule();
                    if (this.status === 'paid' && initial.autoReturn) {
                        setTimeout(() => { if (this.applied) window.location.href = initial.dashboardUrl; }, 6000);
                    }
                    document.addEventListener('visibilitychange', () => { if (!document.hidden) this.poll(); });
                },
                schedule() {
                    clearTimeout(this.timer);
                    if (['rejected', 'cancelled', 'expired', 'refunded'].includes(this.status) || (this.status === 'paid' && this.applied)) return;
                    const wait = this.status === 'review' || (this.status === 'paid' && !this.applied) ? 5000 : 15000;
                    this.timer = setTimeout(() => this.poll(), wait);
                },
                async poll() {
                    try {
                        const res = await fetch(initial.statusUrl, { headers: { Accept: 'application/json' } });
                        if (res.ok) { this.take(await res.json()); }
                    } catch (e) { /* offline: try again later */ }
                    this.schedule();
                },
                take(json) {
                    if (!json || !json.data) return;
                    const before = this.status;
                    this.data = json.data;
                    this.status = json.data.status;
                    this.applied = !!json.applied;
                    if (before !== 'paid' && this.status === 'paid') { Meetly.toast('Payment confirmed!'); }
                    if (this.status !== 'review') { this.resend = false; }
                },
                pick(file) {
                    this.error = '';
                    if (!file) return;
                    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) { this.error = 'Upload the receipt as a picture (JPG, PNG or WebP).'; return; }
                    if (file.size > 8 * 1024 * 1024) { this.error = 'That picture is too big. A screenshot is enough.'; return; }
                    this.file = file;
                    if (this.preview) URL.revokeObjectURL(this.preview);
                    this.preview = URL.createObjectURL(file);
                },
                async upload(form) {
                    this.error = '';
                    if (!this.file) { this.error = this.method === 'bank' ? 'Choose the screenshot of your bank transfer.' : 'Choose the screenshot of your GCash receipt.'; return; }
                    const body = new FormData(form);
                    body.set('proof', this.file);
                    this.busy = true;
                    try {
                        const res = await fetch(initial.uploadUrl, {
                            method: 'POST',
                            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                            body,
                        });
                        const json = await res.json().catch(() => ({}));
                        if (!res.ok) { this.error = json.message || 'We couldn\'t send that. Please try again.'; return; }
                        this.take(json);
                        this.resend = false;
                        if (this.status !== 'paid') Meetly.toast('Receipt sent — we\'re checking it');
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                    } catch (e) {
                        this.error = 'No connection. Check your internet and try again.';
                    } finally {
                        this.busy = false;
                        this.schedule();
                    }
                },
                async paypal() {
                    this.error = '';
                    this.busy = true;
                    try {
                        const json = await Meetly.api('POST', initial.paypalUrl);
                        if (json.approveUrl) { window.location.href = json.approveUrl; return; }
                        this.error = 'PayPal could not start the payment just now.';
                    } catch (e) {
                        this.error = e.message || 'PayPal could not start the payment just now.';
                    }
                    this.busy = false;
                },
            });
        </script>
    </x-slot:scripts>
</x-layouts.app>
