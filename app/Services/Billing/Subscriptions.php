<?php

namespace App\Services\Billing;

use App\Models\HourCredit;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Meet\MeetSessions;
use App\Services\Usage\UsageMeter;
use App\Support\Credits;
use App\Support\Plans;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Plans and credits given to accounts. Everything here is idempotent: DS AXIS
 * may deliver the same event twice, and the payment page may see "paid"
 * before the event arrives — a payment is applied once (payments.applied_at).
 *
 *   plan bought, same plan still running   ends_at moves on by the months bought
 *   plan bought, different plan            starts now; unused days of the old paid plan
 *                                          are credited pro-rata as extra days
 *   credits bought                         one lot of credits × 60 minutes in hour_credits
 *                                          (expires after the pricing's validDays)
 *   hours bought (retired hour packs)      a lot of hours × 60 minutes (expires after validDays)
 */
class Subscriptions
{
    /** Saves DS AXIS's view of a payment into Meetly's copy (creating it when needed). */
    public function record(User $user, array $data): Payment
    {
        $item = (array) ($data['item'] ?? []);
        $type = in_array($item['type'] ?? 'plan', ['hours', 'credits'], true) ? (string) $item['type'] : 'plan';

        $payment = Payment::firstOrNew(['token' => (string) $data['token']]);
        $payment->fill([
            'user_id' => $payment->user_id ?: $user->id,
            'item_type' => $type,
            'plan' => $type === 'plan' ? ($item['plan'] ?? null) : null,
            'months' => $type === 'plan' ? (int) ($item['months'] ?? 1) : null,
            'packs' => $type === 'hours' ? (int) ($item['packs'] ?? 1) : null,
            'hours' => $type === 'hours' ? (int) ($item['hours'] ?? 0) : null,
            'credits' => $type === 'credits' ? max(0, (int) ($item['credits'] ?? 0)) : null,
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

            if ($locked->item_type === 'credits') {
                $validDays = (int) ($locked->data['item']['validDays'] ?? Credits::pricing()['validDays']);
                if ((int) $locked->credits > 0) {
                    HourCredit::firstOrCreate(['payment_token' => $locked->token], [
                        'user_id' => $user->id,
                        'minutes' => Credits::toMinutes((int) $locked->credits),
                        'expires_at' => now()->addDays(max(1, $validDays)),
                        'source' => 'payment',
                        'note' => mb_substr($locked->title, 0, 250),
                    ]);
                }
            } elseif ($locked->item_type === 'hours') {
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
            MeetSessions::forgetCredits($user);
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

    /** Retired hour packs granted by hand (client.hours): 1 hour = 1 credit. */
    public function grantHours(User $user, int $hours, int $validDays, ?string $reason): void
    {
        if ($hours > 0) {
            $this->grantCredits($user, $hours, $validDays, $reason);
        }
    }

    /**
     * Credits added or taken away by support (client.credits). A positive amount is a new lot that expires
     * after $validDays; a negative amount comes off the unused part of the lots, oldest-expiring first (never
     * below what is already used). Returns the credits actually added (or taken, as a negative number).
     */
    public function grantCredits(User $user, int $credits, int $validDays, ?string $reason): float
    {
        $note = $reason ? mb_substr($reason, 0, 250) : ($credits >= 0 ? 'Added by Meetly support' : 'Taken off by Meetly support');

        if ($credits > 0) {
            HourCredit::create([
                'user_id' => $user->id,
                'minutes' => Credits::toMinutes($credits),
                'expires_at' => now()->addDays(max(1, $validDays)),
                'source' => 'admin',
                'note' => $note,
            ]);
            MeetSessions::forgetCredits($user);

            return (float) $credits;
        }

        if ($credits === 0) {
            return 0.0;
        }

        $toTake = Credits::toMinutes(abs($credits));
        $liveLeft = collect(app(UsageMeter::class)->largeRoom($user)['lots'])->pluck('left', 'id');

        $taken = DB::transaction(function () use ($user, $toTake, $liveLeft) {
            $lots = HourCredit::query()
                ->where('user_id', $user->id)
                ->where('expires_at', '>', now())
                ->whereColumn('used_minutes', '<', 'minutes')
                ->orderBy('expires_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $taken = 0;
            foreach ($lots as $lot) {
                if ($taken >= $toTake) {
                    break;
                }
                $unused = min(max(0, $lot->minutes - $lot->used_minutes), (int) ($liveLeft[$lot->id] ?? 0));
                $take = min($unused, $toTake - $taken);
                if ($take > 0) {
                    $lot->forceFill(['minutes' => $lot->minutes - $take])->save();
                    $taken += $take;
                }
            }

            return $taken;
        });
        MeetSessions::forgetCredits($user);

        return -Credits::fromMinutes($taken);
    }
}
