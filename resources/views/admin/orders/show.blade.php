@php
    use App\Support\Plans;
    use Illuminate\Support\Carbon;
    $colors = ['review' => 'amber', 'pending' => 'brand', 'paid' => 'success', 'rejected' => 'red', 'refunded' => 'gray'];
    $verdictLabels = ['pass' => 'Every check passed', 'fail' => 'Something does not match', 'unsure' => 'Could not confirm everything', 'error' => 'Could not read it', 'skipped' => 'Not checked by the AI', 'running' => 'Checking…'];
    $verdictTones = ['pass' => 'bg-brand-50 text-brand-900 ring-brand-200', 'fail' => 'bg-red-50 text-red-900 ring-red-200'];
    $when = fn ($value) => $value ? Carbon::parse($value)->format('M j, Y g:i A') : '—';
    $ai = $payment['aiVerdict'] ?? null;
    $can = $payment['can'] ?? [];
@endphp
<x-layouts.admin :title="$payment['title'] ?? 'Order'">
    <a href="{{ route('admin.orders.index') }}" class="inline-flex items-center gap-1 text-sm font-semibold text-ink-500 hover:text-ink-800"><x-lucide-arrow-left class="size-4" /> All orders</a>

    @if (! $payment)
        <x-admin.axis-notice :message="$axisMessage" class="mt-4" />
    @else
        <div class="mt-2 mb-6 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-2xl font-extrabold tracking-tight text-ink-900 sm:text-3xl">{{ $payment['title'] ?? 'Order' }}</h1>
                <p class="mt-1 text-sm text-ink-600">{{ Plans::money($payment['amount'] ?? 0, $payment['currency'] ?? 'PHP') }} · {{ \App\Models\Payment::methodName($payment['method'] ?? null) ?? 'No payment yet' }} · <span class="font-mono text-xs break-all">{{ $token }}</span></p>
            </div>
            <div class="flex items-center gap-3 self-start sm:self-auto">
                @if ($hasReceipt ?? false)
                    <a href="{{ route('billing.receipt', $token) }}" target="_blank" rel="noopener" class="btn btn-light btn-sm" data-customer-receipt><x-lucide-receipt class="size-4" /> Customer's receipt</a>
                @endif
                <x-ui.badge :color="$colors[$payment['status'] ?? ''] ?? 'gray'" class="text-sm">{{ $statuses[$payment['status'] ?? ''] ?? ucfirst((string) ($payment['status'] ?? '')) }}</x-ui.badge>
            </div>
        </div>

        <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
            <div class="min-w-0 space-y-6">
                <x-ui.card>
                    <h2 class="text-base font-bold text-ink-900">Details</h2>
                    <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-4 text-sm sm:grid-cols-3">
                        <div><dt class="text-xs text-ink-500">Customer</dt><dd class="font-semibold text-ink-900">@if ($customer)<a href="{{ route('admin.clients.show', $customer) }}" class="hover:text-brand-700">{{ $payment['name'] ?? $customer->name }}</a>@else{{ $payment['name'] ?? '—' }}@endif</dd></div>
                        <div><dt class="text-xs text-ink-500">E-mail</dt><dd class="font-semibold break-all text-ink-900">{{ $payment['email'] ?? '—' }}</dd></div>
                        <div><dt class="text-xs text-ink-500">Created</dt><dd class="font-semibold text-ink-900">{{ $when($payment['createdAt'] ?? null) }}</dd></div>
                        <div><dt class="text-xs text-ink-500">Reference</dt><dd class="font-semibold break-all text-ink-900">{{ $payment['reference'] ?? '—' }}</dd></div>
                        @if (! empty($payment['payAccount']['accountNumber']))
                            @php($to = $payment['payAccount'])
                            <div><dt class="text-xs text-ink-500">Sent to</dt><dd class="font-semibold text-ink-900">{{ ($to['method'] ?? '') === 'bank' ? ($to['bankName'] ?? 'Bank') : 'GCash' }} · {{ $to['accountNumber'] }}{{ ! empty($to['accountName']) ? ' (' . $to['accountName'] . ')' : '' }}</dd></div>
                        @endif
                        @if (($payment['method'] ?? '') === 'bank' && ! empty($payment['senderName']))
                            <div><dt class="text-xs text-ink-500">Sent by</dt><dd class="font-semibold text-ink-900">{{ $payment['senderName'] }}</dd></div>
                        @endif
                        @if (($payment['method'] ?? '') === 'gcash')
                            <div><dt class="text-xs text-ink-500">Paid from</dt><dd class="font-semibold text-ink-900">{{ $payment['senderNumber'] ?? '—' }}{{ ! empty($payment['senderName']) ? ' (' . $payment['senderName'] . ')' : '' }}</dd></div>
                        @endif
                        @if (! empty($payment['paypalPayer']))
                            <div><dt class="text-xs text-ink-500">PayPal payer</dt><dd class="font-semibold break-all text-ink-900">{{ $payment['paypalPayer'] }}</dd></div>
                        @endif
                        <div><dt class="text-xs text-ink-500">Paid</dt><dd class="font-semibold text-ink-900">{{ $when($payment['paidAt'] ?? null) }}</dd></div>
                        <div><dt class="text-xs text-ink-500">Reviewed</dt><dd class="font-semibold text-ink-900">{{ $when($payment['reviewedAt'] ?? null) }}{{ ! empty($payment['reviewedBy']) ? ' · ' . $payment['reviewedBy'] : '' }}</dd></div>
                        <div><dt class="text-xs text-ink-500">Told LemonJuice</dt><dd class="font-semibold text-ink-900">{{ ['delivered' => 'Yes', 'pending' => 'Trying again', 'failed' => 'Failed'][$payment['callbackStatus'] ?? ''] ?? '—' }}</dd></div>
                    </dl>
                    @if (! empty($payment['note']))
                        <p class="mt-4 rounded-xl bg-ink-50 p-3 text-sm text-ink-700"><span class="font-semibold">The customer reads:</span> {{ $payment['note'] }}</p>
                    @endif
                    @if (! empty($payment['adminNote']))
                        <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm whitespace-pre-line text-amber-900"><span class="font-semibold">Staff note:</span> {{ $payment['adminNote'] }}</p>
                    @endif
                </x-ui.card>

                @if (in_array($payment['method'] ?? '', ['gcash', 'bank'], true))
                    <x-ui.card>
                        <h2 class="text-base font-bold text-ink-900">{{ ($payment['method'] ?? '') === 'bank' ? 'Bank transfer receipt' : 'GCash receipt' }}</h2>
                        <div class="mt-4 grid gap-6 md:grid-cols-[minmax(0,260px)_minmax(0,1fr)]">
                            <div>
                                @if (! empty($payment['hasProof']))
                                    <a href="{{ route('admin.orders.receipt', $token) }}" target="_blank" rel="noopener" class="block">
                                        <img src="{{ route('admin.orders.receipt', $token) }}" alt="The customer's receipt" class="max-h-[28rem] w-full rounded-xl object-contain ring-1 ring-ink-200" loading="lazy">
                                    </a>
                                    <p class="mt-2 text-xs text-ink-500">Click to open it full size.</p>
                                @else
                                    <div class="grid h-48 place-items-center rounded-xl bg-ink-50 text-sm text-ink-500 ring-1 ring-ink-100"><span class="flex items-center gap-2"><x-lucide-image-off class="size-5" /> No receipt</span></div>
                                @endif
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm font-bold text-ink-900">What the AI read</h3>
                                @if (is_array($ai))
                                    <p class="mt-2 rounded-xl p-3 text-sm ring-1 {{ $verdictTones[$ai['verdict'] ?? ''] ?? 'bg-amber-50 text-amber-900 ring-amber-200' }}"><strong>{{ $verdictLabels[$ai['verdict'] ?? ''] ?? ucfirst((string) ($ai['verdict'] ?? '')) }}.</strong> {{ $ai['summary'] ?? '' }}</p>
                                    @if (! empty($ai['checks']))
                                        <ul class="mt-3 space-y-2">
                                            @foreach ($ai['checks'] as $check)
                                                @php($ok = $check['ok'] ?? null)
                                                <li class="flex items-start gap-2 text-sm">
                                                    <x-dynamic-component :component="$ok === true ? 'lucide-circle-check' : ($ok === false ? 'lucide-circle-x' : 'lucide-circle-help')" class="mt-0.5 size-4 shrink-0 {{ $ok === true ? 'text-brand-600' : ($ok === false ? 'text-red-600' : 'text-amber-600') }}" />
                                                    <span><span class="font-semibold text-ink-900">{{ $check['label'] ?? '' }}</span>@if (empty($check['hard'])) <span class="text-xs text-ink-500">(advice)</span>@endif<span class="block text-xs text-ink-500">{{ $check['detail'] ?? '' }}</span></span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    @if (! empty($ai['notes']))<p class="mt-3 text-xs text-ink-500">AI note: {{ $ai['notes'] }}</p>@endif
                                @else
                                    <p class="mt-2 text-sm text-ink-500">Not read by the AI.</p>
                                @endif
                            </div>
                        </div>
                    </x-ui.card>
                @endif

                @if (! empty($events))
                    <x-ui.card padding="p-0">
                        <h2 class="px-5 pt-5 text-base font-bold text-ink-900 sm:px-6">Sent to LemonJuice</h2>
                        <ul class="mt-3 divide-y divide-ink-100">
                            @foreach ($events as $event)
                                <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm sm:px-6">
                                    <div><p class="font-semibold text-ink-900">{{ $event['status'] ?? '' }} <span class="font-mono text-xs text-ink-500">{{ $event['type'] ?? '' }}</span></p><p class="text-xs text-ink-500">{{ $when($event['createdAt'] ?? null) }}@if (! empty($event['lastError'])) · {{ $event['lastError'] }}@endif</p></div>
                                    <x-ui.badge :color="($event['delivery'] ?? '') === 'delivered' ? 'success' : (($event['delivery'] ?? '') === 'failed' ? 'red' : 'amber')">{{ ucfirst((string) ($event['delivery'] ?? '')) }}</x-ui.badge>
                                </li>
                            @endforeach
                        </ul>
                    </x-ui.card>
                @endif
            </div>

            <div class="space-y-6">
                @if (! empty($can['approve']))
                    <x-ui.card>
                        <h2 class="text-base font-bold text-ink-900">Approve</h2>
                        <p class="mt-1 text-sm text-ink-600">The money is in: what they bought starts right away.</p>
                        <form method="POST" action="{{ route('admin.orders.approve', $token) }}" class="mt-4 space-y-3">
                            @csrf
                            <x-ui.input name="note" id="approve-note" label="Message to the customer (optional)" maxlength="1000" />
                            <div><label for="approve-admin-note" class="field-label">Staff note (optional)</label><textarea id="approve-admin-note" name="admin_note" rows="2" maxlength="5000" class="field"></textarea></div>
                            <x-ui.button type="submit" icon="circle-check">Approve payment</x-ui.button>
                        </form>
                    </x-ui.card>
                @endif
                @if (! empty($can['reject']))
                    <x-ui.card>
                        <h2 class="text-base font-bold text-ink-900">Reject</h2>
                        <form method="POST" action="{{ route('admin.orders.reject', $token) }}" class="mt-4 space-y-3">
                            @csrf
                            <div>
                                <label for="reject-note" class="field-label">Why (the customer reads this)</label>
                                <textarea id="reject-note" name="note" rows="3" maxlength="1000" required class="field" placeholder="e.g. The amount on the receipt is ₱20, not ₱200.">{{ old('note') }}</textarea>
                                @error('note')<p class="field-error">{{ $message }}</p>@enderror
                            </div>
                            <div><label for="reject-admin-note" class="field-label">Staff note (optional)</label><textarea id="reject-admin-note" name="admin_note" rows="2" maxlength="5000" class="field"></textarea></div>
                            <button type="submit" class="btn btn-danger"><x-lucide-circle-x class="size-4" /> Reject payment</button>
                        </form>
                    </x-ui.card>
                @endif
                @if (! empty($can['recheck']))
                    <x-ui.card>
                        <h2 class="text-base font-bold text-ink-900">Read the receipt again</h2>
                        <p class="mt-1 text-sm text-ink-600">Asks the AI to look at the picture once more.</p>
                        <form method="POST" action="{{ route('admin.orders.recheck', $token) }}" class="mt-4">@csrf
                            <x-ui.button type="submit" variant="light" icon="scan-eye">Read again</x-ui.button>
                        </form>
                    </x-ui.card>
                @endif
                @if (empty($can['approve']) && empty($can['reject']) && empty($can['recheck']))
                    <x-ui.card><p class="text-sm text-ink-600">Nothing to do: this order is {{ strtolower($statuses[$payment['status'] ?? ''] ?? (string) ($payment['status'] ?? '')) }}.</p></x-ui.card>
                @endif
            </div>
        </div>
    @endif
</x-layouts.admin>
