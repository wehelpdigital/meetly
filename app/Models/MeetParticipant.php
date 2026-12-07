<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's visit to a room (a guest by link, or the signed-in owner).
 * The browser proves who it is with a secret it got at join time; only its
 * sha256 is stored. `seconds` = time actually in the room (large-room billing).
 */
class MeetParticipant extends MeetModel
{
    protected $table = 'meet_participants';

    /** Seconds without a poll after which someone counts as gone. */
    public const GONE_AFTER = 25;

    protected $fillable = [
        'roomId', 'sessionId', 'engine', 'peerId', 'secretHash', 'usersId', 'name', 'headline', 'role', 'status', 'meta',
        'ip', 'userAgent', 'joinedAt', 'lastSeenAt', 'leftAt', 'seconds',
    ];

    protected $hidden = ['secretHash'];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'sessionId' => 'integer',
            'usersId' => 'integer',
            'meta' => 'array',
            'joinedAt' => 'datetime',
            'lastSeenAt' => 'datetime',
            'leftAt' => 'datetime',
            'seconds' => 'integer',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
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
