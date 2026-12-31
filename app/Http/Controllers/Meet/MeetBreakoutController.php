<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\AuthenticatesMeetPeer;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Services\Meet\MeetBreakouts;
use App\Services\Meet\MeetRooms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Breakout rooms (/api/meet/v1/breakout, no login: X-Meet-Peer + X-Meet-Secret). A meeting only:
 * a webinar has none.
 *
 *   hosts and co-hosts   action = save {rooms: [names], assign: {peerId: room id}, choose, back, minutes, countdown}
 *                        (while they are not open) | open | close (with the countdown; again: at once) |
 *                        move {peerId, room} ('' : the main room) | broadcast {body} (a message to every
 *                        room) | helped {peerId} | discard (a draft)
 *   anyone               action = pick {room} (when people choose their room) | back (to the main room, when
 *                        allowed; hosts always) | help (ask a host to come)
 *
 * Every answer is {breakout} as this person's page sees it (MeetBreakouts::forClient).
 */
class MeetBreakoutController extends Controller
{
    use AuthenticatesMeetPeer;
    use JsonEnvelope;

    private const HOST_ACTIONS = ['save', 'open', 'close', 'move', 'broadcast', 'helped', 'discard'];

    public function __invoke(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        if ($room->isWebinar()) {
            return $this->fail('Breakout rooms are for meetings.', 403);
        }
        $action = is_string($request->input('action')) ? $request->input('action') : '';
        if (in_array($action, self::HOST_ACTIONS, true) && ! $p->isHost()) {
            return $this->fail('Only the host and co-hosts can do that.', 403);
        }

        $error = DB::transaction(function () use ($request, $room, $p, $action): ?JsonResponse {
            $locked = MeetRoom::whereKey($room->id)->lockForUpdate()->first();
            $now = MeetRooms::nowMs();
            $b = MeetBreakouts::current($locked, $now);
            $open = MeetBreakouts::isOpen($b);

            switch ($action) {
                case 'save':
                    if ($open) {
                        return $this->fail('The rooms are open. Close them first, or move people one by one.', 409);
                    }
                    $b = MeetBreakouts::draft((array) $request->input('breakout', []), $b);
                    break;

                case 'open':
                    if ($b === null) {
                        return $this->fail('Set up the rooms first.');
                    }
                    if ($open) {
                        return $this->fail('The rooms are open already.', 409);
                    }
                    $b = MeetBreakouts::open($b, $now);
                    MeetRooms::system($room->id, 'Breakout rooms are open');
                    break;

                case 'close':
                    if (! $open) {
                        return $this->fail('The rooms are not open.', 409);
                    }
                    $b = MeetBreakouts::close($b, $now);
                    break;

                case 'move':
                    if ($b === null) {
                        return $this->fail('Set up the rooms first.');
                    }
                    $target = $this->person($room, $request->input('peerId'));
                    if (! $target) {
                        return $this->fail('That person is not in this meeting.', 404);
                    }
                    $to = is_string($request->input('room')) ? $request->input('room') : '';
                    if ($to !== '' && ! MeetBreakouts::hasRoom($b, $to)) {
                        return $this->fail('There is no such room.', 404);
                    }
                    $b = MeetBreakouts::move($b, (string) $target->peerId, $to);
                    break;

                case 'broadcast':
                    if (! $open) {
                        return $this->fail('Open the rooms first.', 409);
                    }
                    $body = MeetRooms::clean($request->input('body'), 500, true);
                    if ($body === '') {
                        return $this->fail('Type the message first.');
                    }
                    MeetMessage::create([
                        'roomId' => $room->id,
                        'participantId' => $p->id,
                        'peerId' => $p->peerId,
                        'name' => $p->name,
                        'body' => $body,
                        'kind' => 'broadcast',
                        'grp' => MeetBreakouts::EVERY_ROOM,
                        'delete_status' => 'active',
                    ]);

                    return null;

                case 'helped':
                    if ($b === null) {
                        return null;
                    }
                    $b = MeetBreakouts::helped($b, (string) $request->input('peerId'));
                    break;

                case 'discard':
                    if ($open) {
                        return $this->fail('The rooms are open. Close them first.', 409);
                    }
                    $b = null;
                    break;

                case 'pick':
                    if (! $open || empty($b['choose'])) {
                        return $this->fail('The host chooses the rooms in this meeting.', 403);
                    }
                    $to = is_string($request->input('room')) ? $request->input('room') : '';
                    if (! MeetBreakouts::hasRoom($b, $to)) {
                        return $this->fail('There is no such room.', 404);
                    }
                    $b = MeetBreakouts::move($b, (string) $p->peerId, $to);
                    break;

                case 'back':
                    if (! $open) {
                        return null;
                    }
                    if (! $p->isHost() && empty($b['back'])) {
                        return $this->fail('The host brings everyone back when the rooms close.', 403);
                    }
                    $b = MeetBreakouts::move($b, (string) $p->peerId, '');
                    break;

                case 'help':
                    if (! $open || MeetBreakouts::groupOf($b, (string) $p->peerId) === '') {
                        return $this->fail('Ask for help from a breakout room.', 409);
                    }
                    $b = MeetBreakouts::askHelp($b, $p, $now);
                    break;

                default:
                    return $this->fail('Unknown action.');
            }
            MeetBreakouts::save($locked, $b);

            return null;
        });
        if ($error) {
            return $error;
        }

        $fresh = MeetRoom::whereKey($room->id)->first();

        return $this->ok(['breakout' => MeetBreakouts::forClient($fresh, $p)], $action === 'help' ? 'The hosts were asked to come to your room.' : 'Done');
    }

    /** Someone in the meeting now, by their peer id. */
    private function person(MeetRoom $room, mixed $peerId): ?MeetParticipant
    {
        return is_string($peerId) && $peerId !== '' && strlen($peerId) <= 36
            ? MeetParticipant::inRoom($room->id)->present()->where('peerId', $peerId)->first()
            : null;
    }
}
