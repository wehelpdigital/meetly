<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Support\AiCreditPack;
use App\Support\Plans;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A paid payment's receipt (/billing/receipts/{token}): a page made to print, or to save as a PDF from the
 * browser's print window (no PDF package). Only the person who paid can open it, and admins.
 * Unpaid, cancelled and rejected payments have none (404).
 */
class ReceiptController extends Controller
{
    public function show(Request $request, string $token): View
    {
        $payment = Payment::query()->with('user')->where('token', $token)->where('status', 'paid')->first();
        abort_unless($payment && ($payment->user_id === $request->user()->id || $request->user()->isAdmin()), 404);

        return view('app.receipt', [
            'payment' => $payment,
            'buyer' => $payment->user,
            'number' => self::number($payment),
            'details' => self::details($payment),
            'method' => Payment::methodName($payment->method) ?? 'Set up by LemonJuice',
            'seller' => (array) config('meetly.seller'),
            'supportEmail' => (string) config('meetly.support_email'),
        ]);
    }

    /** "MTL-R-2026-000123": the year it was paid and Meetly's number for the payment. */
    public static function number(Payment $payment): string
    {
        return 'MTL-R-'.($payment->paid_at ?? $payment->created_at)->format('Y').'-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT);
    }

    /** What the payment bought, in a line (the title is the item's name). */
    public static function details(Payment $payment): ?string
    {
        return match ($payment->item_type) {
            'plan' => $payment->plan && Plans::exists((string) $payment->plan)
                ? Plans::get((string) $payment->plan)['name'].' plan, '.max(1, (int) $payment->months).' '.((int) $payment->months === 12 ? 'months (1 year)' : ((int) $payment->months === 1 ? 'month' : 'months'))
                : null,
            'hours' => ($payment->hours ?: null) ? $payment->hours.' hours of webinar time' : null,
            'ai' => $payment->credits ? AiCreditPack::creditsLabel((int) $payment->credits) : null,
            'team' => 'Team accounts, '.max(1, (int) $payment->months).' '.((int) $payment->months === 12 ? 'months (1 year)' : ((int) $payment->months === 1 ? 'month' : 'months')),
            'storage' => $payment->storage_mb ? Plans::storageLabel((int) $payment->storage_mb).' of extra storage' : null,
            default => null,
        };
    }
}
