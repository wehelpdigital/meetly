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
 *   livekitSeconds  the seconds of those spent while the room ran on LiveKit: what credits pay for
 *   engine          the engine this visit is connected through NOW (p2p | livekit): set from the
 *                   room's engine when the person comes in and kept in step whenever the room
 *                   switches while they are in or waiting (MeetRooms::balanceEngine). It is not a
 *                   billing flag any more: a visit that ever ran on LiveKit has livekitSeconds > 0.
 *   stage           webinars: audience | invited | on (see the 2026_12_08 webinar migration)
 *   handAt          when this person raised a hand (null: hand down)
 *   registrationId  the join form they filled in (meet_registrations), when the room has one
 */
class MeetParticipant extends MeetModel
{
    protected $table = 'meet_participants';

    /** Seconds without a poll after which someone counts as gone. */
    public const GONE_AFTER = 25;

    public const STAGES = ['audience', 'invited', 'on'];

    protected $fillable = [
        'roomId', 'sessionId', 'engine', 'peerId', 'secretHash', 'usersId', 'registrationId', 'name', 'headline', 'role', 'stage', 'handAt',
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
        return $query->where('status', 'in')->where('lastSeenAt', '>=', now()->subSeconds(self::GONE_AFTER));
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
