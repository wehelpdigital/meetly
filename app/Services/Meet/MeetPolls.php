<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetPoll;
use App\Models\MeetPollVote;
use App\Models\MeetQuestion;
use App\Models\MeetRoom;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Polls and quizzes in a meeting or webinar (all plans).
 *
 * The owner prepares drafts ahead (the meeting's page, or the room's Studio
 * › Polls & quizzes); a host launches one and everyone in the room (the
 * webinar's audience too) answers once: the server keeps one answer per
 * person per poll. One poll is open at a time in a room. A time limit closes
 * it by itself (a few seconds of grace for answers on their way). A quiz has
 * its right answer(s): each answer is marked right or wrong, the host can
 * show the right one to everyone, and a leaderboard counts each person's
 * right answers over the quizzes of the meeting.
 *
 * What everyone's screen shows (the question, the results once the host
 * shares them, the right answer once revealed) travels in the room's stage
 * JSON (`poll`, set by the host's page: meet-polls.js) and, for a webinar's
 * audience, in its feed. Answers come back here (POST /api/meet/v1/vote).
 */
final class MeetPolls
{
    public const MIN_OPTIONS = 2;

    public const MAX_OPTIONS = 6;

    public const MAX_QUESTION = 300;

    public const MAX_OPTION = 120;

    /** Polls (drafts and past ones) one room keeps. */
    public const MAX_PER_ROOM = 100;

    /** The time limits a host can pick (seconds; 0: until they close it). */
    public const TIME_LIMITS = [0, 15, 30, 45, 60, 90, 120, 180, 300, 600];

    /** Answers still taken this long after a time limit ran out (they were on their way). */
    public const GRACE_SECONDS = 3;

    /** How many leaders the leaderboard shows. */
    public const LEADERS = 10;

    /**
     * A poll as typed (in the room or on the meeting's page), checked and tidied, or why not.
     *
     * @param  array<string, mixed>  $in  {question, options: list|text (one per line), multi, quiz, correct: list of option numbers, seconds, hosts: the hosts answer too}
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function clean(array $in): array
    {
        $question = MeetRooms::clean($in['question'] ?? '', self::MAX_QUESTION);
        if ($question === '') {
            return [null, 'Write the question first.'];
        }
        $raw = $in['options'] ?? [];
        if (is_string($raw)) {
            $raw = preg_split('/\R/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [null, 'The answers are a list.'];
        }
        $options = [];
        $keep = [];
        foreach (array_values($raw) as $i => $option) {
            $text = MeetRooms::clean(is_scalar($option) ? (string) $option : '', self::MAX_OPTION);
            if ($text !== '') {
                $keep[$i] = count($options);
                $options[] = $text;
            }
        }
        if (count($options) < self::MIN_OPTIONS) {
            return [null, 'Give at least two answers to choose from.'];
        }
        if (count($options) > self::MAX_OPTIONS) {
            return [null, 'A poll can have '.self::MAX_OPTIONS.' answers at most.'];
        }
        $multi = filter_var($in['multi'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $quiz = filter_var($in['quiz'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $correct = null;
        if ($quiz) {
            // the right answers point at the options as typed: blank lines dropped above move them
            $picked = array_values(array_unique(array_filter(array_map(
                fn ($n) => is_numeric($n) && isset($keep[(int) $n]) ? $keep[(int) $n] : null,
                is_array($in['correct'] ?? null) ? $in['correct'] : [$in['correct'] ?? null],
            ), fn ($n) => $n !== null)));
            sort($picked);
            if ($picked === []) {
                return [null, 'Pick the right answer for the quiz.'];
            }
            if (! $multi && count($picked) > 1) {
                return [null, 'Pick one right answer, or let people choose more than one.'];
            }
            $correct = $picked;
        }
        $seconds = (int) ($in['seconds'] ?? 0);
        if (! in_array($seconds, self::TIME_LIMITS, true)) {
            return [null, 'Pick one of the time limits.'];
        }

        return [[
            'question' => $question,
            'options' => $options,
            'multi' => $multi,
            'quiz' => $quiz,
            'hostsAnswer' => filter_var($in['hosts'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'correct' => $correct,
            'seconds' => $seconds ?: null,
        ], null];
    }

    /**
     * The room's polls a host sees: drafts in their order, then the ones that ran, newest first.
     *
     * @return Collection<int, MeetPoll>
     */
    public static function forRoom(MeetRoom $room): Collection
    {
        return MeetPoll::active()->where('roomId', $room->id)
            ->orderByRaw("case when status = 'draft' then 0 else 1 end")
            ->orderBy('position')->orderByDesc('openedAt')->orderBy('id')
            ->limit(self::MAX_PER_ROOM)->get();
    }

    /** The open poll of a room, closed first when its time ran out. */
    public static function open(MeetRoom $room): ?MeetPoll
    {
        $poll = MeetPoll::active()->where('roomId', $room->id)->where('status', 'open')->latest('openedAt')->first();
        if ($poll && self::timeIsUp($poll)) {
            self::close($poll);

            return null;
        }

        return $poll;
    }

    private static function timeIsUp(MeetPoll $poll): bool
    {
        $ends = $poll->endsAt();

        return $ends !== null && now()->greaterThan($ends->copy()->addSeconds(self::GRACE_SECONDS));
    }

    /** Launches a draft (a poll that already ran runs again as a new copy): any other open poll closes. */
    public static function launch(MeetRoom $room, MeetPoll $poll): MeetPoll
    {
        return DB::transaction(function () use ($room, $poll) {
            MeetPoll::where('roomId', $room->id)->where('status', 'open')->update(['status' => 'closed', 'closedAt' => now()]);
            if ($poll->status !== 'draft') {
                $poll = $poll->replicate(['sessionId', 'openedAt', 'closedAt', 'revealedAt']);
                $poll->status = 'draft';
                $poll->save();
            }
            $poll->forceFill([
                'status' => 'open',
                'sessionId' => MeetSessions::current($room)?->id,
                'openedAt' => now(),
                'closedAt' => null,
                'revealedAt' => null,
            ])->save();

            return $poll;
        });
    }

    public static function close(MeetPoll $poll): void
    {
        if ($poll->status === 'open') {
            $poll->forceFill(['status' => 'closed', 'closedAt' => now()])->save();
        }
    }

    /**
     * $p answers $poll with the options $choices (numbers from 0). The second answer of a person is refused, and so
     * is a host's or co-host's unless the poll lets the hosts answer too.
     *
     * @param  mixed  $choices
     * @return array{0: MeetPollVote|null, 1: string|null, 2: int} the answer, or why not and the HTTP status
     */
    public static function vote(MeetPoll $poll, MeetParticipant $p, $choices): array
    {
        if ($p->isHost() && ! $poll->hostsAnswer) {
            return [null, 'The hosts don’t answer this one: only the guests do.', 403];
        }
        if ($poll->status !== 'open' || self::timeIsUp($poll)) {
            if ($poll->status === 'open') {
                self::close($poll);
            }

            return [null, 'This poll has closed.', 409];
        }
        $list = is_array($choices) ? $choices : [$choices];
        $picked = [];
        foreach ($list as $n) {
            if (! is_numeric($n) || (int) $n != $n || (int) $n < 0 || (int) $n >= count($poll->options)) {
                return [null, 'Pick one of the answers.', 422];
            }
            $picked[(int) $n] = true;
        }
        $picked = array_keys($picked);
        sort($picked);
        if ($picked === []) {
            return [null, 'Pick an answer first.', 422];
        }
        if (! $poll->multi && count($picked) > 1) {
            return [null, 'Pick just one answer.', 422];
        }
        if (MeetPollVote::where('pollId', $poll->id)->where('participantId', $p->id)->exists()) {
            return [null, 'You already answered this one.', 409];
        }
        try {
            $vote = MeetPollVote::create([
                'pollId' => $poll->id,
                'roomId' => $poll->roomId,
                'participantId' => $p->id,
                'peerId' => $p->peerId,
                'name' => (string) $p->name,
                'choices' => $picked,
                'correct' => $poll->quiz ? $picked === array_values((array) $poll->correct) : null,
            ]);
        } catch (QueryException) {
            return [null, 'You already answered this one.', 409]; // two taps at once: the unique key keeps one
        }

        return [$vote, null, 200];
    }

    /**
     * How many picked each answer, and how many answered.
     *
     * @return array{counts: list<int>, voters: int}
     */
    public static function results(MeetPoll $poll): array
    {
        $counts = array_fill(0, count($poll->options), 0);
        $voters = 0;
        foreach (MeetPollVote::where('pollId', $poll->id)->pluck('choices') as $choices) {
            $voters++;
            foreach ((array) (is_string($choices) ? json_decode($choices, true) : $choices) as $n) {
                if (isset($counts[$n])) {
                    $counts[$n]++;
                }
            }
        }

        return ['counts' => $counts, 'voters' => $voters];
    }

    /**
     * A poll as the host's page shows it: the question, its answers, how it stands and (asked) who answered what.
     *
     * @return array<string, mixed>
     */
    public static function toHost(MeetPoll $poll, bool $withAnswers = false): array
    {
        $out = [
            'id' => (int) $poll->id,
            'question' => (string) $poll->question,
            'options' => array_values((array) $poll->options),
            'multi' => (bool) $poll->multi,
            'quiz' => (bool) $poll->quiz,
            'hostsAnswer' => (bool) $poll->hostsAnswer,
            'correct' => $poll->quiz ? array_values((array) $poll->correct) : null,
            'seconds' => $poll->seconds ? (int) $poll->seconds : 0,
            'status' => (string) $poll->status,
            'openedAt' => $poll->openedAt?->getTimestampMs(),
            'endsAt' => $poll->endsAt()?->getTimestampMs(),
            'revealed' => $poll->revealedAt !== null,
        ] + ($poll->status === 'draft' ? ['counts' => array_fill(0, count((array) $poll->options), 0), 'voters' => 0] : self::results($poll));
        if ($withAnswers) {
            $out['answers'] = MeetPollVote::where('pollId', $poll->id)->orderBy('id')->limit(500)->get(['name', 'choices', 'correct'])
                ->map(fn (MeetPollVote $v) => ['name' => (string) $v->name, 'choices' => array_values((array) $v->choices), 'correct' => $v->correct])->all();
        }

        return $out;
    }

    /**
     * The quizzes' leaderboard: each person's right answers over the quizzes of this run of the room (the whole
     * room when it is not running), the most first; ties go to whoever got there first.
     *
     * @return array{quizzes: int, rows: list<array{name: string, right: int}>}
     */
    public static function leaderboard(MeetRoom $room, ?int $sessionId = null): array
    {
        $quizzes = MeetPoll::active()->where('roomId', $room->id)->where('quiz', true)->where('status', '!=', 'draft')
            ->when($sessionId, fn ($q) => $q->where('sessionId', $sessionId))->pluck('id');
        if ($quizzes->isEmpty()) {
            return ['quizzes' => 0, 'rows' => []];
        }
        $rows = MeetPollVote::whereIn('pollId', $quizzes)
            ->selectRaw('participantId, max(name) as name, sum(case when correct then 1 else 0 end) as rightAnswers, max(id) as lastId')
            ->groupBy('participantId')
            ->orderByDesc('rightAnswers')->orderBy('lastId')
            ->limit(self::LEADERS)->get();

        return [
            'quizzes' => $quizzes->count(),
            'rows' => $rows->map(fn ($r) => ['name' => (string) $r->name, 'right' => (int) $r->rightAnswers])->values()->all(),
        ];
    }

    /**
     * The meeting page's "Polls & Q&A" tab: the drafts, the polls that ran with their results, and the questions.
     *
     * @return array{drafts: list<array<string, mixed>>, ran: list<array<string, mixed>>, questions: list<array<string, mixed>>, questionCount: int}
     */
    public static function page(MeetRoom $room): array
    {
        return [
            'drafts' => self::forRoom($room)->where('status', 'draft')->map(fn (MeetPoll $poll) => self::toHost($poll))->values()->all(),
            'ran' => self::report($room),
            'questions' => MeetQuestion::where('roomId', $room->id)->orderByDesc('id')->limit(100)->get()->map->toClient()->values()->all(),
            'questionCount' => MeetQuestion::where('roomId', $room->id)->count(),
        ];
    }

    /**
     * The polls that ran in a room, for its page and CSV: each with its results, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function report(MeetRoom $room, int $limit = 50): array
    {
        return MeetPoll::active()->where('roomId', $room->id)->where('status', '!=', 'draft')
            ->orderByDesc('openedAt')->limit($limit)->get()
            ->map(fn (MeetPoll $poll) => self::toHost($poll))->all();
    }
}
