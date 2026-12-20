<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A webinar's stage: the 10 people who may talk (hosts, co-hosts and guests
 * brought up from the audience), and the line for the next ones.
 *
 * A guest's place (meet_participants.stage):
 *
 *   audience  watching the broadcast; a raised hand (handAt) asks to come up
 *   next      a host said yes while the stage was full: the next free seat is theirs
 *   invited   a seat is kept for them and their page asks them to come up
 *   on        on the stage: connected to the others there, may talk, show a camera and share a screen
 *
 * The line moves by itself (fill(), on every host's poll and whenever a seat
 * frees up): an invite nobody answered for 45 seconds goes to the next in
 * line, whoever is "next" gets a free seat, and with settings.autoStage
 * raised hands follow in the order they went up. The owner's page sends
 * people who came up by raising a hand back when they are quiet for a while
 * and others wait (meet-webinar.js).
 */
final class WebinarStage
{
    /** People who may talk at once, hosts and co-hosts included. */
    public const SEATS = 10;

    /** How long an invited person has to answer while others wait for a seat. */
    public const ANSWER_SECONDS = 45;

    /**
     * Seats taken, not counting $exceptId: the hosts in the room (the owner's
     * seat is kept while they are away) and the guests on the stage or invited to it.
     */
    public static function taken(int $roomId, ?int $exceptId = null): int
    {
        $roles = MeetParticipant::inRoom($roomId)->present()
            ->where(fn (Builder $q) => $q->where('role', '!=', 'guest')->orWhereIn('stage', ['invited', 'on']))
            ->when($exceptId, fn (Builder $q) => $q->where('id', '!=', $exceptId))
            ->pluck('role');

        return $roles->count() + ($roles->contains('host') ? 0 : 1);
    }

    public static function isFull(int $roomId, ?int $exceptId = null): bool
    {
        return self::taken($roomId, $exceptId) >= self::SEATS;
    }

    /** A host brings $p up: "invited" when there is a seat, else "next" in line for one. */
    public static function bringUp(MeetRoom $room, MeetParticipant $p): string
    {
        return self::locked($room, function () use ($room, $p): string {
            $stage = self::isFull((int) $room->id, $p->id) ? 'next' : 'invited';
            $p->forceFill(['stage' => $stage, 'stageAt' => now(), 'viaHand' => $p->handAt !== null])->save();

            return $stage;
        });
    }

    /** $p said yes to an invite. False (and back to the audience) when the stage filled up meanwhile. */
    public static function comeUp(MeetRoom $room, MeetParticipant $p): bool
    {
        return self::locked($room, function () use ($room, $p): bool {
            if (self::isFull((int) $room->id, $p->id)) {
                self::toAudience($p);

                return false;
            }
            $p->forceFill(['stage' => 'on', 'stageAt' => now(), 'handAt' => null, 'engine' => 'p2p'])->save();

            return true;
        });
    }

    /**
     * Someone who was on the stage is back (a reload): their place is still theirs when they were gone
     * for less than a minute and nobody took the seat.
     */
    public static function keepsPlace(MeetRoom $room, MeetParticipant $p): bool
    {
        return $p->stage === 'on' && $p->leftAt !== null && $p->leftAt->gte(now()->subMinute()) && ! self::isFull((int) $room->id, $p->id);
    }

    /** Back to the audience, hand down: their page plays the broadcast again. */
    public static function toAudience(MeetParticipant $p): void
    {
        $p->forceFill(['stage' => 'audience', 'stageAt' => null, 'handAt' => null, 'viaHand' => false, 'engine' => 'watch'])->save();
    }

    /** Moves the line along (see the class comment). */
    public static function fill(MeetRoom $room): void
    {
        $auto = (bool) $room->settingsArray()['autoStage'];
        if (! self::line($room, $auto)->exists()) {
            return;
        }
        self::locked($room, function () use ($room, $auto): void {
            $waiting = self::line($room, $auto)->get();
            if ($waiting->isEmpty()) {
                return;
            }
            MeetParticipant::inRoom((int) $room->id)->where('role', 'guest')->where('stage', 'invited')
                ->where('stageAt', '<=', now()->subSeconds(self::ANSWER_SECONDS))->get()
                ->each(fn (MeetParticipant $p) => self::toAudience($p));

            $free = self::SEATS - self::taken((int) $room->id);
            $waiting->sortBy(fn (MeetParticipant $p) => [$p->stage === 'next' ? 0 : 1, ($p->stage === 'next' ? $p->stageAt : $p->handAt)?->getTimestampMs() ?? 0, $p->id])
                ->take(max(0, $free))
                ->each(fn (MeetParticipant $p) => $p->forceFill([
                    'stage' => 'invited', 'stageAt' => now(), 'viaHand' => $p->viaHand || $p->handAt !== null,
                ])->save());
        });
    }

    /**
     * Everyone a host sees as waiting or asked: next and invited first, then the raised hands, in order.
     *
     * @return list<array{peerId: string, name: string, headline: string|null, stage: string, hand: int|null}>
     */
    public static function queue(int $roomId): array
    {
        return MeetParticipant::inRoom($roomId)->present()->where('role', 'guest')
            ->where(fn (Builder $q) => $q->whereIn('stage', ['next', 'invited'])
                ->orWhere(fn (Builder $hands) => $hands->where('stage', 'audience')->whereNotNull('handAt')))
            ->orderByRaw("case stage when 'invited' then 0 when 'next' then 1 else 2 end")
            ->orderBy('stageAt')->orderBy('handAt')->orderBy('id')
            ->limit(200)->get(['peerId', 'name', 'headline', 'stage', 'handAt'])
            ->map(fn (MeetParticipant $p) => [
                'peerId' => $p->peerId,
                'name' => $p->name,
                'headline' => $p->headline,
                'stage' => (string) $p->stage,
                'hand' => $p->handAt?->getTimestampMs(),
            ])->all();
    }

    /** Guests a free seat could go to: those who are next, and raised hands when the stage fills itself. */
    private static function line(MeetRoom $room, bool $auto): Builder
    {
        return MeetParticipant::inRoom((int) $room->id)->present()->where('role', 'guest')
            ->where(fn (Builder $q) => $q->where('stage', 'next')
                ->when($auto, fn (Builder $q) => $q->orWhere(fn (Builder $hands) => $hands->where('stage', 'audience')->whereNotNull('handAt'))));
    }

    /**
     * One change to the stage at a time per room, so two of them never take the same last seat.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private static function locked(MeetRoom $room, Closure $change): mixed
    {
        return DB::transaction(function () use ($room, $change) {
            MeetRoom::whereKey($room->id)->lockForUpdate()->value('id');

            return $change();
        });
    }
}
