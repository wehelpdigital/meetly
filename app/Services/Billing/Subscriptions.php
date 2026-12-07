<?php

namespace App\Services\Billing;

use App\Models\HourCredit;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Plans;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Plans and hours given to accounts. Everything here is idempotent: DS AXIS
 * may deliver the same event twice, and the payment page may see "paid"
 * before the event arrives — a payment is applied once (payments.applied_at).
 *
 *   plan bought, same plan still running   ends_at moves on by the months bought
 *   plan bought, different plan            starts now; unused days of the old paid plan
 *                                          are credited pro-rata as extra days
 *   hours bought                           an hour credit (expires after validDays)
 */
class Subscriptions
{
    /** Saves DS AXIS's view of a payment into Meetly's copy (creating it when needed). */
    public function record(User $user, array $data): Payment
    {
        $item = (array) ($data['item'] ?? []);
        $type = ($item['type'] ?? 'plan') === 'hours' ? 'hours' : 'plan';

        $payment = Payment::firstOrNew(['token' => (string) $data['token']]);
        $payment->fill([
            'user_id' => $payment->user_id ?: $user->id,
            'item_type' => $type,
            'plan' => $type === 'plan' ? ($item['plan'] ?? null) : null,
            'months' => $type === 'plan' ? (int) ($item['months'] ?? 1) : null,
            'packs' => $type === 'hours' ? (int) ($item['packs'] ?? 1) : null,
            'hours' => $type === 'hours' ? (int) ($item['hours'] ?? 0) : null,
            'title' => (string) ($data['title'] ?? 'Meetly'),
            'amount' => (float) ($data['amount'] ?? 0),
            'currency' => (string) ($data['currency'] ?? 'PHP'),
            'status' => (string) ($data['status'] ?? 'pending'),
            'method' => $data['method'] ?? null,
            'reference' => $data['reference'] ?? null,
            'note' => $data['note'] ?? null,
            'data' => $data,
            'paid_at' => ! empty($data['paidAt']) ? CarbonImmutable::parse($data['paidAt']) : $payment->paid_at,
        ]);
        $payment->save();

        return $payment;
    }

    /** Records the payment and, when DS AXIS says it is paid, gives what was bought (once). */
    public function sync(User $user, array $data): Payment
    {
        $payment = $this->record($user, $data);

        if ($payment->status === 'paid' && ! $payment->applied_at) {
            $this->apply($payment);
        }

        return $payment->fresh();
    }

    public function apply(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->applied_at || $locked->status !== 'paid') {
                return;
            }
            $user = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
            if (! $user) {
                return;
            }

            if ($locked->item_type === 'hours') {
                $pack = Plans::hourPack();
                $hours = $locked->hours ?: (int) $pack['hours'] * max(1, (int) $locked->packs);
                HourCredit::firstOrCreate(['payment_token' => $locked->token], [
                    'user_id' => $user->id,
                    'minutes' => $hours * 60,
                    'expires_at' => now()->addDays((int) ($pack['validDays'] ?? 90)),
                    'source' => 'payment',
                    'note' => $locked->title,
                ]);
            } else {
                $this->extendPlan($user, (string) $locked->plan, max(1, (int) $locked->months), 'payment', $locked->token, $locked->title);
            }

            $locked->forceFill(['applied_at' => now()])->save();
        });
    }

    /** A plan bought for $months: extends the same plan, or switches with a pro-rata credit. */
    public function extendPlan(User $user, string $plan, int $months, string $source, ?string $token = null, ?string $note = null): void
    {
        if (! Plans::exists($plan) || $plan === 'free') {
            return;
        }

        $now = CarbonImmutable::now();
        $currentKey = $user->planKey();
        $currentEnd = $user->plan_ends_at ? CarbonImmutable::instance($user->plan_ends_at) : null;

        if ($currentKey === $plan && $currentEnd && $currentEnd->isFuture()) {
            $startsAt = $currentEnd;
            $endsAt = $currentEnd->addMonthsNoOverflow($months);
            $anchor = $user->plan_started_at ?? $now;
        } else {
            $extraDays = 0;
            if ($currentKey !== 'free' && $currentEnd && $currentEnd->isFuture()) {
                $oldDaily = Plans::get($currentKey)['price'] / 30;
                $newDaily = max(1, Plans::get($plan)['price'] / 30);
                $remainingDays = $now->diffInSeconds($currentEnd) / 86400;
                $extraDays = (int) floor(($remainingDays * $oldDaily) / $newDaily);
            }
            $startsAt = $now;
            $endsAt = $now->addMonthsNoOverflow($months)->addDays($extraDays);
            $anchor = $now;
        }

        $user->forceFill([
            'plan' => $plan,
            'plan_started_at' => $anchor,
            'plan_ends_at' => $endsAt,
        ])->save();

        Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'source' => $source,
            'payment_token' => $token,
            'note' => $note,
        ]);
    }

    /** DS AXIS set a plan by hand (client.plan): free + null ends a paid plan now. */
    public function setPlan(User $user, string $plan, ?string $endsAt, ?string $reason): void
    {
        if (! Plans::exists($plan)) {
            return;
        }

        if ($plan === 'free') {
            $user->forceFill(['plan' => 'free', 'plan_ends_at' => null, 'plan_started_at' => null])->save();
        } else {
            $ends = $endsAt ? CarbonImmutable::parse($endsAt) : CarbonImmutable::now()->addMonthNoOverflow();
            $user->forceFill([
                'plan' => $plan,
                'plan_started_at' => $user->planKey() === $plan && $user->plan_started_at ? $user->plan_started_at : now(),
                'plan_ends_at' => $ends,
            ])->save();
        }

        Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'starts_at' => now(),
            'ends_at' => $plan === 'free' ? null : $user->plan_ends_at,
            'source' => 'admin',
            'note' => $reason ? mb_substr($reason, 0, 250) : 'Set by Meetly support',
        ]);
    }

    public function setStatus(User $user, string $status, ?string $reason): void
    {
        if (! in_array($status, ['active', 'suspended'], true)) {
            return;
        }
        $user->forceFill(['status' => $status, 'status_reason' => $reason ? mb_substr($reason, 0, 250) : null])->save();
    }

    public function grantHours(User $user, int $hours, int $validDays, ?string $reason): void
    {
        if ($hours <= 0) {
            return;
        }
        HourCredit::create([
            'user_id' => $user->id,
            'minutes' => $hours * 60,
            'expires_at' => now()->addDays(max(1, $validDays)),
            'source' => 'admin',
            'note' => $reason ? mb_substr($reason, 0, 250) : 'Granted by Meetly support',
        ]);
    }
}
