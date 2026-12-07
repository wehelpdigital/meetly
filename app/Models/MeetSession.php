<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One live run of a room: from the first person in to the last one out (or the plan's time cap). */
class MeetSession extends MeetModel
{
    protected $table = 'meet_sessions';

    protected $fillable = ['roomId', 'usersId', 'engine', 'startedAt', 'endsAt', 'endedAt', 'endReason', 'graceAt', 'peakPeople', 'attendeeSeconds'];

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
