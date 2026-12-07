<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Billing\Subscriptions;
use App\Services\Mother\MotherClient;
use App\Services\Usage\UsageMeter;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Plan & billing: the current plan and usage, the plans to buy, hour packs,
 * and the payment history. A purchase asks DS AXIS for a checkout (DS AXIS
 * prices it from its own settings) and opens /pay/{token}.
 */
class BillingController extends Controller
{
    public function __construct(private MotherClient $mother, private Subscriptions $subscriptions) {}

    public function index(Request $request, UsageMeter $usage): View
    {
        $user = $request->user();
        $this->refreshOpenPayments($user);

        return view('app.billing', [
            'user' => $user->fresh(),
            'summary' => $usage->summary($user),
            'plans' => Plans::all(),
            'hourPack' => Plans::hourPack(),
            'canBuyHours' => Plans::canBuyHours($user->planKey()),
            'methods' => Plans::payments(),
            'payments' => Payment::query()->where('user_id', $user->id)->latest()->limit(30)->get(),
            'credits' => $user->hourCredits()->where('expires_at', '>', now())->orderBy('expires_at')->get(),
            'paymentsOpen' => $this->mother->configured(),
            'highlight' => Plans::exists((string) $request->query('plan')) ? (string) $request->query('plan') : null,
        ]);
    }

    public function checkout(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Rule::in(['plan', 'hours'])],
            'plan' => ['required_if:type,plan', 'nullable', Rule::in(array_keys(Plans::purchasable()))],
            'months' => ['nullable', Rule::in([1, 12, '1', '12'])],
            'packs' => ['required_if:type,hours', 'nullable', 'integer', 'min:1', 'max:10'],
        ], [
            'plan.in' => 'That plan can\'t be bought right now.',
        ]);

        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold. Please contact support.');
        }

        if ($data['type'] === 'hours') {
            if (! Plans::canBuyHours($user->planKey())) {
                return back()->with('error', 'Hour packs are for the Pro and Business plans.');
            }
            $item = ['type' => 'hours', 'packs' => (int) $data['packs']];
        } else {
            $item = ['type' => 'plan', 'plan' => $data['plan'], 'months' => (int) ($data['months'] ?? 1)];
        }

        // One open checkout at a time per item: send them back to it instead of making another.
        $open = Payment::query()->where('user_id', $user->id)->where('status', 'pending')
            ->where('item_type', $item['type'])
            ->when($item['type'] === 'plan', fn ($q) => $q->where('plan', $item['plan'])->where('months', $item['months']))
            ->when($item['type'] === 'hours', fn ($q) => $q->where('packs', $item['packs']))
            ->where('created_at', '>', now()->subHours(48))
            ->latest()->first();
        if ($open) {
            return redirect()->route('pay.show', $open->token);
        }

        $answer = $this->mother->createCheckout($user, $item, $request->ip());
        if (! $answer['ok'] || empty($answer['data']['token'])) {
            return back()->with('error', $answer['message'] ?: 'We could not start the payment. Please try again.');
        }

        $payment = $this->subscriptions->record($user, $answer['data']);

        return redirect()->route('pay.show', $payment->token);
    }

    /** Re-reads open payments from DS AXIS (a paid one is applied here if its event hasn't arrived). */
    private function refreshOpenPayments($user): void
    {
        if (! $this->mother->configured()) {
            return;
        }

        Payment::query()->where('user_id', $user->id)->whereIn('status', Payment::OPEN)->latest()->limit(3)->get()
            ->each(function (Payment $payment) use ($user) {
                try {
                    $answer = $this->mother->checkout($payment->token);
                    if ($answer['ok'] && ($answer['data']['ref'] ?? $user->axisRef()) === $user->axisRef()) {
                        $this->subscriptions->sync($user, $answer['data']);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }
}
