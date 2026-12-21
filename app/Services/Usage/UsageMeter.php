<?php

namespace App\Services\Usage;

use App\Models\HourCredit;
use App\Models\MeetMedia;
use App\Models\MeetSession;
use App\Models\User;
use App\Support\Plans;
use App\Support\WebinarTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * What a user has used and what is left in their plan.
 *
 * Usage cycles are monthly, anchored at the paid plan's start (Free: the
 * account's creation). Nothing is counted into a running total: usage is read
 * from the meetings themselves, so it can never drift.
 *
 *   meeting minutes   SUM(meet_sessions.countedSeconds) of the runs that started this cycle: the time two or
 *                     more people were in, on a plan with a monthly limit (Free); MeetMeter counts it
 *   storage           SUM(meet_media.sizeBytes) of the user's library files (and files shared in their
 *                     meetings), against the plan's space plus storage packs
 *
 * Webinar time is a balance of its own: WebinarMinutes.
 */
class UsageMeter
{
    /** How long the minutes left are reused by a running meeting (seconds). */
    private const CACHE = 20;

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the cycle that contains $at */
    public function cycle(User $user, ?CarbonInterface $at = null): array
    {
        $at = CarbonImmutable::instance($at ?? now());
        $anchor = CarbonImmutable::instance(($user->planKey() !== 'free' && $user->plan_started_at) ? $user->plan_started_at : ($user->created_at ?? $at));

        if ($anchor->greaterThan($at)) {
            return [$at->startOfDay(), $at->startOfDay()->addMonthNoOverflow()];
        }

        $months = (int) floor($anchor->diffInMonths($at, true));
        $start = $anchor->addMonthsNoOverflow($months);
        if ($start->greaterThan($at)) {
            $start = $anchor->addMonthsNoOverflow(max(0, $months - 1));
        }
        $end = $start->addMonthNoOverflow();
        if ($end->lessThanOrEqualTo($at)) {
            $start = $end;
            $end = $start->addMonthNoOverflow();
        }

        return [$start, $end];
    }

    /**
     * The month's meeting minutes. cap and left are null on a plan without a monthly limit.
     *
     * @return array{used: int, cap: int|null, left: int|null, percent: int, periodStart: CarbonImmutable, periodEnd: CarbonImmutable}
     */
    public function meetingMinutes(User $user): array
    {
        [$start, $end] = $this->cycle($user);
        $used = intdiv((int) MeetSession::query()->where('usersId', $user->id)
            ->where('startedAt', '>=', $start)->where('startedAt', '<', $end)->sum('countedSeconds'), 60);
        $cap = (int) $user->currentPlan()['monthlyMinutes'] ?: null;

        return [
            'used' => $used,
            'cap' => $cap,
            'left' => $cap === null ? null : max(0, $cap - $used),
            'percent' => $cap === null ? 0 : min(100, (int) round($used * 100 / $cap)),
            'periodStart' => $start,
            'periodEnd' => $end,
        ];
    }

    /**
     * The same for a running meeting (every poll asks), reused for a few seconds.
     *
     * @return array{cap: int|null, left: int|null, renews: string}
     */
    public function meetingMinutesCached(User $user, bool $fresh = false): array
    {
        $key = 'meeting-minutes:'.$user->id;
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CACHE, function () use ($user): array {
            $minutes = $this->meetingMinutes($user);

            return ['cap' => $minutes['cap'], 'left' => $minutes['left'], 'renews' => $minutes['periodEnd']->timezone('Asia/Manila')->format('F j')];
        });
    }

    public function storageUsedBytes(User $user): int
    {
        return (int) MeetMedia::query()
            ->where('usersId', $user->id)
            ->where('delete_status', 'active')
            ->whereIn('status', ['ready', 'uploading'])
            ->sum('sizeBytes');
    }

    /** The plan's storage plus any storage packs running now (StorageBoosts). */
    public function storageCapBytes(User $user): int
    {
        return ((int) $user->currentPlan()['storageMb'] + StorageBoosts::activeMb($user)) * 1024 * 1024;
    }

    public function storageLeftBytes(User $user): int
    {
        return max(0, $this->storageCapBytes($user) - $this->storageUsedBytes($user));
    }

    public function canStore(User $user, int $bytes): bool
    {
        return $bytes <= $this->storageLeftBytes($user);
    }

    /**
     * Everything the dashboard and billing pages show, in one array.
     *
     * meeting: meetingMinutes()
     * webinar: {enabled (on sale), left (minutes), used (minutes this cycle), lots: list<{minutes, left, expiresAt, source, note, createdAt}>}
     * storage: {used, cap (bytes, plan + packs), planMb, boostMb, percent}
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $plan = $user->currentPlan();
        $meeting = $this->meetingMinutes($user);
        $storageUsed = $this->storageUsedBytes($user);
        $storageCap = $this->storageCapBytes($user);
        $lots = WebinarMinutes::lots($user);

        return [
            'plan' => $plan,
            'periodStart' => $meeting['periodStart'],
            'periodEnd' => $meeting['periodEnd'],
            'changesOn' => Plans::changesOn($user),
            'meeting' => $meeting,
            'webinar' => [
                'enabled' => WebinarTime::pricing()['enabled'],
                'left' => (int) $lots->sum(fn (HourCredit $lot) => $lot->minutes - $lot->used_minutes),
                'used' => WebinarMinutes::spentThisCycle($user),
                'lots' => $lots->map(fn (HourCredit $lot) => [
                    'minutes' => $lot->minutes,
                    'left' => $lot->minutes - $lot->used_minutes,
                    'expiresAt' => CarbonImmutable::instance($lot->expires_at),
                    'source' => (string) $lot->source,
                    'note' => $lot->note,
                    'createdAt' => $lot->created_at ? CarbonImmutable::instance($lot->created_at) : null,
                ])->all(),
            ],
            'storage' => [
                'used' => $storageUsed,
                'cap' => $storageCap,
                'planMb' => (int) $plan['storageMb'],
                'boostMb' => StorageBoosts::activeMb($user),
                'percent' => $storageCap > 0 ? min(100, (int) round($storageUsed * 100 / $storageCap)) : 0,
            ],
        ];
    }
}
