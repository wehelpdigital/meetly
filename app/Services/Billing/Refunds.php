<?php

namespace App\Services\Billing;

use App\Models\AiCreditLot;
use App\Models\HourCredit;
use App\Models\Payment;
use App\Models\StorageBoost;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Teams\Teams;
use App\Services\Usage\WebinarMinutes;
use App\Support\AiCreditPack;
use App\Support\Plans;
use App\Support\WebinarTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * What a refunded payment gave is taken back, so the account is as it would otherwise be (once, from
 * Subscriptions::refunded, inside its transaction with the payment and the user locked):
 *
 *   plan            the time it bought comes off the plan. A plan it switched to goes back to the plan it replaced
 *                   (until that plan's own end), or to Free, unless more of the new plan was bought after it.
 *   team            team accounts run its months less (Teams::shorten); members go back to their own accounts
 *   hours, credits  its webinar time that is still unused
 *   ai              its AI credits that are still unused
 *   storage         its storage pack ends now; a pack of the same size bought after it moves up to start sooner
 *
 * Time and credits already used stay used: the refund policy pays back the unused part. Part of a payment sent back
 * takes back the same share of what it bought (of its months, minutes, credits or days), from what is not used yet.
 */
class Refunds
{
    /**
     * Takes back the share of what $payment gave between $from and $to (0 to 1 of the payment's amount refunded):
     * all of it at once, or the next part sent back. A part takes the same share of what was bought, from what is
     * not used yet.
     */
    public function takeBack(Payment $payment, User $user, float $from = 0.0, float $to = 1.0): void
    {
        $all = $from <= 0 && $to >= 1;
        $share = max(0.0, min(1.0, $to) - max(0.0, $from));
        if ($share <= 0) {
            return;
        }

        match ($payment->item_type) {
            'team' => $all
                ? app(Teams::class)->shorten($user, max(1, (int) $payment->months))
                : app(Teams::class)->shortenBy($user, (int) round($share * $this->monthsInSeconds(max(1, (int) $payment->months)))),
            'hours', 'credits' => $this->webinarTime($user, $payment, $all, $share),
            'ai' => $this->aiCredits($payment, $all, $share),
            'storage' => $this->storage($payment, $all, $share),
            default => $all ? $this->plan($user, $payment) : $this->partOfPlan($user, $payment, $share),
        };
    }

    private function webinarTime(User $user, Payment $payment, bool $all, float $share): void
    {
        $lot = HourCredit::query()->where('payment_token', $payment->token)->lockForUpdate()->first();
        if ($lot && $lot->expires_at->isFuture() && $lot->used_minutes < $lot->minutes) {
            $bought = $payment->item_type === 'credits'
                ? (int) $payment->credits * WebinarTime::MINUTES_PER_OLD_CREDIT
                : ((int) $payment->hours ?: WebinarTime::pricing()['hours'] * max(1, (int) $payment->packs)) * 60;
            $take = $this->part($lot->minutes - $lot->used_minutes, $bought, $all, $share);
            $lot->forceFill(['minutes' => $lot->minutes - $take])->save();
        }
        WebinarMinutes::forget($user);
    }

    private function aiCredits(Payment $payment, bool $all, float $share): void
    {
        $lot = AiCreditLot::query()->where('reference', $payment->token)->lockForUpdate()->first();
        if ($lot && $lot->expires_at->isFuture() && $lot->used < $lot->credits) {
            $bought = (int) $payment->credits ?: AiCreditPack::pricing()['credits'] * max(1, (int) $payment->packs);
            $lot->forceFill(['credits' => $lot->credits - $this->part($lot->credits - $lot->used, $bought, $all, $share)])->save();
        }
    }

    private function storage(Payment $payment, bool $all, float $share): void
    {
        $boost = StorageBoost::query()->where('payment_token', $payment->token)->lockForUpdate()->first();
        $now = CarbonImmutable::now();
        if (! $boost || $boost->expires_at->lte($now)) {
            return;
        }
        $endedAt = CarbonImmutable::instance($boost->expires_at);
        $left = $this->secondsLeft(CarbonImmutable::instance($boost->starts_at), $endedAt, $now);
        $days = (int) ($payment->data['item']['validDays'] ?? 0) ?: 30;
        $seconds = $this->part($left, $days * 86400, $all, $share);
        if ($seconds <= 0) {
            return;
        }

        $boost->forceFill($seconds >= $left
            ? ['starts_at' => $boost->starts_at->min($now), 'expires_at' => $now]
            : ['expires_at' => $endedAt->subSeconds($seconds)])->save();
        StorageBoost::query()->where('user_id', $boost->user_id)->where('pack', $boost->pack)->whereKeyNot($boost->id)
            ->where('starts_at', '>=', $endedAt)->lockForUpdate()->get()
            ->each(fn (StorageBoost $later) => $later->forceFill([
                'starts_at' => $later->starts_at->subSeconds($seconds),
                'expires_at' => $later->expires_at->subSeconds($seconds),
            ])->save());
    }

    /** Of $left still unused: all of it, or $share of $bought (never more than is left). */
    private function part(int $left, int $bought, bool $all, float $share): int
    {
        return max(0, $all ? $left : min($left, (int) round($share * $bought)));
    }

    private function monthsInSeconds(int $months): int
    {
        $now = CarbonImmutable::now();

        return (int) round($now->diffInSeconds($now->addMonthsNoOverflow($months)));
    }

    /**
     * Part of a plan payment sent back: the same share of the months it bought comes off, from what is left of them
     * (on the plan bought later, at what they were worth there, after a switch away).
     */
    private function partOfPlan(User $user, Payment $payment, float $share): void
    {
        $period = Subscription::query()->where('payment_token', $payment->token)->where('source', 'payment')->first();
        $current = $user->planKey();
        if (! $period || $current === 'free' || ! $user->plan_ends_at) {
            return;
        }

        $now = CarbonImmutable::now();
        $bought = (string) $period->plan;
        $ends = CarbonImmutable::instance($user->plan_ends_at);
        $starts = CarbonImmutable::instance($period->starts_at);
        $months = $starts->addMonthsNoOverflow(max(1, (int) $payment->months));
        $want = (int) round($share * $starts->diffInSeconds($months));

        if ($current === $bought) {
            $own = $this->previous($period)['plan'] !== $bought ? $months : CarbonImmutable::instance($period->ends_at);
            $this->endPlanAt($user, $current, $ends->subSeconds(min($want, $this->secondsLeft($starts, $own, $now))), $payment);

            return;
        }

        $next = Subscription::query()->where('user_id', $user->id)->where('id', '>', $period->id)->where('plan', '!=', $bought)->orderBy('id')->first();
        $left = $this->secondsLeft($starts, CarbonImmutable::instance($period->ends_at), $next ? CarbonImmutable::instance($next->starts_at) : $now);
        $rate = Plans::get($bought)['price'] / max(1, Plans::get($current)['price']);
        $this->endPlanAt($user, $current, $ends->subSeconds((int) round(min($want, $left) * $rate)), $payment);
    }

    private function plan(User $user, Payment $payment): void
    {
        $period = Subscription::query()->where('payment_token', $payment->token)->where('source', 'payment')->first();
        $current = $user->planKey();
        if (! $period || $current === 'free' || ! $user->plan_ends_at) {
            return;   // nothing of it is left
        }

        $now = CarbonImmutable::now();
        $bought = (string) $period->plan;
        $ends = CarbonImmutable::instance($user->plan_ends_at);
        $starts = CarbonImmutable::instance($period->starts_at);
        $periodEnds = CarbonImmutable::instance($period->ends_at);
        $previous = $this->previous($period);
        $switched = $previous['plan'] !== $bought;

        if ($current === $bought && $switched && $ends->lte($periodEnds)) {
            // nothing of the new plan was bought after it: back to the plan it replaced, as if it never happened
            $previousEnds = $previous['endsAt'] ? CarbonImmutable::parse($previous['endsAt']) : null;
            if ($previous['plan'] !== 'free' && Plans::exists($previous['plan']) && $previousEnds?->isFuture()) {
                $this->setPlan($user, $previous['plan'], $previous['startedAt'] ? CarbonImmutable::parse($previous['startedAt']) : $user->plan_started_at, $previousEnds, $payment);
            } else {
                $this->setPlan($user, 'free', null, null, $payment);
            }

            return;
        }

        if ($current === $bought) {
            // its own months come off; after a switch, the days the old plan was worth stay with the plan bought later
            $own = $switched ? $starts->addMonthsNoOverflow(max(1, (int) $payment->months)) : $periodEnds;
            $this->endPlanAt($user, $current, $ends->subSeconds($this->secondsLeft($starts, $own, $now)), $payment);

            return;
        }

        // switched since to another paid plan, which was credited with what was left of this one: that credit comes off
        $next = Subscription::query()->where('user_id', $user->id)->where('id', '>', $period->id)->where('plan', '!=', $bought)->orderBy('id')->first();
        $left = $this->secondsLeft($starts, $periodEnds, $next ? CarbonImmutable::instance($next->starts_at) : $now);
        $rate = Plans::get($bought)['price'] / max(1, Plans::get($current)['price']);
        $this->endPlanAt($user, $current, $ends->subSeconds((int) round($left * $rate)), $payment);
    }

    /**
     * The plan just before $period. Periods saved before 2026-12-31 kept no note of it: then it is the period
     * before, if it still ran when this one started.
     *
     * @return array{plan: string, startedAt: ?string, endsAt: ?string}
     */
    private function previous(Subscription $period): array
    {
        if (is_array($period->previous)) {
            return $period->previous + ['plan' => 'free', 'startedAt' => null, 'endsAt' => null];
        }
        $before = Subscription::query()->where('user_id', $period->user_id)->where('id', '<', $period->id)->orderByDesc('id')->first();
        $ran = $before && $before->plan !== 'free' && $before->ends_at && $before->ends_at->gte($period->starts_at);

        return $ran
            ? ['plan' => (string) $before->plan, 'startedAt' => null, 'endsAt' => $before->ends_at->toIso8601String()]
            : ['plan' => 'free', 'startedAt' => null, 'endsAt' => null];
    }

    /** Seconds of [$from, $to] still ahead at $at. */
    private function secondsLeft(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $at): int
    {
        $start = $from->max($at);

        return $to->gt($start) ? (int) round($start->diffInSeconds($to)) : 0;
    }

    private function endPlanAt(User $user, string $plan, CarbonImmutable $endsAt, Payment $payment): void
    {
        $endsAt->isFuture()
            ? $this->setPlan($user, $plan, $user->plan_started_at, $endsAt, $payment)
            : $this->setPlan($user, 'free', null, null, $payment);
    }

    private function setPlan(User $user, string $plan, ?DateTimeInterface $startedAt, ?CarbonImmutable $endsAt, Payment $payment): void
    {
        $previous = Subscriptions::snapshot($user);
        $user->forceFill(['plan' => $plan, 'plan_started_at' => $startedAt, 'plan_ends_at' => $endsAt])->save();

        Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'starts_at' => now(),
            'ends_at' => $endsAt,
            'source' => 'refund',
            'payment_token' => $payment->token,
            'previous' => $previous,
            'note' => mb_substr('Refunded: '.$payment->title, 0, 250),
        ]);
    }
}
