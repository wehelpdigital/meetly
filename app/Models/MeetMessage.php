<?php

namespace App\Models;

/** A chat message in a room. */
class MeetMessage extends MeetModel
{
    protected $table = 'meet_messages';

    protected $fillable = ['roomId', 'participantId', 'peerId', 'name', 'body', 'kind', 'uid', 'delete_status'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'participantId' => 'integer'];
    }

    public function toClient(): array
    {
        return [
            'id' => $this->id,
            'uid' => $this->uid,
            'peerId' => $this->peerId,
            'name' => $this->name,
            'body' => $this->body,
            'kind' => $this->kind,
            'at' => $this->created_at?->getTimestampMs(),
        ];
    }
}
