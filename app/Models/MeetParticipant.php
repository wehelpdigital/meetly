<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's visit to a room (a guest by link, or the signed-in owner).
 * The browser proves who it is with a secret it got at join time; only its
 * sha256 is stored.
 *
 *   seconds         every second this person was in the room (kept up to date on every poll)
 *   livekitSeconds  the seconds credits pay for: those spent while the room ran on LiveKit, and a
 *                   tenth of those spent watching a webinar of more than 10 people
 *   engine          how this visit is connected NOW: p2p | livekit (the room's engine, kept in step
 *                   whenever the room switches: MeetRooms::balanceEngine), or watch: a webinar's
 *                   audience, whose page plays the broadcast and asks the server only every half
 *                   minute, so it counts as present for longer (WATCHER_GONE_AFTER).
 *   stage           webinars: audience | next (the stage was full: their seat comes) | invited | on
 *   handAt          when this person raised a hand (null: hand down)
 *   stageAt         since when they are next, invited or on the stage
 *   viaHand         they got there by raising a hand (not because a host asked them first)
 *   registrationId  the join form they filled in (meet_registrations), when the room has one
 */
class MeetParticipant extends MeetModel
{
    protected $table = 'meet_participants';

    /** Seconds without a poll after which someone counts as gone. */
    public const GONE_AFTER = 25;

    /** The same for a webinar's audience, whose page asks about every 30 seconds (a hidden tab: every minute). */
    public const WATCHER_GONE_AFTER = 100;

    public const STAGES = ['audience', 'next', 'invited', 'on'];

    protected $fillable = [
        'roomId', 'sessionId', 'engine', 'peerId', 'secretHash', 'usersId', 'registrationId', 'name', 'headline', 'role', 'stage', 'handAt', 'stageAt', 'viaHand',
        'status', 'meta', 'ip', 'userAgent', 'joinedAt', 'lastSeenAt', 'leftAt', 'seconds', 'livekitSeconds',
    ];

    protected $hidden = ['secretHash'];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'sessionId' => 'integer',
            'usersId' => 'integer',
            'registrationId' => 'integer',
            'meta' => 'array',
            'joinedAt' => 'datetime',
            'lastSeenAt' => 'datetime',
            'leftAt' => 'datetime',
            'handAt' => 'datetime',
            'stageAt' => 'datetime',
            'viaHand' => 'boolean',
            'seconds' => 'integer',
            'livekitSeconds' => 'integer',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(MeetRegistration::class, 'registrationId');
    }

    public function scopeInRoom(Builder $query, int $roomId): Builder
    {
        return $query->where('roomId', $roomId);
    }

    /** In the room and seen lately. */
    public function scopePresent(Builder $query): Builder
    {
        return $query->where('status', 'in')->seenLately();
    }

    /** Their page asked the server lately enough to count as here (a webinar's audience asks less often). */
    public function scopeSeenLately(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('lastSeenAt', '>=', now()->subSeconds(self::GONE_AFTER))
            ->orWhere(fn (Builder $w) => $w->where('engine', 'watch')->where('lastSeenAt', '>=', now()->subSeconds(self::WATCHER_GONE_AFTER))));
    }

    /** In a webinar's audience: their page plays the broadcast. */
    public function isWatching(): bool
    {
        return $this->engine === 'watch';
    }

    /** Seconds since they were last seen that count as time in the room (at most the gap they may be away for). */
    public function secondsSinceSeen(): int
    {
        $gap = $this->lastSeenAt ? now()->getTimestamp() - $this->lastSeenAt->getTimestamp() : 0;

        return (int) min(max(0, $gap), $this->isWatching() ? self::WATCHER_GONE_AFTER : self::GONE_AFTER);
    }

    public function isHost(): bool
    {
        return in_array($this->role, ['host', 'cohost'], true);
    }

    public function checkSecret(string $secret): bool
    {
        return $secret !== '' && hash_equals($this->secretHash, hash('sha256', $secret));
    }
}
