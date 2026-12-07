<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;

/**
 * Large rooms on LiveKit (the SFU): the LiveKit room each live session uses,
 * a participant's access token, and the server-side calls the host's
 * controls need (end for everyone, remove someone).
 *
 * One LiveKit room per session ("meetly-{roomId}-{sessionId}"), so people
 * from an earlier run of the same link never linger in a new one.
 *
 * Grants (https://docs.livekit.io/home/get-started/authentication/): everyone
 * may publish, subscribe and send data messages; the host also gets
 * roomAdmin. The identity is the participant's peerId, so the browser can
 * match LiveKit participants with the people list from the poll.
 */
final class LiveKitRooms
{
    public static function name(MeetRoom $room): ?string
    {
        return $room->sessionId ? 'meetly-'.$room->id.'-'.$room->sessionId : null;
    }

    /**
     * What the browser needs to connect: {url, token, room, identity}.
     *
     * @return array{url: string, token: string, room: string, identity: string}|null null without a live session
     */
    public static function access(MeetRoom $room, MeetParticipant $p): ?array
    {
        $name = self::name($room);
        if (! $name) {
            return null;
        }
        $grant = $p->role === 'host' ? ['roomAdmin' => true] : [];

        return [
            'url' => app(LiveKit::class)->url(),
            'token' => app(LiveKit::class)->token($name, $p->peerId, $p->name, $grant, ['role' => $p->role]),
            'room' => $name,
            'identity' => $p->peerId,
        ];
    }

    /** Everyone is disconnected from the SFU (the meeting ended). */
    public static function end(MeetRoom $room): void
    {
        $name = self::name($room);
        $lk = app(LiveKit::class);
        if ($name && $lk->configured()) {
            $lk->roomService('DeleteRoom', ['room' => $name]);
        }
    }

    /** One person is disconnected from the SFU (removed by a host). */
    public static function remove(MeetRoom $room, MeetParticipant $p): void
    {
        $name = self::name($room);
        $lk = app(LiveKit::class);
        if ($name && $lk->configured()) {
            $lk->roomService('RemoveParticipant', ['room' => $name, 'identity' => $p->peerId]);
        }
    }
}
