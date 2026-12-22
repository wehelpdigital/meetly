<?php

namespace App\Models;

use Database\Factories\MeetPollFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A poll or quiz in a room (App\Services\Meet\MeetPolls). A draft is prepared
 * ahead (on the meeting's page or in the room); launched it is open and people
 * answer (one answer each); closed it keeps its results for the report. A quiz
 * has `correct` (option numbers from 0) and `revealedAt` once the host showed
 * the right answer. `seconds` is its time limit (null: until the host closes it).
 * `hostsAnswer`: the hosts and co-hosts answer it too (otherwise only the guests).
 */
class MeetPoll extends MeetModel
{
    /** @use HasFactory<MeetPollFactory> */
    use HasFactory;

    protected $table = 'meet_polls';

    protected $fillable = [
        'roomId', 'usersId', 'sessionId', 'question', 'options', 'multi', 'quiz', 'hostsAnswer', 'correct', 'seconds', 'status', 'position',
        'openedAt', 'closedAt', 'revealedAt', 'delete_status',
    ];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'usersId' => 'integer',
            'sessionId' => 'integer',
            'options' => 'array',
            'multi' => 'boolean',
            'quiz' => 'boolean',
            'hostsAnswer' => 'boolean',
            'correct' => 'array',
            'seconds' => 'integer',
            'position' => 'integer',
            'openedAt' => 'datetime',
            'closedAt' => 'datetime',
            'revealedAt' => 'datetime',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(MeetPollVote::class, 'pollId');
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** When answers stop being taken (a time limit), or null. */
    public function endsAt(): ?Carbon
    {
        return $this->seconds && $this->openedAt ? $this->openedAt->copy()->addSeconds($this->seconds) : null;
    }
}
