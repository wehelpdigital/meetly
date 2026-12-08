<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;

/**
 * Rooms while they run on LiveKit (more than 10 people): the LiveKit room each
 * live session uses, a participant's access token, and the server-side calls
 * the host's controls need (end for everyone, remove someone, who may publish).
 *
 * One LiveKit room per session ("meetly-{roomId}-{sessionId}"), so people
 * from an earlier run of the same link never linger in a new one. A room that
 * goes back to peer-to-peer and grows again in the same session reuses it.
 *
 * Grants (https://docs.livekit.io/home/get-started/authentication/): everyone
 * may subscribe and send data messages (chat, reactions); publishing (mic,
 * camera, screen) follows MeetRooms::canPublish, so a webinar's audience
 * gets canPublish=false and inviting someone to the stage (or opening the
 * floor) updates them through RoomService UpdateParticipant. The host also
 * gets roomAdmin. The identity is the participant's peerId, so the browser can
 * match LiveKit participants with the people list from the poll.
 */
final class LiveKitRooms
{
    public static function name(MeetRoom $room): ?string
    {
        return $room->sessionId ? 'meetly-'.$room->id.'-'.$room->sessionId : null;
    }

    /**
     * What the browser needs to connect: {url, token, room, identity, canPublish}.
     *
     * @return array{url: string, token: string, room: string, identity: string, canPublish: bool}|null null without a live session
     */
    public static function access(MeetRoom $room, MeetParticipant $p): ?array
    {
        $name = self::name($room);
        if (! $name) {
            return null;
        }
        $canPublish = MeetRooms::canPublish($room, $p);
        $grant = $p->role === 'host' ? ['roomAdmin' => true] : [];
        if (! $canPublish) {
            $grant['canPublish'] = false;
        }

        return [
            'url' => app(LiveKit::class)->url(),
            'token' => app(LiveKit::class)->token($name, $p->peerId, $p->name, $grant, ['role' => $p->role]),
            'room' => $name,
            'identity' => $p->peerId,
            'canPublish' => $canPublish,
        ];
    }

    /** Everyone is disconnected from LiveKit (the meeting ended, or the room went back to peer-to-peer). */
    public static function end(MeetRoom $room): void
    {
        $name = self::name($room);
        $lk = app(LiveKit::class);
        if ($name && $lk->configured()) {
            $lk->roomService('DeleteRoom', ['room' => $name]);
        }
    }

    /** One person is disconnected from LiveKit (removed by a host). */
    public static function remove(MeetRoom $room, MeetParticipant $p): void
    {
        $name = self::name($room);
        $lk = app(LiveKit::class);
        if ($name && $lk->configured()) {
            $lk->roomService('RemoveParticipant', ['room' => $name, 'identity' => $p->peerId]);
        }
    }

    /**
     * Tells LiveKit what each of these people may do now (after an invite to
     * the stage, back to the audience, a co-host change or the open floor), when
     * the room runs on LiveKit. UpdateParticipant replaces the whole permission,
     * so subscribing and data messages are always sent along.
     *
     * @param  iterable<MeetParticipant>  $people
     */
    public static function syncPermissions(MeetRoom $room, iterable $people): void
    {
        $name = self::name($room);
        $lk = app(LiveKit::class);
        if (! $room->isLarge() || ! $name || ! $lk->configured()) {
            return;
        }
        foreach ($people as $p) {
            if ($p->status !== 'in') {
                continue;
            }
            $lk->roomService('UpdateParticipant', [
                'room' => $name,
                'identity' => $p->peerId,
                'permission' => [
                    'canSubscribe' => true,
                    'canPublish' => MeetRooms::canPublish($room, $p),
                    'canPublishData' => true,
                ],
            ]);
        }
    }
}
