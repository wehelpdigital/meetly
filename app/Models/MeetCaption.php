<?php

namespace App\Models;

/**
 * A line someone said, written down by their own browser while a host had the AI notes on (unix ms
 * times; sessionId: the run of the room it was said in). App\Services\Meet\MeetNotes makes the notes from them.
 */
class MeetCaption extends MeetModel
{
    protected $table = 'meet_captions';

    public const UPDATED_AT = null;

    protected $fillable = ['roomId', 'sessionId', 'participantId', 'peerId', 'name', 'text', 'startMs', 'endMs', 'lang'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'sessionId' => 'integer', 'participantId' => 'integer', 'startMs' => 'integer', 'endMs' => 'integer'];
    }
}
