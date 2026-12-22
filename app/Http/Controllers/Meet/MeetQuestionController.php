<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\AuthenticatesMeetPeer;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetParticipant;
use App\Models\MeetQuestion;
use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Questions for the hosts (Q&A, apart from the chat; /api/meet/v1, no login:
 * X-Meet-Peer + X-Meet-Secret). Nobody votes on them: the hosts read them and
 * pick the one to show on the screen (the room's stage JSON `qa`, set by the
 * host's page: meet-polls.js).
 *
 *   ask        anyone in the room, guests while settings.guestsAsk: {body} (500 characters); action mine:
 *              my own questions of this run and how they stand
 *   questions  hosts and co-hosts. action = list (the newest 200: new ones first) | show {id} (the one on the
 *              screen; any other comes off) | hide | answered {id} | dismiss {id} | reopen {id}
 */
class MeetQuestionController extends Controller
{
    use AuthenticatesMeetPeer;
    use JsonEnvelope;

    /** Longest question. */
    public const MAX_CHARS = 500;

    /** Questions one person may ask in one run of the room. */
    public const MAX_EACH = 20;

    public function ask(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        if ($request->input('action') === 'mine') {
            return $this->ok(['questions' => $this->mine($room, $p)]);
        }
        if (! $p->isHost() && ! $room->settingsArray()['guestsAsk']) {
            return $this->fail('The host turned questions off for now.', 403);
        }
        $raw = $request->input('body');
        if (is_string($raw) && mb_strlen($raw) > self::MAX_CHARS) {
            return $this->fail('A question can be '.self::MAX_CHARS.' characters at most.', 413);
        }
        $body = MeetRooms::clean($raw, self::MAX_CHARS, true);
        if ($body === '') {
            return $this->fail('Type your question first.');
        }
        $session = MeetSessions::current($room)?->id;
        $asked = MeetQuestion::where('participantId', $p->id)->where('roomId', $room->id)->where('sessionId', $session)->count();
        if ($asked >= self::MAX_EACH) {
            return $this->fail('You asked '.self::MAX_EACH.' questions already. Give the hosts a moment to catch up.', 429);
        }
        MeetQuestion::create([
            'roomId' => $room->id,
            'sessionId' => $session,
            'participantId' => $p->id,
            'peerId' => $p->peerId,
            'name' => (string) $p->name,
            'body' => $body,
            'status' => 'new',
        ]);

        return $this->ok(['questions' => $this->mine($room, $p)], 'Your question was sent to the hosts.');
    }

    public function questions(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        if (! $p->isHost()) {
            return $this->fail('Only the host and co-hosts see the questions.', 403);
        }
        $action = (string) $request->input('action', 'list');
        if ($action === 'hide') {
            MeetQuestion::where('roomId', $room->id)->whereNotNull('shownAt')->update(['shownAt' => null]);

            return $this->ok($this->listFor($room));
        }
        if ($action !== 'list') {
            $q = MeetQuestion::where('roomId', $room->id)->find((int) $request->input('id'));
            if (! $q) {
                return $this->fail('That question is not in this meeting.', 404);
            }
            switch ($action) {
                case 'show':
                    MeetQuestion::where('roomId', $room->id)->whereNotNull('shownAt')->whereKeyNot($q->id)->update(['shownAt' => null]);
                    $q->forceFill(['shownAt' => now(), 'status' => $q->status === 'dismissed' ? 'new' : $q->status])->save();
                    break;
                case 'answered':
                    $q->forceFill(['status' => 'answered', 'answeredAt' => now()])->save();
                    break;
                case 'dismiss':
                    $q->forceFill(['status' => 'dismissed', 'shownAt' => null])->save();
                    break;
                case 'reopen':
                    $q->forceFill(['status' => 'new', 'answeredAt' => null])->save();
                    break;
                default:
                    return $this->fail('Unknown action.');
            }

            return $this->ok(['question' => $q->toClient()] + $this->listFor($room));
        }

        return $this->ok($this->listFor($room));
    }

    /**
     * @return array{questions: list<array<string, mixed>>, waiting: int}
     */
    private function listFor(MeetRoom $room): array
    {
        $list = MeetQuestion::where('roomId', $room->id)
            ->orderByRaw("case when status = 'new' then 0 when status = 'answered' then 1 else 2 end")
            ->orderBy('id')->limit(200)->get();

        return [
            'questions' => $list->map->toClient()->values()->all(),
            'waiting' => MeetQuestion::where('roomId', $room->id)->where('status', 'new')->count(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mine(MeetRoom $room, MeetParticipant $p): array
    {
        return MeetQuestion::where('roomId', $room->id)->where('participantId', $p->id)->orderBy('id')->limit(self::MAX_EACH * 2)->get()
            ->map->toClient()->values()->all();
    }
}
