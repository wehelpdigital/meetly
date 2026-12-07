<?php

namespace App\Services\Usage;

use App\Models\HourCredit;
use App\Models\MeetMedia;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Meet\LiveKit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * What a user has used and what is left in their plan.
 *
 * Usage cycles are monthly, anchored at the paid plan's start (Free: the
 * account's creation). Nothing is counted into a running total: usage is read
 * from the meetings themselves, so it can never drift.
 *
 *   large-room minutes   SUM(meet_participants.seconds) in LiveKit rooms the user owns
 *   transcription        SUM(meet_recordings.transcribedSeconds) transcribed this cycle
 *   storage              SUM(meet_media.sizeBytes) of the user's library files
 *
 * Hour credits (hour packs, admin grants) are used after the plan's own
 * minutes, oldest-expiring first, and carry over between cycles until they
 * expire. Finished cycles are charged to the credits once ("settled", see
 * settle()); the running cycle is worked out live.
 */
class UsageMeter
{
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the cycle that contains $at */
    public function cycle(User $user, ?CarbonInterface $at = null): array
    {
        $at = CarbonImmutable::instance($at ?? now());
        $anchor = CarbonImmutable::instance(($user->isPaying() && $user->plan_started_at) ? $user->plan_started_at : ($user->created_at ?? $at));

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

    /** Attendee-minutes in the user's large rooms between two moments (by when people joined). */
    public function largeRoomMinutesBetween(User $user, CarbonInterface $from, CarbonInterface $to): int
    {
        $seconds = (int) MeetParticipant::query()
            ->join('meet_rooms', 'meet_rooms.id', '=', 'meet_participants.roomId')
            ->where('meet_rooms.usersId', $user->id)
            ->where('meet_participants.engine', 'livekit')
            ->where('meet_participants.joinedAt', '>=', $from)
            ->where('meet_participants.joinedAt', '<', $to)
            ->sum('meet_participants.seconds');

        return (int) ceil($seconds / 60);
    }

    /**
     * The large-room picture for the running cycle:
     * {used, cap, overage, creditLeft, left, allowance (cap + credits), periodStart, periodEnd} (minutes).
     */
    public function largeRoom(User $user): array
    {
        $this->settle($user);

        [$start, $end] = $this->cycle($user);
        $cap = (int) $user->currentPlan()['largeRoomMinutes'];
        $used = $this->largeRoomMinutesBetween($user, $start, $end);
        $overage = max(0, $used - $cap);

        $creditTotal = (int) HourCredit::query()
            ->where('user_id', $user->id)
            ->where('expires_at', '>', now())
            ->sum(DB::raw('minutes - used_minutes'));
        $creditUsedNow = min($overage, max(0, $creditTotal));
        $creditLeft = max(0, $creditTotal - $creditUsedNow);

        return [
            'used' => $used,
            'cap' => $cap,
            'overage' => $overage,
            'creditLeft' => $creditLeft,
            'left' => max(0, $cap - $used) + $creditLeft,
            'allowance' => $cap + max(0, $creditTotal),
            'periodStart' => $start,
            'periodEnd' => $end,
        ];
    }

    public function largeRoomMinutesLeft(User $user): int
    {
        return $this->largeRoom($user)['left'];
    }

    /**
     * Charge every finished cycle's overage to the hour credits (once), so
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
            $cursor = $from;
            $guard = 0;
            while ($cursor->lessThan($currentStart) && $guard++ < 36) {
                [$start, $end] = $this->cycle($user, $cursor);
                $end = $end->greaterThan($currentStart) ? $currentStart : $end;
                $overage = max(0, $this->largeRoomMinutesBetween($user, $start, $end) - $cap);

                $credits = HourCredit::query()
                    ->where('user_id', $user->id)
                    ->where('created_at', '<', $end)
                    ->where('expires_at', '>', $start)
                    ->whereColumn('used_minutes', '<', 'minutes')
                    ->orderBy('expires_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($credits as $credit) {
                    if ($overage <= 0) {
                        break;
                    }
                    $take = min($overage, $credit->minutes - $credit->used_minutes);
                    $credit->increment('used_minutes', $take);
                    $overage -= $take;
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

    public function storageCapBytes(User $user): int
    {
        return (int) $user->currentPlan()['storageMb'] * 1024 * 1024;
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

    /** Everything the dashboard and billing pages show, in one array. */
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
            'storage' => ['used' => $storageUsed, 'cap' => $storageCap, 'percent' => $storageCap > 0 ? min(100, (int) round($storageUsed * 100 / $storageCap)) : 0],
            'transcription' => [
                'used' => $transcriptionUsed,
                'cap' => (int) $plan['transcriptionMinutes'],
                'percent' => $plan['transcriptionMinutes'] > 0 ? min(100, (int) round($transcriptionUsed * 100 / $plan['transcriptionMinutes'])) : 0,
            ],
        ];
    }
}
