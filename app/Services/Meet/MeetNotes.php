<?php

namespace App\Services\Meet;

use App\Models\AiClipRun;
use App\Models\MeetCaption;
use App\Models\MeetNote;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Ai\AiAskLocal;
use App\Services\Ai\AiClipsRefused;
use App\Services\Ai\AiConnection;
use App\Services\Ai\AiCredits;
use App\Services\Ai\AiRouter;
use App\Services\Ai\AiUnavailable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * AI notes of a meeting.
 *
 * While a host has them on (meet_rooms.notesAt), every browser in the room
 * writes down what its own person says (the browser's speech recognition:
 * meet-notes.js) and sends the lines here (MeetCaption, with the run of the
 * room). The notes are made from those lines when a host asks: in the meeting
 * (the notes so far) or after it (the meeting's page, AI notes): a summary,
 * the topics with their points, decisions, things to do (who, by when) and
 * open questions.
 *
 * The owner's AI makes them, as for the editor's AI features (Settings › AI:
 * AiConnection): LemonJuice's AI on AI credits, their own Claude or Gemini key,
 * or the AI on their computer (the browser asks it: AiAskLocal). AI credits:
 * 1 for every MINUTES_PER_CREDIT minutes of talk. Making them again for talk
 * already paid for costs nothing; a meeting that went on costs only the new
 * minutes. A paid plan's feature, like the other AI features.
 *
 * Every request must end inside the host's 20 seconds, so a long meeting is
 * made in steps the page asks for one after another: each part's notes
 * (PART_CHARS of transcript), then the notes of the whole from them.
 */
final class MeetNotes
{
    public const MINUTES_PER_CREDIT = 10;

    /** Transcript read in one step (about 15 minutes of talk). */
    public const PART_CHARS = 14000;

    /** Lines one page sends at once, and how long one may be. */
    public const LINES_AT_ONCE = 30;

    public const LINE_CHARS = 1000;

    /** Lines one person may send in one run (about 10 hours of talk). */
    public const LINES_EACH = 6000;

    /** What people speak (the browser's speech recognition): code => name. */
    public const SPEECH = [
        'en-PH' => 'English (Philippines)',
        'fil-PH' => 'Filipino (Tagalog)',
        'en-US' => 'English (United States)',
        'en-GB' => 'English (United Kingdom)',
        'en-AU' => 'English (Australia)',
        'en-IN' => 'English (India)',
        'es-ES' => 'Spanish',
        'pt-BR' => 'Portuguese (Brazil)',
        'fr-FR' => 'French',
        'de-DE' => 'German',
        'it-IT' => 'Italian',
        'id-ID' => 'Indonesian',
        'ms-MY' => 'Malay',
        'th-TH' => 'Thai',
        'vi-VN' => 'Vietnamese',
        'ja-JP' => 'Japanese',
        'ko-KR' => 'Korean',
        'zh-CN' => 'Chinese (Mandarin)',
        'hi-IN' => 'Hindi',
        'ar-SA' => 'Arabic',
    ];

    /** What the notes are written in: '' = the language most of the meeting was in. */
    public const WRITE_IN = ['' => 'the language most of the meeting was in', 'en' => 'English', 'tl' => 'Filipino'];

    private const LIST = ['type' => 'array', 'items' => ['type' => 'string']];

    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => 'string', 'description' => 'What the meeting was about, in a few words'],
            'summary' => ['type' => 'string', 'description' => 'Three to six sentences: what the meeting was for and how it went'],
            'topics' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => ['title' => ['type' => 'string'], 'points' => self::LIST],
                'required' => ['title', 'points'],
            ]],
            'decisions' => self::LIST,
            'actions' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'task' => ['type' => 'string'],
                    'who' => ['type' => 'string', 'description' => 'Who does it, as named in the meeting; empty when nobody was named'],
                    'when' => ['type' => 'string', 'description' => 'By when, as said in the meeting; empty when not said'],
                ],
                'required' => ['task', 'who', 'when'],
            ]],
            'questions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Questions left open'],
        ],
        'required' => ['title', 'summary', 'topics', 'decisions', 'actions', 'questions'],
    ];

    public function __construct(private AiRouter $ai, private AiCredits $credits) {}

    /** AI credits for $minutes of talk. */
    public static function creditsFor(int $minutes): int
    {
        return max(1, (int) ceil(max(1, $minutes) / self::MINUTES_PER_CREDIT));
    }

    /** May this room's owner have AI notes: a paid plan with the AI features. */
    public static function allowed(MeetRoom $room): bool
    {
        $owner = User::find($room->usersId);

        return $owner !== null && (bool) $owner->currentPlan()['aiClips'];
    }

    /**
     * What the pages are told about the notes (MeetRooms::state): on since when, and in what language.
     *
     * @return array{on: bool, lang: string, since: int|null}
     */
    public static function forClient(MeetRoom $room): array
    {
        return [
            'on' => $room->notesAt !== null,
            'lang' => (string) ($room->notesLang ?: 'en-PH'),
            'since' => $room->notesAt?->getTimestampMs(),
        ];
    }

    /** A host turns the notes on (in a language) or off. */
    public static function switch(MeetRoom $room, bool $on, ?string $lang = null): void
    {
        $lang = array_key_exists((string) $lang, self::SPEECH) ? (string) $lang : ($room->notesLang ?: 'en-PH');
        $room->forceFill(['notesAt' => $on ? ($room->notesAt ?? now()) : null, 'notesLang' => $lang])->save();
    }

    /**
     * Lines someone's browser wrote down: [{text, start, end}] (server ms). Kept while the notes are on.
     *
     * @param  array<mixed>  $lines
     * @return int how many were kept
     */
    public static function addLines(MeetRoom $room, MeetSession $session, MeetParticipant $p, array $lines, ?string $lang): int
    {
        if ($room->notesAt === null) {
            return 0;
        }
        $already = MeetCaption::where('sessionId', $session->id)->where('participantId', $p->id)->count();
        $room0 = $room->notesAt->getTimestampMs() - 60000;
        $kept = 0;
        foreach (array_slice($lines, 0, self::LINES_AT_ONCE) as $line) {
            if (! is_array($line) || $already + $kept >= self::LINES_EACH) {
                break;
            }
            $text = MeetRooms::clean($line['text'] ?? '', self::LINE_CHARS);
            $start = (int) ($line['start'] ?? 0);
            $end = max($start, (int) ($line['end'] ?? $start));
            if ($text === '' || $start < $room0 || $start > MeetRooms::nowMs() + 60000) {
                continue;
            }
            MeetCaption::create([
                'roomId' => $room->id,
                'sessionId' => $session->id,
                'participantId' => $p->id,
                'peerId' => $p->peerId,
                'name' => mb_substr((string) $p->name, 0, 80),
                'text' => $text,
                'startMs' => $start,
                'endMs' => min($end, $start + 600000),
                'lang' => array_key_exists((string) $lang, self::SPEECH) ? $lang : null,
            ]);
            $kept++;
        }

        return $kept;
    }

    /**
     * The lines of one run, in the order they were said.
     *
     * @return Collection<int, MeetCaption>
     */
    public static function lines(MeetSession $session, int $after = 0, int $limit = 20000): Collection
    {
        return MeetCaption::where('sessionId', $session->id)->when($after > 0, fn ($q) => $q->where('id', '>', $after))
            ->orderBy('startMs')->orderBy('id')->limit($limit)->get(['id', 'name', 'text', 'startMs', 'endMs']);
    }

    /** "[12:05] Ana: we start on Monday", one line each, times from the start of the run. */
    public static function transcript(MeetSession $session, ?Collection $lines = null): string
    {
        $lines ??= self::lines($session);
        $start = $session->startedAt?->getTimestampMs() ?? (int) ($lines->first()?->startMs ?? 0);

        return $lines->map(fn (MeetCaption $c) => '['.self::clock(max(0, (int) $c->startMs - $start)).'] '.$c->name.': '.$c->text)->implode("\n");
    }

    /** Minutes of talk the lines cover (from the first word to the last). */
    public static function minutesOf(Collection $lines): int
    {
        if ($lines->isEmpty()) {
            return 0;
        }

        return (int) max(1, ceil(((int) $lines->max('endMs') - (int) $lines->min('startMs')) / 60000));
    }

    /**
     * One step of making a run's notes for its owner: start, then part {part: i}, then final; the answer
     * says what comes next ({next: {step, part?}}) or gives the notes ({notes, credits}). On the AI on the
     * computer each step first throws AiAskLocal; the page sends the same step again with its answer.
     *
     * @param  array{step?: string, part?: int, writeIn?: string, answer?: array|null}  $in
     * @return array{notes?: array, next?: array{step: string, part?: int}, credits: int}
     *
     * @throws AiClipsRefused|AiUnavailable|AiAskLocal
     */
    public function make(User $owner, MeetSession $session, array $in): array
    {
        if (! $owner->currentPlan()['aiClips']) {
            throw new AiClipsRefused('AI notes come with a paid plan. Upgrade to have the AI write your meetings’ notes.', 403);
        }
        $mode = AiConnection::mode($owner);
        if (in_array($mode, [AiConnection::CREDITS, AiConnection::ADMIN], true) && ! $this->ai->ready()) {
            throw new AiClipsRefused('LemonJuice’s AI is not available just now. Try again later, or use your own AI key or the AI on your computer (Settings › AI).', 503);
        }
        $lines = self::lines($session);
        if ($lines->isEmpty()) {
            throw new AiClipsRefused('Nothing was written down in this meeting yet. Turn on AI notes while people talk.', 422);
        }
        $note = MeetNote::firstOrCreate(['sessionId' => $session->id], ['roomId' => $session->roomId, 'usersId' => $owner->id, 'status' => 'none']);
        $parts = self::split(self::transcript($session, $lines));
        $writeIn = array_key_exists((string) ($in['writeIn'] ?? ''), self::WRITE_IN) ? (string) ($in['writeIn'] ?? '') : '';
        $local = is_array($in['answer'] ?? null) ? $in['answer'] : null;
        $step = (string) ($in['step'] ?? 'start');
        $credits = 0;

        if ($step === 'start') {
            $minutes = self::minutesOf($lines);
            $credits = $this->charge($owner, $note, $mode, $minutes, count($parts));
            $note->forceFill(['parts' => [], 'minutes' => max((int) $note->minutes, $minutes)])->save();
            if (count($parts) === 1) {
                return $this->finish($note, $this->ask($note, $mode, $this->system($writeIn, false), $parts[0], $local), $credits);
            }
            $step = 'part';
            $in['part'] = 0;
        }
        if ($step === 'part') {
            $i = max(0, min(count($parts) - 1, (int) ($in['part'] ?? 0)));
            $done = (array) $note->parts;
            $done[$i] = $this->ask($note, $mode, $this->system($writeIn, false, $i + 1, count($parts)), $parts[$i], $local);
            $note->forceFill(['parts' => $done])->save();

            return ['next' => $i + 1 < count($parts) ? ['step' => 'part', 'part' => $i + 1] : ['step' => 'final'], 'credits' => $credits];
        }
        if ($step === 'final') {
            $done = array_values(array_filter((array) $note->parts, 'is_array'));
            if ($done === []) {
                throw new AiClipsRefused('Start the notes again.', 409);
            }
            $text = collect($done)->map(fn (array $p, int $i) => 'Part '.($i + 1).":\n".json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->implode("\n\n");

            return $this->finish($note, $this->ask($note, $mode, $this->system($writeIn, true), $text, $local), 0);
        }

        throw new AiClipsRefused('Unknown step.', 422);
    }

    /**
     * Notes as the pages show them: only the expected fields, cleaned and kept short.
     *
     * @param  array<mixed>  $data
     * @return array{title: string, summary: string, topics: list<array{title: string, points: list<string>}>, decisions: list<string>, actions: list<array{task: string, who: string, when: string}>, questions: list<string>}
     */
    public static function clean(array $data): array
    {
        $text = fn (mixed $v, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
        $list = fn (mixed $v, int $count, int $max) => array_values(array_filter(array_map(fn ($x) => $text($x, $max), array_slice(is_array($v) ? $v : [], 0, $count)), fn ($x) => $x !== ''));
        $topics = [];
        foreach (array_slice(is_array($data['topics'] ?? null) ? $data['topics'] : [], 0, 12) as $t) {
            if (is_array($t) && $text($t['title'] ?? '', 120) !== '') {
                $topics[] = ['title' => $text($t['title'], 120), 'points' => $list($t['points'] ?? [], 10, 400)];
            }
        }
        $actions = [];
        foreach (array_slice(is_array($data['actions'] ?? null) ? $data['actions'] : [], 0, 30) as $a) {
            if (is_array($a) && $text($a['task'] ?? '', 300) !== '') {
                $actions[] = ['task' => $text($a['task'], 300), 'who' => $text($a['who'] ?? '', 80), 'when' => $text($a['when'] ?? '', 80)];
            }
        }

        return [
            'title' => $text($data['title'] ?? '', 120),
            'summary' => $text($data['summary'] ?? '', 2000),
            'topics' => $topics,
            'decisions' => $list($data['decisions'] ?? [], 20, 400),
            'actions' => $actions,
            'questions' => $list($data['questions'] ?? [], 15, 400),
        ];
    }

    /** The notes as plain text, to copy or download. */
    public static function asText(array $notes, string $heading): string
    {
        $out = [$heading, str_repeat('=', mb_strlen($heading)), ''];
        if ($notes['title'] !== '') {
            $out[] = $notes['title'];
            $out[] = '';
        }
        if ($notes['summary'] !== '') {
            $out[] = $notes['summary'];
            $out[] = '';
        }
        foreach ($notes['topics'] as $t) {
            $out[] = $t['title'];
            foreach ($t['points'] as $point) {
                $out[] = '  - '.$point;
            }
            $out[] = '';
        }
        $section = function (string $title, array $items) use (&$out) {
            if ($items !== []) {
                $out[] = $title;
                foreach ($items as $item) {
                    $out[] = '  - '.$item;
                }
                $out[] = '';
            }
        };
        $section('Decisions', $notes['decisions']);
        $section('To do', array_map(fn (array $a) => $a['task'].($a['who'] !== '' ? ' ('.$a['who'].($a['when'] !== '' ? ', '.$a['when'] : '').')' : ($a['when'] !== '' ? ' ('.$a['when'].')' : '')), $notes['actions']));
        $section('Open questions', $notes['questions']);

        return rtrim(implode("\n", $out))."\n";
    }

    // ------------------------------------------------------------------

    /**
     * What the talk not paid for yet costs (AI credits only), as a run that counts (and takes its credits)
     * once the AI answers it.
     *
     * @throws AiClipsRefused
     */
    private function charge(User $owner, MeetNote $note, string $mode, int $minutes, int $parts): int
    {
        if ($mode === AiConnection::LOCAL) {
            return 0; // the AI on their computer: nothing to count
        }
        $cost = in_array($mode, [AiConnection::CREDITS, AiConnection::ADMIN], true)
            ? max(0, self::creditsFor($minutes) - (int) $note->creditsUsed) : 0;
        $bought = 0;
        if ($mode === AiConnection::CREDITS && $cost > 0) {
            $paid = $this->credits->plan($owner, $cost);
            if ($paid === null) {
                throw new AiClipsRefused($this->credits->shortBy($owner, $cost, 'The notes of '.$minutes.' minute'.($minutes === 1 ? '' : 's').' of talk'), 429);
            }
            $bought = $paid['bought'];
        }
        $run = AiClipRun::create([
            'user_id' => $owner->id,
            'token' => Str::random(40),
            'subject' => hash('sha256', 'notes:'.$note->sessionId.':'.Str::random(16)),
            'seconds' => $minutes * 60,
            'minutes' => $cost,
            'calls' => 0,
            'calls_allowed' => $parts + 3,
            'platform' => 'own',
            'mode' => $mode,
            'bought' => $bought,
            'settings' => ['kind' => 'notes', 'sessionId' => $note->sessionId],
        ]);
        // the credits count once the AI has answered (ask): a failed try costs nothing
        $note->forceFill(['runId' => $run->id])->save();

        return $cost;
    }

    /**
     * Asks the owner's AI for notes in SCHEMA's shape.
     *
     * @return array<string, mixed>
     *
     * @throws AiClipsRefused|AiUnavailable|AiAskLocal
     */
    private function ask(MeetNote $note, string $mode, string $system, string $text, ?array $local): array
    {
        $parts = [['text' => $text]];
        if ($mode === AiConnection::LOCAL) {
            if ($local === null) {
                throw AiAskLocal::for($system, $parts, self::SCHEMA);
            }

            return self::clean($local);
        }
        $run = $note->runId ? AiClipRun::find($note->runId) : null;
        if (! $run || ! $run->isOpen()) {
            throw new AiClipsRefused('Start the notes again.', 410);
        }
        if ($run->calls >= $run->calls_allowed) {
            throw new AiClipsRefused('These notes asked the AI as often as the meeting needs. Start them again.', 429);
        }
        $run->increment('calls');
        $own = null;
        if ($mode === AiConnection::OWN) {
            $own = AiConnection::ownKey($run->user);
            if ($own === null) {
                throw new AiUnavailable('Your own AI key is not saved any more. Add it again in Settings › AI.', false);
            }
        }
        $answer = $this->ai->json($system, $parts, self::SCHEMA, 'meeting.notes', $run->user, ['maxTokens' => 3000, 'own' => $own]);
        $first = (int) $run->answered === 0;
        $run->increment('answered');
        if ($first) {
            $this->credits->charge($run->fresh());
            $note->increment('creditsUsed', (int) $run->minutes);
        }

        return self::clean((array) $answer['data']);
    }

    /** @return array{notes: array, credits: int} */
    private function finish(MeetNote $note, array $notes, int $credits): array
    {
        $note->forceFill(['notes' => $notes, 'status' => 'ready', 'madeAt' => now()])->save();

        return ['notes' => $notes, 'credits' => $credits];
    }

    private function system(string $writeIn, bool $merge, int $part = 0, int $of = 0): string
    {
        $what = $merge
            ? 'You get the notes of each part of one long meeting, in order. Join them into the notes of the whole meeting: one summary, the topics (parts about the same topic become one), every decision, every thing to do and the questions still open at the end.'
            : 'You write the notes of a meeting from what was said in it'.($of > 1 ? ' (this is part '.$part.' of '.$of.')' : '').'. Each line is [minutes:seconds from the start] the speaker\'s name: what they said. The lines come from speech recognition, so some words may be wrong: read them for what was meant.';

        return $what."\n"
            .'Write in '.self::WRITE_IN[$writeIn].'. Keep to what was really said: no made-up facts, names, numbers or dates. Plain, short sentences.'."\n"
            .'title: what the meeting was about, in a few words. summary: three to six sentences. topics: what was talked about, each with its main points. decisions: what was agreed. actions: things someone will do, with who (as named; empty when nobody was) and by when (as said; empty when not). questions: questions left open. An empty list when there are none.';
    }

    /**
     * The transcript cut into parts of about PART_CHARS, at line ends.
     *
     * @return list<string>
     */
    private static function split(string $transcript): array
    {
        $parts = [];
        $part = '';
        foreach (explode("\n", $transcript) as $line) {
            if ($part !== '' && mb_strlen($part) + mb_strlen($line) > self::PART_CHARS) {
                $parts[] = $part;
                $part = '';
            }
            $part .= ($part === '' ? '' : "\n").$line;
        }
        if ($part !== '') {
            $parts[] = $part;
        }

        return $parts === [] ? [''] : $parts;
    }

    private static function clock(int $ms): string
    {
        $s = intdiv($ms, 1000);

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }
}
