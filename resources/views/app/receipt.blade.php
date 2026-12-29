{{-- A paid payment's receipt (ReceiptController@show), to print or save as PDF: $payment, $buyer, $number, $details, $method, $seller, $supportEmail. --}}
@php
    use App\Support\Plans;
    $paidAt = ($payment->paid_at ?? $payment->updated_at)->timezone('Asia/Manila');
@endphp
<!DOCTYPE html>
<html lang="en-PH" @class(['dark' => \App\Support\Theme::isDark()]) data-theme="{{ \App\Support\Theme::choice() }}">
<head>
    @include('partials.head')
    <title>Receipt {{ $number }} · LemonJuice.io</title>
    <meta name="robots" content="noindex, nofollow">
    <style>
        @media print {
            @page { size: A4; margin: 14mm; }
            body { background: #fff !important; }
            .no-print { display: none !important; }
            .sheet { box-shadow: none !important; border: 0 !important; margin: 0 !important; max-width: none !important; }
        }
    </style>
</head>
<body class="min-h-screen bg-ink-50 py-8 print:py-0">
    <div class="no-print mx-auto mb-4 flex max-w-3xl flex-wrap items-center justify-between gap-3 px-4">
        <a href="{{ route('billing.index') }}" class="btn btn-ghost btn-sm"><x-lucide-arrow-left class="size-4" /> Back to billing</a>
        <button type="button" class="btn btn-primary btn-sm" onclick="window.print()" data-print><x-lucide-printer class="size-4" /> Print or save as PDF</button>
    </div>

    <main class="sheet mx-auto max-w-3xl rounded-3xl bg-white p-8 shadow-soft ring-1 ring-ink-100 sm:p-12" data-receipt="{{ $number }}">
        <header class="flex flex-wrap items-start justify-between gap-6 border-b border-ink-100 pb-6">
            <div>
                <x-brand.logo />
                <p class="mt-3 text-sm text-ink-600">{{ $seller['name'] ?? 'LemonJuice' }}<br>{{ $seller['address'] ?? '' }}</p>
                @if (! empty($seller['tin']))<p class="text-sm text-ink-600">TIN {{ $seller['tin'] }}</p>@endif
                <p class="text-sm text-ink-600">{{ $supportEmail }}</p>
            </div>
            <div class="text-right">
                <h1 class="text-2xl font-extrabold tracking-tight text-ink-900">Payment receipt</h1>
                <p class="mt-1 font-mono text-sm font-semibold text-ink-700">{{ $number }}</p>
                <p class="mt-3 inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1 text-xs font-bold text-brand-700 ring-1 ring-brand-200"><x-lucide-circle-check class="size-3.5" /> Paid</p>
            </div>
        </header>

        <section class="grid gap-6 py-6 sm:grid-cols-2">
            <div>
                <h2 class="text-xs font-bold tracking-wide text-ink-500 uppercase">Billed to</h2>
                <p class="mt-1 font-semibold text-ink-900">{{ $buyer?->name ?? '—' }}</p>
                <p class="text-sm text-ink-600">{{ $buyer?->email }}</p>
                @if ($buyer?->phone)<p class="text-sm text-ink-600">{{ $buyer->phone }}</p>@endif
            </div>
            <div class="sm:text-right">
                <h2 class="text-xs font-bold tracking-wide text-ink-500 uppercase">Paid on</h2>
                <p class="mt-1 font-semibold text-ink-900">{{ $paidAt->format('F j, Y') }}</p>
                <p class="text-sm text-ink-600">{{ $paidAt->format('g:i A') }} (Philippine time)</p>
            </div>
        </section>

        <table class="w-full text-left text-sm">
            <thead class="border-y border-ink-100 bg-ink-50 text-xs font-bold tracking-wide text-ink-500 uppercase print:bg-white">
                <tr><th class="px-4 py-2.5">What you bought</th><th class="px-4 py-2.5 text-right">Amount</th></tr>
            </thead>
            <tbody>
                <tr class="border-b border-ink-100">
                    <td class="px-4 py-4">
                        <p class="font-semibold text-ink-900">{{ $payment->title }}</p>
                        @if ($details)<p class="text-ink-600">{{ $details }}</p>@endif
                    </td>
                    <td class="px-4 py-4 text-right font-semibold whitespace-nowrap text-ink-900">{{ Plans::money($payment->amount, $payment->currency) }}</td>
                </tr>
            </tbody>
            <tfoot>
                <tr>
                    <td class="px-4 pt-4 text-right font-bold text-ink-900">Total paid ({{ $payment->currency ?: 'PHP' }})</td>
                    <td class="px-4 pt-4 text-right text-xl font-extrabold whitespace-nowrap text-ink-900">{{ Plans::money($payment->amount, $payment->currency) }}</td>
                </tr>
            </tfoot>
        </table>

        <dl class="mt-8 grid gap-x-6 gap-y-2 rounded-2xl bg-ink-50 p-5 text-sm sm:grid-cols-[max-content_minmax(0,1fr)] print:bg-white print:ring-1 print:ring-ink-200">
            <dt class="text-ink-500">Paid with</dt><dd class="font-semibold text-ink-900">{{ $method }}</dd>
            @if ($payment->reference)
                <dt class="text-ink-500">{{ ['gcash' => 'GCash Ref No.', 'bank' => 'Transfer reference'][$payment->method] ?? 'Reference' }}</dt><dd class="font-mono font-semibold break-all text-ink-900">{{ $payment->reference }}</dd>
            @endif
            <dt class="text-ink-500">Payment ID</dt><dd class="font-mono break-all text-ink-700">{{ $payment->token }}</dd>
        </dl>

        <footer class="mt-8 border-t border-ink-100 pt-5 text-xs leading-5 text-ink-500">
            @if (! empty($seller['note']))<p>{{ $seller['note'] }}</p>@endif
            <p>Questions about this payment? Write to {{ $supportEmail }} and mention {{ $number }}.</p>
        </footer>
    </main>
</body>
</html>
