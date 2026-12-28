<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Jobs\SyncClientToAxis;
use App\Models\Payment;
use App\Services\Billing\Subscriptions;
use App\Services\Mother\MotherClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use RuntimeException;

/**
 * The checkout page (/pay/{token}), modelled on the Dragon Scale Games web
 * checkout. The token only finds the payment; its price and status always
 * come from DS AXIS, and DS AXIS decides when it is paid:
 *
 *   GCash   the buyer sends money to one of the numbers/QRs shown, then uploads the
 *           receipt screenshot with its Ref No. and the number that paid; DS AXIS's AI
 *           reads it (a person checks when it can't confirm everything).
 *   Bank    the same with a bank transfer (InstaPay / PESONet) into one of the bank
 *           accounts shown: the screenshot and its reference number.
 *   PayPal  DS AXIS makes the order, the buyer approves it on PayPal and comes back to
 *           /pay/{token}/paypal/return, where DS AXIS takes the money.
 *
 * Whenever this page learns a payment is paid it applies it (once), so the plan
 * starts even if DS AXIS's event is late.
 */
class PayController extends Controller
{
    public function __construct(private MotherClient $mother, private Subscriptions $subscriptions) {}

    public function show(Request $request, string $token): View|RedirectResponse
    {
        $payment = $this->own($request, $token);
        $answer = $this->mother->checkout($token);

        if ($answer['ok'] && $this->sameClient($request, $answer['data'])) {
            $payment = $this->subscriptions->sync($request->user(), $answer['data']);
            if ($payment->wasChanged('applied_at') || ($payment->applied_at && $payment->applied_at->gt(now()->subMinute()))) {
                SyncClientToAxis::dispatch($request->user()->id);
            }
        }

        return view('app.pay', [
            'payment' => $payment,
            'data' => $answer['ok'] ? $answer['data'] : (array) $payment->data,
            'problem' => $answer['ok'] ? null : $answer['message'],
            'autoReturn' => $request->boolean('return'),
            'notice' => session('payNotice') ?: ($request->query('cancelled') === 'paypal' ? 'You left PayPal without paying. Choose a way to pay when you\'re ready.' : null),
        ]);
    }

    /** The page's poll: the payment as it stands now. */
    public function status(Request $request, string $token): JsonResponse
    {
        $this->own($request, $token);

        return $this->answer($request, $this->mother->checkout($token));
    }

    /** The receipt (a screenshot) of a GCash payment or a bank transfer, its reference, and for GCash the number that paid. */
    public function gcash(Request $request, string $token): JsonResponse
    {
        $payment = $this->own($request, $token);
        if (! $payment->isOpen()) {
            return response()->json(['message' => 'This payment is already '.strtolower($payment->statusLabel()).'.'], 422);
        }

        $bank = $request->input('method') === 'bank';
        $validator = Validator::make($request->all(), [
            'method' => ['nullable', 'in:gcash,bank'],
            'accountId' => ['nullable', 'integer', 'min:1'],
            'proof' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:8192'],
            'reference' => ['required', 'string', 'min:'.($bank ? 4 : 6), 'max:64', 'regex:/^[A-Za-z0-9 .\-#:]*$/'],
            'senderNumber' => $bank
                ? ['nullable', 'string', 'max:20']
                : ['required', 'string', 'max:20', 'regex:/^\s*(\+?63|0)[\s\-]*9(?:[\s\-]*\d){9}\s*$/'],
            'senderName' => ['nullable', 'string', 'max:100'],
        ], [
            'method.in' => 'Choose GCash or a bank transfer.',
            'proof.required' => $bank ? 'Choose the screenshot of your bank transfer.' : 'Choose the screenshot of your GCash receipt.',
            'proof.mimetypes' => 'Upload the receipt as a picture (JPG, PNG or WebP).',
            'proof.max' => 'That picture is too big. A screenshot is enough.',
            'reference.required' => $bank ? 'Type the reference number of your transfer.' : 'Type the Ref No. from your receipt.',
            'reference.min' => $bank ? 'Type the whole reference number of your transfer.' : 'Type the whole Ref No. from your receipt.',
            'reference.regex' => 'The reference number is letters and digits.',
            'senderNumber.required' => 'Type the GCash number you sent the money from.',
            'senderNumber.regex' => 'The number you sent from looks like 09XX XXX XXXX.',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        return $this->answer($request, $this->mother->uploadGcash(
            $token,
            $request->file('proof'),
            trim((string) $request->input('reference')),
            $bank ? null : preg_replace('/[\s\-]/', '', (string) $request->input('senderNumber')),
            $request->input('senderName'),
            $request->ip(),
            $bank ? 'bank' : 'gcash',
            $request->filled('accountId') ? (int) $request->input('accountId') : null,
        ));
    }

    /** PayPal: DS AXIS makes the order; the page sends the buyer to PayPal to approve it. */
    public function paypal(Request $request, string $token): JsonResponse
    {
        $this->own($request, $token);

        $answer = $this->mother->startPaypal($token, route('pay.paypal.return', $token), route('pay.show', $token).'?cancelled=paypal', $request->ip());
        if (! $answer['ok']) {
            return $this->answer($request, $answer);
        }

        $url = (string) ($answer['approveUrl'] ?? '');
        if (! preg_match('#^https://(www\.)?(sandbox\.)?paypal\.com/#i', $url)) {
            report(new RuntimeException('DS AXIS gave a PayPal link that is not PayPal\'s: '.$url));

            return response()->json(['message' => 'PayPal could not start the payment just now. Please try again, or pay with GCash.'], 502);
        }

        return response()->json(['data' => $answer['data'], 'approveUrl' => $url]);
    }

    /** Back from PayPal (?token=<PayPal order id>): DS AXIS takes the money, then the page shows how it went. */
    public function paypalReturn(Request $request, string $token): RedirectResponse
    {
        $this->own($request, $token);

        $orderId = (string) $request->query('token', '');
        if (! preg_match('/^[A-Z0-9]{5,40}$/', $orderId)) {
            return redirect()->route('pay.show', $token);
        }

        $answer = $this->mother->capturePaypal($token, $orderId);
        if (! $answer['ok']) {
            return redirect()->route('pay.show', $token)->with('payNotice', $answer['message']);
        }
        if ($this->sameClient($request, $answer['data'])) {
            $this->subscriptions->sync($request->user(), $answer['data']);
        }

        return redirect()->to(route('pay.show', $token).(($answer['data']['status'] ?? '') === 'paid' ? '?return=1' : ''));
    }

    public function cancel(Request $request, string $token): RedirectResponse
    {
        $payment = $this->own($request, $token);
        if ($payment->status === 'pending') {
            $answer = $this->mother->cancelCheckout($token);
            if ($answer['ok'] && $this->sameClient($request, $answer['data'])) {
                $this->subscriptions->sync($request->user(), $answer['data']);
            } elseif (! $answer['ok']) {
                return back()->with('error', $answer['message']);
            }
        }

        return redirect()->route('billing.index')->with('success', 'That payment was cancelled.');
    }

    private function own(Request $request, string $token): Payment
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{20,64}$/', $token), 404);

        return Payment::query()->where('token', $token)->where('user_id', $request->user()->id)->firstOrFail();
    }

    /** DS AXIS's payment is this signed-in person's. */
    private function sameClient(Request $request, ?array $data): bool
    {
        return is_array($data) && ! empty($data['token']) && (($data['ref'] ?? null) === null || $data['ref'] === $request->user()->axisRef());
    }

    private function answer(Request $request, array $answer): JsonResponse
    {
        if (! $answer['ok']) {
            return response()->json(['message' => $answer['message']], $answer['status'] >= 400 ? $answer['status'] : 502);
        }

        $applied = false;
        if ($this->sameClient($request, $answer['data'])) {
            $payment = $this->subscriptions->sync($request->user(), $answer['data']);
            $applied = (bool) $payment->applied_at;
            if ($applied && $payment->applied_at->gt(now()->subMinute())) {
                SyncClientToAxis::dispatch($request->user()->id);
            }
        }

        return response()->json(['data' => $answer['data'], 'applied' => $applied]);
    }
}
