<?php

namespace App\Models;

/**
 * One op on a room's whiteboard (see the 2026_12_08 collab migration):
 * stroke {c colour, w width as a share of the board's width, t pen|hl|eraser,
 * p flat list of x,y points from 0 to 10000}, undo (g: the pen-down taken
 * back) or clear. Ops are sent to the browsers in id order.
 */
class MeetBoardOp extends MeetModel
{
    protected $table = 'meet_board_ops';

    public $timestamps = false;

    public const KINDS = ['stroke', 'undo', 'clear'];

    protected $fillable = ['roomId', 'uid', 'g', 'peerId', 'kind', 'data', 'createdAt'];

    protected function casts(): array
    {
        return ['roomId' => 'integer', 'createdAt' => 'datetime'];
    }

    /**
     * What the browsers get: {id, uid, g, peer, kind, data}.
     *
     * @return array{id: int, uid: string, g: ?string, peer: ?string, kind: string, data: mixed}
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'uid' => (string) $this->uid,
            'g' => $this->g,
            'peer' => $this->peerId,
            'kind' => (string) $this->kind,
            'data' => $this->data !== null && $this->data !== '' ? json_decode($this->data, true) : null,
        ];
    }
}
