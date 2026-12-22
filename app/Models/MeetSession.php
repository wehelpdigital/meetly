<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One live run of a room: from the first person in to the last one out (or the plan's time cap).
 *
 *   engine     p2p, or watch once a webinar spent webinar time (its audience watches the broadcast)
 *   endReason  host | empty | time | webinarTime (the owner's ran out) | credits, hours (before webinar time)
 *   graceAt    when the owner's webinar time reached 0 while it was being spent; the run ends 5 minutes later
 *
 * What the run used (App\Services\Meet\MeetMeter):
 *   countedSeconds  two or more people in, on a plan with a monthly limit: off the owner's free minutes
 *   webinarSeconds  an audience bigger than the plan's size watched: off the owner's webinar time
 *   chargedMinutes  the whole minutes of webinarSeconds already taken off their balance
 *   meteredAt       up to when the two were counted; null while nothing is being counted
 *
 * A webinar's broadcast to its audience (App\Services\Meet\WebinarCast):
 *   castKey, castState (soon | live | paused | ended), castTake, castPeer, castStartedAt, castEndedAt, castPurgedAt
 *   castWrittenAt, castDueAt: a pre-recorded webinar's feed, which the server writes (App\Services\Meet\RecordedWebinars)
 *
 * certificatesAt: when the certificates of attendance for this run were given (App\Services\Certificates\Certificates).
 */
class MeetSession extends MeetModel
{
    protected $table = 'meet_sessions';

    protected $fillable = ['roomId', 'usersId', 'engine', 'startedAt', 'endsAt', 'endedAt', 'endReason', 'graceAt', 'peakPeople', 'attendeeSeconds',
        'countedSeconds', 'webinarSeconds', 'chargedMinutes', 'meteredAt',
        'castKey', 'castState', 'castTake', 'castPeer', 'castStartedAt', 'castEndedAt', 'castPurgedAt', 'castWrittenAt', 'castDueAt', 'certificatesAt'];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'usersId' => 'integer',
            'startedAt' => 'datetime',
            'endsAt' => 'datetime',
            'endedAt' => 'datetime',
            'graceAt' => 'datetime',
            'peakPeople' => 'integer',
            'attendeeSeconds' => 'integer',
            'countedSeconds' => 'integer',
            'webinarSeconds' => 'integer',
            'chargedMinutes' => 'integer',
            'meteredAt' => 'datetime',
            'castTake' => 'integer',
            'castStartedAt' => 'datetime',
            'castEndedAt' => 'datetime',
            'castPurgedAt' => 'datetime',
            'castWrittenAt' => 'datetime',
            'castDueAt' => 'datetime',
            'certificatesAt' => 'datetime',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MeetParticipant::class, 'sessionId');
    }

    /** Minutes from start to end (or to now while it runs). */
    public function minutes(): int
    {
        $end = $this->endedAt ?? now();

        return (int) max(0, ceil($this->startedAt->diffInSeconds($end, true) / 60));
    }
}
