<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetPoll;
use App\Models\MeetPollVote;
use App\Models\MeetQuestion;
use App\Models\MeetRoom;
use App\Services\Meet\MeetPolls;
use App\Services\Meet\MeetSetup;
use App\Support\MeetTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A meeting's polls and questions on its page (/meetings/{room}, the "Polls &
 * Q&A" tab; the owner only):
 *
 *   store / update / destroy  drafts prepared before the meeting (launched from the room's Studio)
 *   exportPolls               every poll that ran with its results and who answered what, as CSV
 *   exportQuestions           what people asked the hosts, as CSV
 */
class MeetingPollsController extends Controller
{
    public function store(Request $request, int $room): RedirectResponse
    {
        $model = $this->room($request, $room);
        if (MeetPoll::active()->where('roomId', $model->id)->count() >= MeetPolls::MAX_PER_ROOM) {
            throw ValidationException::withMessages(['question' => 'A meeting keeps '.MeetPolls::MAX_PER_ROOM.' polls. Delete a few old ones first.'])->errorBag('polls');
        }
        MeetPoll::create($this->cleaned($request) + [
            'roomId' => $model->id,
            'usersId' => $model->usersId,
            'status' => 'draft',
            'position' => (int) MeetPoll::where('roomId', $model->id)->max('position') + 1,
        ]);

        return $this->back($model, 'Poll saved. Launch it from Studio › Polls & quizzes during the meeting.');
    }

    public function update(Request $request, int $room, int $poll): RedirectResponse
    {
        $model = $this->room($request, $room);
        $row = MeetPoll::active()->where('roomId', $model->id)->where('status', 'draft')->findOrFail($poll);
        $row->forceFill($this->cleaned($request))->save();

        return $this->back($model, 'Poll saved.');
    }

    public function destroy(Request $request, int $room, int $poll): RedirectResponse
    {
        $model = $this->room($request, $room);
        $row = MeetPoll::active()->where('roomId', $model->id)->findOrFail($poll);
        MeetPolls::close($row);
        $row->forceFill(['delete_status' => 'deleted'])->save();

        return $this->back($model, 'Poll deleted.');
    }

    public function exportPolls(Request $request, int $room): StreamedResponse
    {
        $model = $this->room($request, $room);

        return $this->csv('polls', $model, function ($out) use ($model) {
            fputcsv($out, ['Asked (PH time)', 'Question', 'Kind', 'Answer', 'People who picked it', 'Share of answers', 'Right answer']);
            $polls = MeetPoll::active()->where('roomId', $model->id)->where('status', '!=', 'draft')->orderBy('openedAt')->get();
            foreach ($polls as $poll) {
                $r = MeetPolls::results($poll);
                foreach ((array) $poll->options as $i => $option) {
                    fputcsv($out, array_map([$this, 'cell'], [
                        $poll->openedAt?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i'), $poll->question, $poll->quiz ? 'Quiz' : 'Poll', $option,
                        $r['counts'][$i] ?? 0, $r['voters'] > 0 ? round(($r['counts'][$i] ?? 0) / $r['voters'] * 100).'%' : '0%',
                        $poll->quiz ? (in_array($i, (array) $poll->correct, true) ? 'Yes' : '') : '',
                    ]));
                }
            }
            fputcsv($out, []);
            fputcsv($out, ['Question', 'Name', 'Answered', 'Right?', 'When (PH time)']);
            foreach ($polls as $poll) {
                foreach (MeetPollVote::where('pollId', $poll->id)->orderBy('id')->get() as $vote) {
                    $picked = array_map(fn ($n) => (string) ($poll->options[$n] ?? '?'), (array) $vote->choices);
                    fputcsv($out, array_map([$this, 'cell'], [
                        $poll->question, $vote->name, implode(' + ', $picked), $poll->quiz ? ($vote->correct ? 'Right' : 'Wrong') : '',
                        $vote->created_at?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i:s'),
                    ]));
                }
            }
        });
    }

    public function exportQuestions(Request $request, int $room): StreamedResponse
    {
        $model = $this->room($request, $room);

        return $this->csv('questions', $model, function ($out) use ($model) {
            fputcsv($out, ['Asked (PH time)', 'Name', 'Question', 'Status']);
            foreach (MeetQuestion::where('roomId', $model->id)->orderBy('id')->cursor() as $q) {
                fputcsv($out, array_map([$this, 'cell'], [
                    $q->created_at?->copy()->timezone(MeetTime::HOME)->format('Y-m-d H:i:s'), $q->name, $q->body,
                    ['new' => 'Not answered yet', 'answered' => 'Answered', 'dismissed' => 'Dismissed'][$q->status] ?? $q->status,
                ]));
            }
        });
    }

    /** A spreadsheet cell that can't run as a formula (CSV injection). */
    public function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * The poll from the page's form, checked (errors go back to the Polls tab).
     *
     * @return array<string, mixed>
     */
    private function cleaned(Request $request): array
    {
        $request->validateWithBag('polls', [
            'question' => ['required', 'string', 'max:'.MeetPolls::MAX_QUESTION],
            'options' => ['required', 'string', 'max:2000'],
            'correct' => ['nullable', 'array'],
            'correct.*' => ['integer', 'min:0', 'max:20'],
            'seconds' => ['nullable', 'integer'],
        ], [
            'question.required' => 'Write the question first.',
            'options.required' => 'Give at least two answers to choose from.',
        ]);
        [$data, $error] = MeetPolls::clean([
            'question' => $request->input('question'),
            'options' => $request->input('options'),
            'multi' => $request->boolean('multi'),
            'quiz' => $request->boolean('quiz'),
            'hosts' => $request->boolean('hosts'),
            'correct' => $request->input('correct', []),
            'seconds' => (int) $request->input('seconds', 0),
        ]);
        if ($data === null) {
            throw ValidationException::withMessages(['question' => $error])->errorBag('polls');
        }

        return $data;
    }

    private function back(MeetRoom $room, string $message): RedirectResponse
    {
        return MeetSetup::open($room, 'polls')->with('success', $message);
    }

    private function room(Request $request, int $id): MeetRoom
    {
        return MeetRoom::active()->forUser($request->user()->id)->findOrFail($id);
    }

    private function csv(string $what, MeetRoom $room, callable $write): StreamedResponse
    {
        $name = Str::slug($room->title ?: 'meeting').'-'.$what.'-'.now(MeetTime::HOME)->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($write) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with ñ and é right
            $write($out);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }
}
