<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\StorageBoost;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Mother\MotherClient;
use App\Services\Usage\StorageBoosts;
use App\Services\Usage\UsageMeter;
use App\Support\Credits;
use App\Support\PaidFeatures;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Plan & billing: the current plan and usage, the plans to buy (Free and
 * Starter), credits for webinars of more than 10 people (balance, lots, the
 * calculator and a buy form; /billing?credits=N prefills the amount) and the
 * payment history. A purchase asks DS AXIS for a checkout (DS AXIS prices it
 * from its own settings) and opens /pay/{token}. Only accounts with a paid
 * subscription may buy credits. Storage packs are bought here with credits
 * (no payment page: the credits are already paid for).
 */
class BillingController extends Controller
{
    public function __construct(private MotherClient $mother, private Subscriptions $subscriptions) {}

    public function index(Request $request, UsageMeter $usage, StorageBoosts $boosts): View
    {
        $user = $request->user();
        $this->refreshOpenPayments($user);
        $user = $user->fresh();
        $boosts->renewDue($user);
        $pricing = Credits::pricing();
        $wanted = (int) $request->query('credits', 0);
        $current = $user->planKey();

        return view('app.billing', [
            'user' => $user,
            'summary' => $usage->summary($user),
            'plans' => array_filter(Plans::all(), fn (array $plan) => $plan['key'] === 'free' || $plan['key'] === $current || ($plan['active'] && $plan['price'] > 0)),
            'pricing' => $pricing,
            'tiers' => Credits::tierTable(),
            'creditsWanted' => $wanted > 0 ? Credits::clamp($wanted) : null,
            'creditsAmount' => Credits::clamp($wanted > 0 ? $wanted : $pricing['min']),
            'methods' => Plans::payments(),
            'payments' => Payment::query()->where('user_id', $user->id)->latest()->limit(30)->get(),
            'paymentsOpen' => $this->mother->configured(),
            'highlight' => Plans::exists((string) $request->query('plan')) ? (string) $request->query('plan') : null,
            'storagePacks' => StorageBoosts::packs(),
            'storageBoosts' => StorageBoost::query()->where('user_id', $user->id)->where('expires_at', '>', now())->orderBy('starts_at')->get(),
            'storagePaid' => PaidFeatures::allows($user, 'storageBoost'),
        ]);
    }

    /** Buys a storage pack with credits. */
    public function buyStorage(Request $request, StorageBoosts $boosts): RedirectResponse
    {
        $data = $request->validate([
            'pack' => ['required', 'string', Rule::in(array_keys(StorageBoosts::packs()))],
            'auto_renew' => ['nullable', 'boolean'],
        ], ['pack.in' => 'Pick one of the storage packs.']);

        $result = $boosts->buy($request->user(), $data['pack'], $request->boolean('auto_renew'));
        if (! $result['ok']) {
            return redirect()->to(route('billing.index').'#storage')->with('error', $result['error']);
        }
        $boost = $result['boost'];

        return redirect()->to(route('billing.index').'#storage')
            ->with('status', '+'.Plans::storageLabel($boost->mb).' added until '.$boost->expires_at->format('M j, Y').'.');
    }

    /** Turns a storage pack's auto-renew on or off. */
    public function storageRenewal(Request $request, StorageBoost $boost): RedirectResponse
    {
        abort_unless((int) $boost->user_id === (int) $request->user()->id, 404);
        $request->validate(['auto_renew' => ['required', 'boolean']]);
        $boost->update(['auto_renew' => $request->boolean('auto_renew')]);

        return redirect()->to(route('billing.index').'#storage')
            ->with('status', $boost->auto_renew ? 'This pack will renew from your credits.' : 'This pack will end on '.$boost->expires_at->format('M j, Y').'.');
    }

    public function checkout(Request $request): RedirectResponse
    {
        $user = $request->user();
        $pricing = Credits::pricing();
        $data = $request->validate([
            'type' => ['required', Rule::in(['plan', 'credits'])],
            'plan' => ['required_if:type,plan', 'nullable', Rule::in(array_keys(Plans::purchasable()))],
            'months' => ['nullable', Rule::in([1, 12, '1', '12'])],
            'credits' => ['required_if:type,credits', 'nullable', 'integer', 'min:'.$pricing['min'], 'max:'.$pricing['max']],
        ], [
            'plan.in' => 'That plan can\'t be bought right now.',
            'credits.required_if' => 'Choose how many credits you want.',
            'credits.min' => 'The smallest purchase is '.Credits::label($pricing['min']).'.',
            'credits.max' => 'You can buy up to '.Credits::label($pricing['max']).' at a time.',
        ]);

        if ($user->isSuspended()) {
            return back()->with('error', 'Your account is on hold. Please contact support.');
        }

        if ($data['type'] === 'credits') {
            if (! $pricing['enabled']) {
                return back()->with('error', 'Credits are not on sale just now. Please try again later.');
            }
            if (! $user->isPaying()) {
                return back()->with('error', 'Credits come with a paid plan. Get Starter first, then add credits.');
            }
            $item = ['type' => 'credits', 'credits' => (int) $data['credits']];
        } else {
            $item = ['type' => 'plan', 'plan' => $data['plan'], 'months' => (int) ($data['months'] ?? 1)];
        }

        // One open checkout at a time per item: send them back to it instead of making another.
        $open = Payment::query()->where('user_id', $user->id)->where('status', 'pending')
            ->where('item_type', $item['type'])
            ->when($item['type'] === 'plan', fn ($q) => $q->where('plan', $item['plan'])->where('months', $item['months']))
            ->when($item['type'] === 'credits', fn ($q) => $q->where('credits', $item['credits']))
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
