<?php

namespace App\Services\Usage;

use App\Models\HourCredit;
use App\Models\MeetMedia;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Meet\LiveKit;
use App\Support\Credits;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a user has used and what is left in their plan and credits.
 *
 * Usage cycles are monthly, anchored at the paid plan's start (Free: the
 * account's creation). Nothing is counted into a running total: usage is read
 * from the meetings themselves, so it can never drift.
 *
 *   large-room minutes   SUM(meet_participants.livekitSeconds) in rooms the user owns
 *                        (by joinedAt): every person's time while the room ran on LiveKit, and a
 *                        tenth of a webinar audience's time while the broadcast was on
 *   transcription        SUM(meet_recordings.transcribedSeconds) transcribed this cycle
 *   storage              SUM(meet_media.sizeBytes) of the user's library files (and files shared
 *                        in their meetings), against the plan's space plus storage packs
 *
 * Credits (App\Support\Credits; bought, or added by support; legacy hour packs
 * count too) are lots of minutes in hour_credits (1 credit = 60 minutes). They
 * pay for large-room minutes beyond the plan's own allowance (0 on every plan
 * on sale), oldest-expiring first, and carry over between cycles until they
 * expire. Finished cycles are charged to the lots once ("settled", see
 * settle()); the running cycle is worked out live. Credits can also buy
 * storage packs (StorageBoosts), taken off the lots at once.
 */
class UsageMeter
{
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

    /** Attendee-minutes spent on LiveKit in the user's rooms between two moments (by when people joined). */
    public function largeRoomMinutesBetween(User $user, CarbonInterface $from, CarbonInterface $to): int
    {
        $seconds = (int) MeetParticipant::query()
            ->join('meet_rooms', 'meet_rooms.id', '=', 'meet_participants.roomId')
            ->where('meet_rooms.usersId', $user->id)
            ->where('meet_participants.joinedAt', '>=', $from)
            ->where('meet_participants.joinedAt', '<', $to)
            ->sum('meet_participants.livekitSeconds');

        return (int) ceil($seconds / 60);
    }

    /**
     * The large-room picture for the running cycle (minutes):
     * {used, cap, overage, creditUsed, creditLeft, left, allowance (cap + credits), periodStart, periodEnd,
     *  lots: list of unexpired credit lots with what is left of each now}.
     *
     * @return array{used: int, cap: int, overage: int, creditUsed: int, creditLeft: int, left: int, allowance: int,
     *               periodStart: CarbonImmutable, periodEnd: CarbonImmutable,
     *               lots: list<array{id: int, minutes: int, left: int, expiresAt: CarbonImmutable, source: string, note: ?string, createdAt: ?CarbonImmutable}>}
     */
    public function largeRoom(User $user): array
    {
        $this->settle($user);

        [$start, $end] = $this->cycle($user);
        $cap = (int) $user->currentPlan()['largeRoomMinutes'];
        $used = $this->largeRoomMinutesBetween($user, $start, $end);
        $overage = max(0, $used - $cap);

        $lots = $this->lotsFor($user, $start, $end);
        $charges = $this->allocate($user, $start, $end, $cap, $overage, $lots);

        $now = CarbonImmutable::now();
        $creditTotal = 0;
        $creditLeft = 0;
        $open = [];
        foreach ($lots as $lot) {
            if ($lot->expires_at->lessThanOrEqualTo($now)) {
                continue;
            }
            $remaining = max(0, $lot->minutes - $lot->used_minutes);
            $left = max(0, $remaining - ($charges[$lot->id] ?? 0));
            $creditTotal += $remaining;
            $creditLeft += $left;
            $open[] = [
                'id' => (int) $lot->id,
                'minutes' => (int) $lot->minutes,
                'left' => $left,
                'expiresAt' => CarbonImmutable::instance($lot->expires_at),
                'source' => (string) $lot->source,
                'note' => $lot->note,
                'createdAt' => $lot->created_at ? CarbonImmutable::instance($lot->created_at) : null,
            ];
        }

        return [
            'used' => $used,
            'cap' => $cap,
            'overage' => $overage,
            'creditUsed' => array_sum($charges),
            'creditLeft' => $creditLeft,
            'left' => max(0, $cap - $used) + $creditLeft,
            'allowance' => $cap + $creditTotal,
            'periodStart' => $start,
            'periodEnd' => $end,
            'lots' => $open,
        ];
    }

    /** Large-room minutes left now: the plan's own allowance (legacy plans only) plus credit minutes. */
    public function largeRoomMinutesLeft(User $user): int
    {
        return $this->largeRoom($user)['left'];
    }

    /** Credit minutes left now (live: the running cycle's use is already taken off). */
    public function creditMinutesLeft(User $user): int
    {
        return $this->largeRoom($user)['creditLeft'];
    }

    /**
     * Spends credit minutes on something other than meetings (storage packs): takes them off the lots,
     * oldest-expiring first, from what the running cycle's meetings have not already claimed. False (and
     * nothing spent) when there aren't enough.
     */
    public function spendCreditMinutes(User $user, int $minutes): bool
    {
        if ($minutes <= 0) {
            return true;
        }

        return DB::transaction(function () use ($user, $minutes) {
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');
            $large = $this->largeRoom($user);
            if ($large['creditLeft'] < $minutes) {
                return false;
            }
            $need = $minutes;
            foreach ($large['lots'] as $lot) {
                if ($need <= 0) {
                    break;
                }
                $take = min($lot['left'], $need);
                if ($take > 0) {
                    HourCredit::query()->whereKey($lot['id'])->increment('used_minutes', $take);
                    $need -= $take;
                }
            }

            return $need <= 0;
        });
    }

    /** Credits left now, rounded down to one decimal. */
    public function creditsLeft(User $user): float
    {
        return Credits::fromMinutes($this->creditMinutesLeft($user));
    }

    /**
     * May this user's rooms grow past the free size on credits right now? Credits are on sale, the
     * account has a paid subscription and there are credit minutes left. (A meeting also needs LiveKit,
     * a webinar does not: MeetRooms::canGrow.)
     */
    public function canUseCredits(User $user): bool
    {
        return Credits::pricing()['enabled']
            && $user->isPaying()
            && $this->creditMinutesLeft($user) > 0;
    }

    /** May this user buy credits (credits on sale and a paid subscription running)? */
    public function canBuyCredits(User $user): bool
    {
        return Credits::pricing()['enabled'] && $user->isPaying();
    }

    /**
     * Credit lots that count for a cycle: bought before it ended, not expired before it began and not used up,
     * oldest-expiring first.
     *
     * @return Collection<int, HourCredit>
     */
    private function lotsFor(User $user, CarbonInterface $start, CarbonInterface $end, bool $lock = false): Collection
    {
        $query = HourCredit::query()
            ->where('user_id', $user->id)
            ->where('created_at', '<', $end)
            ->where('expires_at', '>', $start)
            ->whereColumn('used_minutes', '<', 'minutes')
            ->orderBy('expires_at')
            ->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /**
     * Shares a cycle's overage out over the lots, oldest-expiring first. A lot that expired during the
     * cycle only pays for what was used before it expired.
     *
     * @param  Collection<int, HourCredit>  $lots
     * @return array<int, int> minutes taken from each lot, by lot id
     */
    private function allocate(User $user, CarbonImmutable $start, CarbonImmutable $end, int $cap, int $overage, Collection $lots): array
    {
        $limit = $end->lessThan(CarbonImmutable::now()) ? $end : CarbonImmutable::now();
        $charges = [];
        $taken = 0;

        foreach ($lots as $lot) {
            if ($taken >= $overage) {
                break;
            }
            $reachable = $overage;
            if ($lot->expires_at->lessThan($limit)) {
                $reachable = min($overage, max(0, $this->largeRoomMinutesBetween($user, $start, $lot->expires_at) - $cap));
            }
            $take = min(max(0, $lot->minutes - $lot->used_minutes), max(0, $reachable - $taken));
            if ($take > 0) {
                $charges[(int) $lot->id] = $take;
                $taken += $take;
            }
        }

        return $charges;
    }

    /**
     * Charge every finished cycle's overage to the credit lots (once), so
     * credits carry over correctly. Runs whenever usage is read.
     */
    public function settle(User $user): void
    {
        $hasCredits = HourCredit::query()->where('user_id', $user->id)->exists();
        [$currentStart] = $this->cycle($user);

        if (! $hasCredits) {
            if (! $user->usage_settled_at || $user->usage_settled_at->lessThan($currentStart)) {
                $user->forceFill(['usage_settled_at' => $currentStart])->saveQuietly();
            }

            return;
        }

        $from = $user->usage_settled_at
            ? CarbonImmutable::instance($user->usage_settled_at)
            : CarbonImmutable::parse((string) HourCredit::query()->where('user_id', $user->id)->min('created_at'));

        if ($from->greaterThanOrEqualTo($currentStart)) {
            return;
        }

        $cap = (int) $user->currentPlan()['largeRoomMinutes'];

        DB::transaction(function () use ($user, $from, $currentStart, $cap) {
            $settledAt = User::query()->whereKey($user->id)->lockForUpdate()->value('usage_settled_at');
            if ($settledAt && CarbonImmutable::parse((string) $settledAt)->greaterThanOrEqualTo($currentStart)) {
                return;
            }
            $cursor = $from;
            $guard = 0;
            while ($cursor->lessThan($currentStart) && $guard++ < 36) {
                [$start, $end] = $this->cycle($user, $cursor);
                $end = $end->greaterThan($currentStart) ? $currentStart : $end;
                $overage = max(0, $this->largeRoomMinutesBetween($user, $start, $end) - $cap);
                $lots = $this->lotsFor($user, $start, $end, true);

                foreach ($this->allocate($user, $start, $end, $cap, $overage, $lots) as $lotId => $take) {
                    $lots->firstWhere('id', $lotId)?->increment('used_minutes', $take);
                }

                $cursor = $end;
            }

            $user->forceFill(['usage_settled_at' => $currentStart])->saveQuietly();
        });
    }

    public function transcriptionMinutesUsed(User $user): int
    {
        [$start, $end] = $this->cycle($user);
        $seconds = (int) MeetRecording::query()
            ->where('usersId', $user->id)
            ->where('transcribedAt', '>=', $start)
            ->where('transcribedAt', '<', $end)
            ->sum('transcribedSeconds');

        return (int) ceil($seconds / 60);
    }

    public function transcriptionMinutesLeft(User $user): int
    {
        return max(0, (int) $user->currentPlan()['transcriptionMinutes'] - $this->transcriptionMinutesUsed($user));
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

    /** May this user open a large (LiveKit) room right now? */
    public function canUseLargeRooms(User $user): bool
    {
        return $user->currentPlan()['maxParticipants'] > (int) config('plans.standard_room_max', 10)
            && app(LiveKit::class)->configured();
    }

    /** The most people a room of this engine may hold for this user. */
    public function maxPeople(User $user, string $engine): int
    {
        $planMax = (int) $user->currentPlan()['maxParticipants'];

        return $engine === 'livekit' ? $planMax : min($planMax, (int) config('plans.standard_room_max', 10));
    }

    /**
     * Everything the dashboard and billing pages show, in one array.
     *
     * credits: {enabled, canBuy, left (credits), minutesLeft, used (credits this cycle), usedMinutes,
     *           lots: list<{credits, left, expiresAt, source, note, createdAt}>}
     * storage: {used, cap (bytes, plan + packs), planMb, boostMb, percent}
     */
    public function summary(User $user): array
    {
        $plan = $user->currentPlan();
        $large = $this->largeRoom($user);
        $storageUsed = $this->storageUsedBytes($user);
        $storageCap = $this->storageCapBytes($user);
        $transcriptionUsed = $this->transcriptionMinutesUsed($user);

        return [
            'plan' => $plan,
            'periodStart' => $large['periodStart'],
            'periodEnd' => $large['periodEnd'],
            'largeRoom' => $large,
            'credits' => [
                'enabled' => Credits::pricing()['enabled'],
                'canBuy' => $this->canBuyCredits($user),
                'left' => Credits::fromMinutes($large['creditLeft']),
                'minutesLeft' => $large['creditLeft'],
                'used' => Credits::fromMinutes($large['overage']),
                'usedMinutes' => $large['overage'],
                'lots' => array_values(array_map(fn (array $lot) => [
                    'credits' => Credits::fromMinutes($lot['minutes']),
                    'left' => Credits::fromMinutes($lot['left']),
                    'expiresAt' => $lot['expiresAt'],
                    'source' => $lot['source'],
                    'note' => $lot['note'],
                    'createdAt' => $lot['createdAt'],
                ], array_filter($large['lots'], fn (array $lot) => $lot['left'] > 0))),
            ],
            'storage' => [
                'used' => $storageUsed,
                'cap' => $storageCap,
                'planMb' => (int) $plan['storageMb'],
                'boostMb' => StorageBoosts::activeMb($user),
                'percent' => $storageCap > 0 ? min(100, (int) round($storageUsed * 100 / $storageCap)) : 0,
            ],
            'transcription' => [
                'used' => $transcriptionUsed,
                'cap' => (int) $plan['transcriptionMinutes'],
                'percent' => $plan['transcriptionMinutes'] > 0 ? min(100, (int) round($transcriptionUsed * 100 / $plan['transcriptionMinutes'])) : 0,
            ],
        ];
    }
}
