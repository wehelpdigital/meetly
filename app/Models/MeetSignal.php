<?php

namespace App\Models;

/** A WebRTC offer/answer/ICE candidate or an event between browsers (short-lived; pruned by meet:prune). */
class MeetSignal extends MeetModel
{
    protected $table = 'meet_signals';

    public $timestamps = false;

    protected $fillable = ['roomId', 'fromPeer', 'toPeer', 'kind', 'payload', 'createdAt'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'createdAt' => 'datetime'];
    }
}
