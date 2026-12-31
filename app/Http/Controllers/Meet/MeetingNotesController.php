<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetCaption;
use App\Models\MeetNote;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Services\Ai\AiAskLocal;
use App\Services\Ai\AiClipsRefused;
use App\Services\Ai\AiUnavailable;
use App\Services\Meet\MeetNotes;
use App\Support\MeetTime;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A meeting's AI notes on its own page (/meetings/{room}, AI notes; the owner's):
 *
 *   make      one step of making a run's notes (JSON {step, part, writeIn, answer}: MeetNotes::make; the page
 *             asks for the next step, or the AI on the computer, until the notes are back)
 *   download  the notes and what was said, as a text file
 *   destroy   deletes what was said and the notes of one run
 */
class MeetingNotesController extends Controller
{
    /**
     * The runs with something written down (or notes), newest first, for the page.
     *
     * @return list<array{id: int, when: string, lines: int, minutes: int, credits: int, notes: array|null, madeAt: string|null}>
     */
    public static function forPage(MeetRoom $room): array
    {
        $counts = MeetCaption::where('roomId', $room->id)->whereNotNull('sessionId')->selectRaw('sessionId, count(*) as n, min(startMs) as a, max(endMs) as b')
            ->groupBy('sessionId')->get()->keyBy('sessionId');
        $notes = MeetNote::where('roomId', $room->id)->get()->keyBy('sessionId');
        $ids = $counts->keys()->merge($notes->keys())->unique()->all();
        if ($ids === []) {
            return [];
        }

        return MeetSession::whereIn('id', $ids)->orderByDesc('startedAt')->limit(30)->get()->map(function (MeetSession $s) use ($counts, $notes) {
            $c = $counts[$s->id] ?? null;
            $n = $notes[$s->id] ?? null;
            $minutes = $c ? (int) max(1, ceil(((int) $c->b - (int) $c->a) / 60000)) : 0;

            return [
                'id' => (int) $s->id,
                'when' => $s->startedAt ? $s->startedAt->copy()->timezone(MeetTime::HOME)->format('D, M j, Y · g:i A') : '',
                'lines' => $c ? (int) $c->n : 0,
                'minutes' => $minutes,
                'credits' => $minutes ? max(0, MeetNotes::creditsFor($minutes) - (int) ($n?->creditsUsed ?? 0)) : 0,
                'notes' => $n && $n->status === 'ready' ? MeetNotes::clean((array) $n->notes) : null,
                'madeAt' => $n?->madeAt?->copy()->timezone(MeetTime::HOME)->format('M j, g:i A'),
            ];
        })->all();
    }

    public function make(Request $request, int $room, int $session, MeetNotes $notes): JsonResponse
    {
        [, $run] = $this->find($request, $room, $session);
        try {
            return response()->json(['success' => true, 'data' => $notes->make($request->user(), $run, [
                'step' => is_string($request->input('step')) ? $request->input('step') : 'start',
                'part' => (int) $request->input('part', 0),
                'writeIn' => is_string($request->input('writeIn')) ? $request->input('writeIn') : '',
                'answer' => is_array($request->input('answer')) ? $request->input('answer') : null,
            ])]);
        } catch (AiAskLocal $e) {
            return response()->json(['success' => true, 'data' => ['ask' => $e->toArray()]]);
        } catch (AiClipsRefused $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        } catch (AiUnavailable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => SafeErrors::say($e, 'The notes could not be made just now. Try again.')], 500);
        }
    }

    public function download(Request $request, int $room, int $session): StreamedResponse
    {
        [$model, $run] = $this->find($request, $room, $session);
        $note = MeetNote::where('sessionId', $run->id)->first();
        $when = $run->startedAt ? $run->startedAt->copy()->timezone(MeetTime::HOME)->format('F j, Y g:i A') : '';
        $text = ($note && $note->status === 'ready' ? MeetNotes::asText(MeetNotes::clean((array) $note->notes), 'Notes: '.$model->title.($when ? ' ('.$when.')' : ''))."\n" : $model->title.($when ? ' ('.$when.')' : '')."\n\n")
            ."What was said\n-------------\n".MeetNotes::transcript($run)."\n";
        $name = Str::slug($model->title ?: 'meeting').'-notes-'.($run->startedAt?->format('Y-m-d') ?? $run->id).'.txt';

        return response()->streamDownload(fn () => print ($text), $name, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function destroy(Request $request, int $room, int $session): RedirectResponse
    {
        [, $run] = $this->find($request, $room, $session);
        MeetCaption::where('sessionId', $run->id)->delete();
        MeetNote::where('sessionId', $run->id)->delete();

        return redirect()->to(route('meetings.show', $room).'#notes')->with('success', 'What was said and its notes were deleted.');
    }

    /** @return array{0: MeetRoom, 1: MeetSession} */
    private function find(Request $request, int $room, int $session): array
    {
        $model = MeetRoom::active()->forUser($request->user()->id)->findOrFail($room);
        $run = MeetSession::where('roomId', $model->id)->findOrFail($session);

        return [$model, $run];
    }

    /** What the AI notes cost, for the page's words. */
    public static function priceLine(): string
    {
        return '1 AI credit for every '.MeetNotes::MINUTES_PER_CREDIT.' minutes of talk';
    }
}
