<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\User;
use App\Services\Ai\AiCredits;
use App\Services\Billing\Subscriptions;
use App\Services\Mother\MotherClient;
use App\Services\Usage\StorageBoosts;
use App\Services\Usage\UsageMeter;
use App\Services\Usage\WebinarMinutes;
use App\Support\AiCreditPack;
use App\Support\Currency;
use App\Support\Plans;
use App\Support\TeamPack;
use App\Support\WebinarTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Plan & billing: the current plan and usage, the plans to buy (Free and
 * Starter), webinar time (balance, lots, and packs to buy; ?packs=N prefills
 * how many), storage packs and the payment history. A purchase asks DS AXIS
 * for a checkout (DS AXIS prices it from its own settings) and opens
 * /pay/{token}. Webinar time and storage are for every plan; AI credits
 * (?ai=N prefills how many packs) for paid plans. Outside the Philippines the
 * checkout is in US dollars, paid with PayPal (Currency). Team accounts (type team, 1 or 12 months) are sold
 * from the Team page and shown here.
 */
class BillingController extends Controller
{
    public function __construct(private MotherClient $mother, private Subscriptions $subscriptions) {}

    public function index(Request $request, UsageMeter $usage, AiCredits $credits): View
    {
        $user = $request->user();
        $this->refreshOpenPayments($user);
        $user = $user->fresh();
        $pricing = WebinarTime::pricing();
        $aiPack = AiCreditPack::pricing();
        $current = $user->planKey();

        return view('app.billing', [
            'user' => $user,
            'summary' => $usage->summary($user),
            'plans' => array_filter(Plans::all(), fn (array $plan) => $plan['key'] === 'free' || $plan['key'] === $current || ($plan['active'] && $plan['price'] > 0 && Currency::amount($plan) > 0)),
            'pricing' => $pricing,
            'packs' => min($pricing['maxPacks'], max(1, (int) $request->query('packs', 1))),
            'canBuyTime' => WebinarMinutes::canBuy($user),
            'methods' => Plans::payments(),
            'payments' => Payment::query()->where('user_id', $user->id)->latest()->limit(30)->get(),
            'paymentsOpen' => $this->mother->configured(),
            'highlight' => Plans::exists((string) $request->query('plan')) ? (string) $request->query('plan') : null,
            'storagePacks' => StorageBoosts::packs(),
            'storageBoosts' => StorageBoosts::running($user),
            'aiPack' => $aiPack,
            'aiPacks' => min($aiPack['maxPacks'], max(1, (int) $request->query('ai', 1))),
            'aiCredits' => $credits->summary($user),
            'aiLots' => $credits->lots($user),
            'canBuyAi' => $credits->canBuy($user),
            'teamPack' => TeamPack::pricing(),
        ]);
    }

    public function checkout(Request $request, AiCredits $credits): RedirectResponse
    {
        $user = $request->user();
        $maxPacks = WebinarTime::pricing()['maxPacks'];
        $maxAiPacks = AiCreditPack::pricing()['maxPacks'];
        $data = $request->validate([
            'type' => ['required', Rule::in(['plan', 'hours', 'ai', 'team', 'storage'])],
            'plan' => ['required_if:type,plan', 'nullable', Rule::in(array_keys(Plans::purchasable()))],
            'months' => ['nullable', Rule::in([1, 12, '1', '12'])],
            'packs' => ['required_if:type,hours', 'nullable', 'integer', 'min:1', 'max:'.$maxPacks],
            'aiPacks' => ['required_if:type,ai', 'nullable', 'integer', 'min:1', 'max:'.$maxAiPacks],
            'pack' => ['required_if:type,storage', 'nullable', Rule::in(array_keys(StorageBoosts::packs()))],
            'teamMonths' => ['required_if:type,team', 'nullable', Rule::in([1, 12, '1', '12'])],
        ], [
            'plan.in' => 'That plan can\'t be bought right now.',
            'packs.*' => 'Choose 1 to '.$maxPacks.' packs of webinar time.',
            'aiPacks.*' => 'Choose 1 to '.$maxAiPacks.' packs of AI credits.',
            'pack.*' => 'Pick one of the storage packs.',
            'teamMonths.*' => 'Team accounts are bought for 1 or 12 months.',
        ]);

        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold. Please contact support.');
        }
        if ($data['type'] === 'hours' && ! WebinarMinutes::canBuy($user)) {
            return back()->with('error', 'Webinar time is not on sale just now. Please try again later.');
        }
        if ($data['type'] === 'ai' && ! $credits->canBuy($user)) {
            return back()->with('error', $user->currentPlan()['aiClips'] ? 'AI credits are not on sale just now. Please try again later.' : 'AI credits are for paid plans. Upgrade first.');
        }
        if ($data['type'] === 'team' && ! TeamPack::pricing()['enabled']) {
            return back()->with('error', 'Team accounts are not on sale just now. Please try again later.');
        }
        $item = match ($data['type']) {
            'hours' => ['type' => 'hours', 'packs' => (int) $data['packs']],
            'team' => ['type' => 'team', 'months' => (int) $data['teamMonths']],
            'ai' => ['type' => 'ai', 'packs' => (int) $data['aiPacks']],
            'storage' => ['type' => 'storage', 'pack' => $data['pack']],
            default => ['type' => 'plan', 'plan' => $data['plan'], 'months' => (int) ($data['months'] ?? 1)],
        };
        $currency = Currency::code($request);
        if ($currency === Currency::DOLLARS) {
            $item['currency'] = $currency;
        }

        // One open checkout at a time per item and currency: send them back to it instead of making another.
        $open = Payment::query()->where('user_id', $user->id)->where('status', 'pending')
            ->where('item_type', $item['type'])
            ->where(fn ($q) => $currency === Currency::DOLLARS
                ? $q->where('currency', Currency::DOLLARS)
                : $q->where('currency', '!=', Currency::DOLLARS)->orWhereNull('currency'))
            ->when($item['type'] === 'plan', fn ($q) => $q->where('plan', $item['plan'])->where('months', $item['months']))
            ->when($item['type'] === 'team', fn ($q) => $q->where('months', $item['months']))
            ->when(in_array($item['type'], ['hours', 'ai'], true), fn ($q) => $q->where('packs', $item['packs']))
            ->when($item['type'] === 'storage', fn ($q) => $q->where('storage_pack', $item['pack']))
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
    private function refreshOpenPayments(User $user): void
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
