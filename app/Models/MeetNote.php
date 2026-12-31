<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The AI notes of one run of a meeting (App\Services\Meet\MeetNotes): notes is what the AI wrote
 * ({title, summary, topics: [{title, points}], decisions, actions: [{task, who, when}], questions}),
 * parts the notes of each part of a long meeting on the way to them; minutes the minutes of talk they
 * cover and creditsUsed the AI credits they took (making them again for the same talk costs nothing).
 * status: none (not made yet) | ready | failed.
 */
class MeetNote extends MeetModel
{
    protected $table = 'meet_notes';

    protected $fillable = ['roomId', 'sessionId', 'usersId', 'lang', 'status', 'notes', 'parts', 'runId', 'minutes', 'creditsUsed', 'madeAt'];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'sessionId' => 'integer',
            'usersId' => 'integer',
            'notes' => 'array',
            'parts' => 'array',
            'runId' => 'integer',
            'minutes' => 'integer',
            'creditsUsed' => 'integer',
            'madeAt' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MeetSession::class, 'sessionId');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }
}
