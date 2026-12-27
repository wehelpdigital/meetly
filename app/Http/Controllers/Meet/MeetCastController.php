<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use App\Services\Meet\RecordedWebinars;
use App\Services\Meet\WebinarCast;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * A webinar's broadcast to its audience, for the page that makes it: the
 * owner's (POST /api/meet/v1/cast, X-Meet-Peer + X-Meet-Secret like the
 * room's other live calls; meet-cast.js). The video itself never passes
 * through here: the page puts it in the storage with the addresses it gets.
 *
 *   open              the page is in the webinar: where to put the feed ("starting soon"), and
 *                     whether the webinar was on before, and from which page
 *   start             it starts sending: a new take with the addresses of its first pieces
 *   more {take, from} the addresses of the next pieces (409 once another tab took over)
 *   pause             it stopped sending for now: the audience waits (and spends no webinar time)
 *   clear             after the end: deletes what is left in the storage
 */
class MeetCastController extends Controller
{
    use JsonEnvelope;

    /** The most pieces one take may have: far more than a webinar's longest run. */
    private const MOST_PIECES = 100_000;

    public function __invoke(Request $request): JsonResponse
    {
        $p = MeetParticipant::where('peerId', (string) $request->header('X-Meet-Peer', ''))->first();
        if (! $p || ! $p->checkSecret((string) $request->header('X-Meet-Secret', ''))) {
            return $this->fail('Join the meeting first.', 401);
        }
        if ($p->role !== 'host') {
            return $this->fail('Only the webinar’s owner can do that.', 403);
        }
        $action = $request->input('action');

        try {
            if ($action === 'clear') {
                return $this->clear($p);
            }
            $room = MeetRoom::active()->whereKey($p->roomId)->where('mode', 'webinar')
                ->first(['id', 'usersId', 'sessionId', 'mode', 'scheduledAt', 'webinarKind', 'videoMediaId', 'videoSeconds']);
            $session = $room && $p->status === 'in' ? MeetSessions::current($room) : null;
            if (! $session) {
                return $this->fail('This webinar is not open any more.', 409);
            }
            if (RecordedWebinars::isRecorded($room)) {
                // its audience watches the video itself: the server writes what they read
                return $this->fail('This webinar plays its video by itself: there is nothing to send from this page.', 409);
            }

            return match ($action) {
                'open' => $this->open($session, $p),
                'start' => $this->ok(WebinarCast::start($session, $p->peerId) + ['now' => MeetRooms::nowMs()]),
                'more' => $this->more($request, $session, $p),
                'pause' => $this->pause($session, $p),
                default => $this->fail('Unknown action.'),
            };
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'LemonJuice could not get the broadcast ready. Try again in a moment.'), 500);
        }
    }

    private function open(MeetSession $session, MeetParticipant $p): JsonResponse
    {
        defer(fn () => WebinarCast::sweep());

        return $this->ok(WebinarCast::open($session) + ['mine' => $session->castPeer === $p->peerId, 'now' => MeetRooms::nowMs()]);
    }

    private function pause(MeetSession $session, MeetParticipant $p): JsonResponse
    {
        WebinarCast::pause($session, $p->peerId);

        return $this->ok(['state' => $session->castState, 'now' => MeetRooms::nowMs()]);
    }

    private function more(Request $request, MeetSession $session, MeetParticipant $p): JsonResponse
    {
        $from = $request->integer('from');
        if ($from < 0 || $from > self::MOST_PIECES) {
            return $this->fail('That is not one of this webinar’s pieces.');
        }
        if (! WebinarCast::sends($session, $p->peerId, $request->integer('take'))) {
            return $this->fail('This webinar goes on in another tab or on another computer.', 409);
        }
        defer(fn () => WebinarCast::forgetBefore($session, $from));

        return $this->ok(WebinarCast::pieces($session, $from) + ['now' => MeetRooms::nowMs()]);
    }

    private function clear(MeetParticipant $p): JsonResponse
    {
        $session = $p->sessionId ? MeetSession::find($p->sessionId) : null;
        if ($session) {
            WebinarCast::purge($session);
        }

        return $this->ok(['cleared' => $session?->castPurgedAt !== null]);
    }
}
