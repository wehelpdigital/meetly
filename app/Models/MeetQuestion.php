<?php

namespace App\Models;

use Database\Factories\MeetQuestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * A question someone asked the hosts (Q&A, apart from the chat): new,
 * answered or dismissed. The host shows one at a time on the screen
 * (`shownAt`); nobody votes on them.
 */
class MeetQuestion extends MeetModel
{
    /** @use HasFactory<MeetQuestionFactory> */
    use HasFactory;

    /** What a question can be. */
    public const STATUSES = ['new', 'answered', 'dismissed'];

    protected $table = 'meet_questions';

    protected $fillable = ['roomId', 'sessionId', 'participantId', 'peerId', 'name', 'body', 'status', 'shownAt', 'answeredAt'];

    protected function casts(): array
    {
        return [
            'roomId' => 'integer',
            'sessionId' => 'integer',
            'participantId' => 'integer',
            'shownAt' => 'datetime',
            'answeredAt' => 'datetime',
        ];
    }

    /**
     * What the host's list and the asker see: {id, name, body, status, shown, at}.
     *
     * @return array{id: int, name: string, body: string, status: string, shown: bool, at: ?int}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'body' => (string) $this->body,
            'status' => (string) $this->status,
            'shown' => $this->shownAt !== null,
            'at' => $this->created_at?->getTimestampMs(),
        ];
    }
}
