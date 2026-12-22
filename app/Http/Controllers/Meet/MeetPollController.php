<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\AuthenticatesMeetPeer;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetPoll;
use App\Models\MeetRoom;
use App\Services\Meet\MeetPolls;
use App\Services\Meet\MeetSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Polls and quizzes in the room (/api/meet/v1, no login: X-Meet-Peer +
 * X-Meet-Secret like the room's other live calls; App\Services\Meet\MeetPolls):
 *
 *   polls  hosts and co-hosts. action =
 *            list     the room's polls (drafts first) and the one open now
 *            save     {poll: {id?, question, options, multi, quiz, hosts, correct, seconds}} a new draft, or a draft changed
 *            delete   {id}
 *            launch   {id} everyone can answer now (a poll that already ran runs again as a copy)
 *            close    {id} no more answers
 *            reveal   {id} a quiz's right answer, for everyone (it closes first)
 *            results  {id} how it stands, with who answered what
 *            board    the quizzes' leaderboard of this run of the room
 *   vote   anyone in the room, the webinar’s audience too: {pollId, choices: [option numbers]}, once per poll;
 *          the hosts and co-hosts only when the poll lets them (hostsAnswer)
 */
class MeetPollController extends Controller
{
    use AuthenticatesMeetPeer;
    use JsonEnvelope;

    public function polls(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        if (! $p->isHost()) {
            return $this->fail('Only the host and co-hosts run polls.', 403);
        }
        $action = (string) $request->input('action', 'list');
        if ($action === 'list') {
            return $this->ok($this->listFor($room));
        }
        if ($action === 'board') {
            return $this->ok(MeetPolls::leaderboard($room, MeetSessions::current($room)?->id));
        }
        if ($action === 'save') {
            return $this->save($request, $room);
        }

        $poll = MeetPoll::active()->where('roomId', $room->id)->find((int) $request->input('id'));
        if (! $poll) {
            return $this->fail('That poll is not in this meeting any more.', 404);
        }
        switch ($action) {
            case 'delete':
                MeetPolls::close($poll);
                $poll->forceFill(['delete_status' => 'deleted'])->save();

                return $this->ok($this->listFor($room));
            case 'launch':
                $poll = MeetPolls::launch($room, $poll);

                return $this->ok(['poll' => MeetPolls::toHost($poll)] + $this->listFor($room));
            case 'close':
                MeetPolls::close($poll);

                return $this->ok(['poll' => MeetPolls::toHost($poll->fresh())]);
            case 'reveal':
                if (! $poll->quiz) {
                    return $this->fail('Only a quiz has a right answer to show.');
                }
                if ($poll->status === 'draft') {
                    return $this->fail('Launch the quiz first.');
                }
                MeetPolls::close($poll);
                $poll->forceFill(['revealedAt' => $poll->revealedAt ?? now()])->save();

                return $this->ok(['poll' => MeetPolls::toHost($poll->fresh())]);
            case 'results':
                if ($poll->isOpen() && MeetPolls::open($room) === null) {
                    $poll->refresh(); // its time ran out just now
                }

                return $this->ok(['poll' => MeetPolls::toHost($poll, true)]);
        }

        return $this->fail('Unknown action.');
    }

    public function vote(Request $request): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        $poll = MeetPoll::active()->where('roomId', $room->id)->find((int) $request->input('pollId'));
        if (! $poll || $poll->status === 'draft') {
            return $this->fail('That poll is not open.', 404);
        }
        [$vote, $error, $status] = MeetPolls::vote($poll, $p, $request->input('choices'));
        if (! $vote) {
            return $this->fail((string) $error, $status);
        }

        return $this->ok(['pollId' => (int) $poll->id, 'choices' => $vote->choices], 'Thanks! Your answer is in.');
    }

    private function save(Request $request, MeetRoom $room): JsonResponse
    {
        $in = $request->input('poll');
        if (! is_array($in)) {
            return $this->fail('Send the poll.');
        }
        [$data, $error] = MeetPolls::clean($in);
        if ($data === null) {
            return $this->fail((string) $error);
        }
        if (! empty($in['id'])) {
            $poll = MeetPoll::active()->where('roomId', $room->id)->find((int) $in['id']);
            if (! $poll) {
                return $this->fail('That poll is not in this meeting any more.', 404);
            }
            if ($poll->status !== 'draft') {
                return $this->fail('A poll that ran keeps its answers: launch it again to ask once more.');
            }
            $poll->forceFill($data)->save();
        } else {
            if (MeetPoll::active()->where('roomId', $room->id)->count() >= MeetPolls::MAX_PER_ROOM) {
                return $this->fail('A meeting keeps '.MeetPolls::MAX_PER_ROOM.' polls. Delete a few old ones first.');
            }
            $poll = MeetPoll::create($data + [
                'roomId' => $room->id,
                'usersId' => $room->usersId,
                'status' => 'draft',
                'position' => (int) MeetPoll::where('roomId', $room->id)->max('position') + 1,
            ]);
        }

        return $this->ok(['poll' => MeetPolls::toHost($poll)] + $this->listFor($room), 'Poll saved.');
    }

    /**
     * @return array{polls: list<array<string, mixed>>, openId: int|null}
     */
    private function listFor(MeetRoom $room): array
    {
        $open = MeetPolls::open($room);

        return [
            'polls' => MeetPolls::forRoom($room)->map(fn (MeetPoll $poll) => MeetPolls::toHost($poll))->values()->all(),
            'openId' => $open ? (int) $open->id : null,
        ];
    }
}
