<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\AuthenticatesMeetPeer;
use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetCaption;
use App\Models\MeetNote;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Ai\AiAskLocal;
use App\Services\Ai\AiClipsRefused;
use App\Services\Ai\AiUnavailable;
use App\Services\Meet\MeetNotes;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * AI notes from the room page (/api/meet/v1/notes, no login: X-Meet-Peer + X-Meet-Secret).
 *
 *   anyone               action = say {lines: [{text, start, end}], lang}: what my own person said (while the
 *                        notes are on)
 *   hosts and co-hosts   action = on {lang} | off | lines {after}: what was written down so far (the newest 400) |
 *                        make {step, part, writeIn, answer}: one step of the notes so far (MeetNotes::make) |
 *                        get: the notes made so far
 *
 * The notes are the room owner's: their plan, their AI (Settings › AI) and their AI credits.
 */
class MeetNotesController extends Controller
{
    use AuthenticatesMeetPeer;
    use JsonEnvelope;

    public function __invoke(Request $request, MeetNotes $notes): JsonResponse
    {
        [$p, $room] = $this->peer($request);
        if (! $p) {
            return $room;
        }
        $action = is_string($request->input('action')) ? $request->input('action') : '';
        $full = MeetRoom::whereKey($room->id)->first();
        $session = MeetSessions::current($full);

        if ($action === 'say') {
            if (! $session || $full->notesAt === null) {
                return $this->ok(['kept' => 0, 'notes' => MeetNotes::forClient($full)]);
            }
            $lines = $request->input('lines');
            $kept = MeetNotes::addLines($full, $session, $p, is_array($lines) ? $lines : [], is_string($request->input('lang')) ? $request->input('lang') : null);

            return $this->ok(['kept' => $kept, 'notes' => MeetNotes::forClient($full)]);
        }

        if (! $p->isHost()) {
            return $this->fail('Only the host and co-hosts can do that.', 403);
        }
        if (! MeetNotes::allowed($full)) {
            return $this->fail('AI notes come with a paid plan.', 403);
        }

        switch ($action) {
            case 'on':
            case 'off':
                $on = $action === 'on';
                MeetNotes::switch($full, $on, is_string($request->input('lang')) ? $request->input('lang') : null);
                if ($on && $full->wasChanged('notesAt')) {
                    MeetRooms::system($full->id, 'AI notes are on: what people say is written down for the meeting’s notes');
                } elseif (! $on) {
                    MeetRooms::system($full->id, 'AI notes are off');
                }

                return $this->ok(['notes' => MeetNotes::forClient($full->fresh())]);

            case 'lines':
                if (! $session) {
                    return $this->ok(['lines' => [], 'count' => 0]);
                }
                $after = max(0, (int) $request->input('after', 0));
                $rows = MeetCaption::where('sessionId', $session->id)->where('id', '>', $after)->orderByDesc('id')->limit(400)->get(['id', 'name', 'text', 'startMs'])
                    ->sortBy('id')->values()->map(fn (MeetCaption $c) => ['id' => $c->id, 'name' => $c->name, 'text' => $c->text, 'at' => (int) $c->startMs]);

                return $this->ok(['lines' => $rows->all(), 'count' => MeetCaption::where('sessionId', $session->id)->count()]);

            case 'get':
                $note = $session ? MeetNote::where('sessionId', $session->id)->first() : null;

                return $this->ok(['notes' => $note && $note->status === 'ready' ? $note->notes : null, 'madeAt' => $note?->madeAt?->getTimestampMs()]);

            case 'make':
                if (! $session) {
                    return $this->fail('The meeting is not on.', 409);
                }
                $owner = User::find($full->usersId);
                try {
                    return $this->ok($notes->make($owner, $session, [
                        'step' => is_string($request->input('step')) ? $request->input('step') : 'start',
                        'part' => (int) $request->input('part', 0),
                        'writeIn' => is_string($request->input('writeIn')) ? $request->input('writeIn') : '',
                        'answer' => is_array($request->input('answer')) ? $request->input('answer') : null,
                    ]));
                } catch (AiAskLocal $e) {
                    return $this->ok(['ask' => $e->toArray()]);
                } catch (AiClipsRefused $e) {
                    return $this->fail($e->getMessage(), $e->status);
                } catch (AiUnavailable $e) {
                    return $this->fail($e->getMessage(), 503);
                } catch (Throwable $e) {
                    return $this->fail(SafeErrors::say($e, 'The notes could not be made just now. Try again.'), 500);
                }

            default:
                return $this->fail('Unknown action.');
        }
    }
}
