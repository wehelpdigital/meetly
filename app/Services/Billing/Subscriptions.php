<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\AiCredits;
use App\Services\Teams\Teams;
use App\Services\Usage\StorageBoosts;
use App\Services\Usage\WebinarMinutes;
use App\Support\AiCreditPack;
use App\Support\Plans;
use App\Support\WebinarTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Plans, webinar time and storage given to accounts. Everything here is idempotent: DS AXIS
 * may deliver the same event twice, and the payment page may see "paid"
 * before the event arrives — a payment is applied once (payments.applied_at).
 *
 *   plan bought, same plan still running   ends_at moves on by the months bought
 *   plan bought, different plan            starts now; unused days of the old paid plan
 *                                          are credited pro-rata as extra days
 *   webinar time bought ("hours")          one lot of minutes (WebinarMinutes; expires after validDays)
 *   AI credits bought ("ai")               one lot of credits (AiCredits; expires after validDays)
 *   team accounts bought ("team")          team accounts run that many months longer (Teams::extend)
 *   storage bought                         one storage pack (StorageBoosts)
 *   credits (retired, paid late)           webinar time of the same value
 *
 * A payment DS AXIS marks refunded is handled once (payments.refunded_at) and stays refunded: what it gave is taken
 * back (Refunds), so the account is as it would otherwise be. Each plan period keeps the plan just before it
 * (subscriptions.previous) for that. Part of a payment sent back (still paid, data.refundedAmount) takes back the same
 * share, once for each part (payments.refunded_amount: how much was handled).
 */
class Subscriptions
{
    /** Saves DS AXIS's view of a payment into Meetly's copy (creating it when needed). */
    public function record(User $user, array $data): Payment
    {
        $item = (array) ($data['item'] ?? []);
        $type = in_array($item['type'] ?? 'plan', ['hours', 'ai', 'team', 'storage', 'credits'], true) ? (string) $item['type'] : 'plan';

        $payment = Payment::firstOrNew(['token' => (string) $data['token']]);
        if ($payment->exists && $payment->status === 'refunded') {
            return $payment;   // final: an older event delivered late never makes it paid again
        }
        $payment->fill([
            'user_id' => $payment->user_id ?: $user->id,
            'item_type' => $type,
            'plan' => $type === 'plan' ? ($item['plan'] ?? null) : null,
            'months' => in_array($type, ['plan', 'team'], true) ? (int) ($item['months'] ?? 1) : null,
            'packs' => in_array($type, ['hours', 'ai'], true) ? (int) ($item['packs'] ?? 1) : null,
            'hours' => $type === 'hours' ? (int) ($item['hours'] ?? 0) : null,
            'credits' => in_array($type, ['credits', 'ai'], true) ? max(0, (int) ($item['credits'] ?? 0)) : null,
            'storage_pack' => $type === 'storage' ? (string) ($item['pack'] ?? '') : null,
            'storage_mb' => $type === 'storage' ? max(0, (int) ($item['mb'] ?? 0)) : null,
            'title' => (string) ($data['title'] ?? 'LemonJuice'),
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
        if (($payment->status === 'refunded' && ! $payment->refunded_at) || self::refundedSoFar($payment) > self::refundHandled($payment)) {
            $this->refunded($payment);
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

            $validDays = (int) ($locked->data['item']['validDays'] ?? 0);
            match ($locked->item_type) {
                'hours' => WebinarMinutes::add($user, $this->hoursOf($locked) * 60, $validDays ?: WebinarTime::pricing()['validDays'], 'payment', $locked->title, $locked->token),
                'ai' => app(AiCredits::class)->add($user, (int) $locked->credits ?: AiCreditPack::pricing()['credits'] * max(1, (int) $locked->packs),
                    $validDays ?: AiCreditPack::pricing()['validDays'], 'payment', $locked->title, $locked->token),
                'credits' => WebinarMinutes::add($user, (int) $locked->credits * WebinarTime::MINUTES_PER_OLD_CREDIT, $validDays ?: 365, 'payment', $locked->title, $locked->token),
                'team' => app(Teams::class)->extend($user, max(1, (int) $locked->months)),
                'storage' => StorageBoosts::add($user, (string) $locked->storage_pack, (int) $locked->storage_mb, $validDays ?: 30, $locked->token),
                default => $this->extendPlan($user, (string) $locked->plan, max(1, (int) $locked->months), 'payment', $locked->token, $locked->title),
            };

            $locked->forceFill(['applied_at' => now()])->save();
        });
    }

    /**
     * A refund DS AXIS made, all of the payment or part of it: the share not handled yet of what it gave is taken back
     * (only if it was given), once.
     */
    public function refunded(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->status, ['paid', 'refunded'], true)) {
                return;
            }
            [$done, $now] = [self::refundHandled($locked), self::refundedSoFar($locked)];
            $all = $locked->status === 'refunded';
            if ($now <= $done && ! ($all && ! $locked->refunded_at)) {
                return;
            }
            $amount = (float) $locked->amount;
            [$from, $to] = $amount > 0 ? [min(1.0, $done / $amount), $all ? 1.0 : min(1.0, $now / $amount)] : [0.0, $all ? 1.0 : 0.0];

            if ($locked->applied_at && $to > $from) {
                $user = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
                if ($user) {
                    app(Refunds::class)->takeBack($locked, $user, $from, $to);
                }
            }

            $locked->forceFill(['refunded_amount' => round($now, 2), 'refunded_at' => $all ? now() : null])->save();
        });
    }

    /** How much DS AXIS says was sent back: all of a refunded payment, or the part of a paid one. */
    private static function refundedSoFar(Payment $payment): float
    {
        return match ($payment->status) {
            'refunded' => (float) $payment->amount,
            'paid' => min((float) $payment->amount, (float) ($payment->data['refundedAmount'] ?? 0)),
            default => 0.0,
        };
    }

    /** How much of that was handled here already (a refund handled before parts were known counts as all of it). */
    private static function refundHandled(Payment $payment): float
    {
        return $payment->refunded_at ? (float) $payment->amount : (float) $payment->refunded_amount;
    }

    private function hoursOf(Payment $payment): int
    {
        return (int) $payment->hours ?: WebinarTime::pricing()['hours'] * max(1, (int) $payment->packs);
    }

    /** A plan bought for $months: extends the same plan, or switches with a pro-rata credit. */
    public function extendPlan(User $user, string $plan, int $months, string $source, ?string $token = null, ?string $note = null): void
    {
        if (! Plans::exists($plan) || $plan === 'free') {
            return;
        }

        $now = CarbonImmutable::now();
        $previous = self::snapshot($user);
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
            'previous' => $previous,
            'note' => $note,
        ]);
    }

    /**
     * The plan in effect now, as a plan period keeps it (subscriptions.previous).
     *
     * @return array{plan: string, startedAt: ?string, endsAt: ?string}
     */
    public static function snapshot(User $user): array
    {
        $plan = $user->planKey();

        return [
            'plan' => $plan,
            'startedAt' => $plan !== 'free' ? $user->plan_started_at?->toIso8601String() : null,
            'endsAt' => $plan !== 'free' ? $user->plan_ends_at?->toIso8601String() : null,
        ];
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
            'note' => $reason ? mb_substr($reason, 0, 250) : 'Set by LemonJuice support',
        ]);
    }

    public function setStatus(User $user, string $status, ?string $reason): void
    {
        if (! in_array($status, ['active', 'suspended'], true)) {
            return;
        }
        $user->forceFill(['status' => $status, 'status_reason' => $reason ? mb_substr($reason, 0, 250) : null])->save();
    }

    /**
     * Webinar time added or taken away by support (client.hours). A positive amount is a new lot that lasts
     * $validDays; a negative one comes off the unused time, the lot that ends first first. Returns the minutes
     * really added (or taken, as a negative number).
     */
    public function grantHours(User $user, float $hours, int $validDays, ?string $reason): int
    {
        $minutes = (int) round($hours * 60);
        if ($minutes < 0) {
            return -WebinarMinutes::remove($user, -$minutes);
        }
        WebinarMinutes::add($user, $minutes, $validDays, 'admin', $reason ?: 'Added by LemonJuice support');

        return $minutes;
    }
}
