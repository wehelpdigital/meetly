<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A moment of a recording worth a reel: found by AI or marked by hand. */
class MeetClip extends MeetModel
{
    protected $table = 'meet_clips';

    protected $fillable = [
        'recordingId', 'usersId', 'startSec', 'endSec', 'title', 'hook', 'caption', 'hashtags', 'score', 'reason',
        'source', 'status', 'mediaId', 'delete_status',
    ];

    protected function casts(): array
    {
        return [
            'recordingId' => 'integer',
            'usersId' => 'integer',
            'startSec' => 'float',
            'endSec' => 'float',
            'score' => 'integer',
            'mediaId' => 'integer',
        ];
    }

    public function recording(): BelongsTo
    {
        return $this->belongsTo(MeetRecording::class, 'recordingId');
    }
}
