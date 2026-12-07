<?php

namespace App\Models;

/** A live caption line a browser made of its own speaker (unix ms times). */
class MeetCaption extends MeetModel
{
    protected $table = 'meet_captions';

    public const UPDATED_AT = null;

    protected $fillable = ['roomId', 'participantId', 'peerId', 'name', 'text', 'startMs', 'endMs', 'lang'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'participantId' => 'integer', 'startMs' => 'integer', 'endMs' => 'integer'];
    }
}
