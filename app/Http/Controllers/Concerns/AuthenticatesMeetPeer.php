<?php

namespace App\Http\Controllers\Concerns;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Who is calling from a room's page (no login): X-Meet-Peer + X-Meet-Secret,
 * as the join answer gave them. Needs JsonEnvelope.
 */
trait AuthenticatesMeetPeer
{
    /**
     * [the participant, their room], or [null, the error to answer with]: not joined, the room removed, or not
     * (or no longer) in it.
     *
     * @return array{0: MeetParticipant, 1: MeetRoom}|array{0: null, 1: JsonResponse}
     */
    private function peer(Request $request): array
    {
        $peerId = (string) $request->header('X-Meet-Peer', '');
        $secret = (string) $request->header('X-Meet-Secret', '');
        $p = ($peerId === '' || $secret === '' || strlen($peerId) > 36 || strlen($secret) > 200) ? null : MeetParticipant::where('peerId', $peerId)->first();
        if (! $p || ! $p->checkSecret($secret)) {
            return [null, $this->fail('Join the meeting first.', 401)];
        }
        $room = MeetRoom::whereKey($p->roomId)->first(['id', 'usersId', 'code', 'title', 'mode', 'settings', 'status', 'sessionId', 'delete_status', 'breakout', 'notesAt', 'notesLang']);
        if (! $room || $room->delete_status !== 'active') {
            return [null, $this->fail('This meeting was removed.', 410)];
        }
        if ($p->status !== 'in') {
            return [null, $this->fail($p->status === 'waiting' ? 'Wait until the host lets you in.' : 'You are not in the meeting any more.', 403)];
        }

        return [$p, $room];
    }
}
