<?php

namespace App\Models;

use Database\Factories\MeetPollVoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone's answer to a poll: the option numbers they picked (from 0), and for
 * a quiz whether that was right. One per person per poll.
 */
class MeetPollVote extends MeetModel
{
    /** @use HasFactory<MeetPollVoteFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'meet_poll_votes';

    protected $fillable = ['pollId', 'roomId', 'participantId', 'peerId', 'name', 'choices', 'correct'];

    protected function casts(): array
    {
        return [
            'pollId' => 'integer',
            'roomId' => 'integer',
            'participantId' => 'integer',
            'choices' => 'array',
            'correct' => 'boolean',
        ];
    }

    public function poll(): BelongsTo
    {
        return $this->belongsTo(MeetPoll::class, 'pollId');
    }
}
