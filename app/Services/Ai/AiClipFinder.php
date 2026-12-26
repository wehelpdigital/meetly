<?php

namespace App\Services\Ai;

use App\Models\AiClipRun;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Support\MeetTime;
use Illuminate\Support\Str;

/**
 * AI clips in the video editor (public/studio-app/js/studio-aiclips.js): the AI
 * reads a whole video and picks the parts that work as short videos of their
 * own, for YouTube Shorts, Instagram or Facebook Reels, TikTok or a length of
 * the person's own.
 *
 * The speech is turned into words on the person's computer (Whisper, in the
 * browser); only those words, with their times, and a few small pictures of
 * the video come here, and go on to the AI (AiRouter: Claude, then Gemini).
 * The video itself never leaves the computer.
 *
 * A host request may last 20 seconds, so the browser asks in steps:
 *
 *   start   a run: the plan has AI clips and minutes enough left this month for the video
 *   window  about 4 minutes of the video at a time (WINDOW, overlapping by a clip's length):
 *           the AI's best clips in it, with a title, its hook, why, a score and where to crop
 *   pick    all of those, back: the AI chooses the best ones for the whole video, with a
 *           better title and a caption for the post
 *
 * Minutes: the plan's transcriptionMinutes are the minutes of video the AI may
 * read each month (its usage cycle, UsageMeter::cycle). A run counts once the
 * AI has answered it, and the same edit read again in the same cycle is free.
 */
class AiClipFinder
{
    /** Where the clips go: [name, the longest a clip may be there in seconds]. Keep in step with P.PLATFORMS (studio-parts.js). */
    public const PLATFORMS = [
        'shorts' => ['YouTube Shorts', 180],
        'instagram' => ['Instagram Reels', 180],
        'facebook' => ['Facebook Reels', 90],
        'tiktok' => ['TikTok', 600],
        'own' => ['short videos', 600],
    ];

    public const LANGUAGES = ['' => 'the language spoken in it', 'en' => 'English', 'tl' => 'Filipino (Tagalog, or Taglish when they mix it with English)'];

    /** Seconds of video one window call reads, before its overlap. */
    public const WINDOW = 240;

    public const MOST_CLIPS = 20;

    /** The count that asks for every clip good enough to post, however many: the editor sends them to pick() a few at a time. */
    public const ALL_CLIPS = 0;

    /** Clips one window call may give, and one pick() call may keep, when every good clip is asked for: its answer must come inside the request limit. */
    public const ALL_AT_ONCE = 8;

    /**
     * The library that hears the words in the browser (Transformers.js, Apache-2.0), pinned: jsDelivr
     * already serves the runtime it loads. Not kept in the repository: GitHub's secret scanning takes
     * a string in its minified code for a key.
     */
    public const LISTENER_LIBRARY = 'https://cdn.jsdelivr.net/npm/@huggingface/transformers@4.3.2/dist/transformers.min.js';

    private const WINDOW_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['clips'],
        'properties' => ['clips' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['start', 'end', 'title', 'hook', 'why', 'score', 'focus'],
            'properties' => [
                'start' => ['type' => 'number'],
                'end' => ['type' => 'number'],
                'title' => ['type' => 'string'],
                'hook' => ['type' => 'string'],
                'why' => ['type' => 'string'],
                'score' => ['type' => 'integer'],
                'focus' => ['type' => 'number'],
            ],
        ]]],
    ];

    private const PICK_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['clips'],
        'properties' => ['clips' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['id', 'title', 'caption', 'why'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
                'caption' => ['type' => 'string'],
                'why' => ['type' => 'string'],
            ],
        ]]],
    ];

    public function __construct(private AiRouter $ai, private UsageMeter $usage) {}

    /**
     * What the editor needs to offer AI clips: the plan has them, the AI is set up, the minutes left this month.
     *
     * @return array{plan: bool, ready: bool, cap: int, left: int, renews: string, window: int}
     */
    public function forEditor(User $user): array
    {
        $minutes = $this->minutes($user);

        return [
            'plan' => (bool) $user->currentPlan()['aiClips'],
            'ready' => $this->ai->ready(),
            'cap' => $minutes['cap'],
            'left' => $minutes['left'],
            'renews' => $minutes['renews'],
            'window' => self::WINDOW,
        ];
    }

    /**
     * The minutes of video the AI may read in this usage cycle, and when they renew.
     *
     * @return array{cap: int, used: int, left: int, renews: string}
     */
    public function minutes(User $user): array
    {
        [$start, $end] = $this->usage->cycle($user);
        $cap = (int) $user->currentPlan()['transcriptionMinutes'];
        $used = (int) AiClipRun::query()->where('user_id', $user->id)->where('answered', '>', 0)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum('minutes');

        return ['cap' => $cap, 'used' => $used, 'left' => max(0, $cap - $used), 'renews' => $end->timezone(MeetTime::HOME)->format('F j')];
    }

    /**
     * A new run for a video of $in['seconds'] (its fingerprint $in['subject']). A count of ALL_CLIPS keeps every good clip.
     *
     * @param  array{seconds: float|int, subject: string, platform: string, min: int, max: int, count: int, language?: string|null}  $in
     *
     * @throws AiClipsRefused
     */
    public function start(User $user, array $in): AiClipRun
    {
        if (! $user->currentPlan()['aiClips']) {
            throw new AiClipsRefused('AI clips come with a paid plan. Upgrade to let the AI find the best clips in your videos.', 403);
        }
        if (! $this->ai->ready()) {
            throw new AiClipsRefused('AI clips are not available just now. Try again later.', 503);
        }
        $platform = (string) $in['platform'];
        $most = self::PLATFORMS[$platform][1];
        $max = min($most, (int) $in['max']);
        $min = min((int) $in['min'], $max - 5);
        if ($min < 5) {
            throw new AiClipsRefused('Make the clips at least 10 seconds long.');
        }
        $seconds = (int) ceil((float) $in['seconds']);
        if ($seconds < $min) {
            throw new AiClipsRefused('This video is shorter than one clip: choose shorter clips.');
        }

        [$start, $end] = $this->usage->cycle($user);
        $readBefore = AiClipRun::query()->where('user_id', $user->id)->where('subject', $in['subject'])->where('answered', '>', 0)
            ->whereBetween('seconds', [$seconds - 2, $seconds + 2])->where('created_at', '>=', $start)->where('created_at', '<', $end)->exists();
        $minutes = $readBefore ? 0 : (int) ceil($seconds / 60);
        $left = $this->minutes($user);
        if ($minutes > $left['left']) {
            throw new AiClipsRefused($left['left'] > 0
                ? 'This video is '.$minutes.' minutes long, and your plan has '.$left['left'].' minutes of AI clips left this month (more on '.$left['renews'].').'
                : 'Your plan’s '.$left['cap'].' minutes of AI clips for this month are used. More on '.$left['renews'].'.', 429);
        }

        $windows = (int) ceil($seconds / self::WINDOW);
        $all = (int) $in['count'] === self::ALL_CLIPS;

        return AiClipRun::create([
            'user_id' => $user->id,
            'token' => Str::random(40),
            'subject' => (string) $in['subject'],
            'seconds' => $seconds,
            'minutes' => $minutes,
            'calls' => 0,
            // every good clip: the pick is asked once for each few clips found, at most 120 of them
            'calls_allowed' => $windows * 2 + 4 + ($all ? 2 * min((int) ceil(120 / self::ALL_AT_ONCE), $windows) : 0),
            'platform' => $platform,
            'settings' => [
                'min' => $min,
                'max' => $max,
                'count' => $all ? self::ALL_CLIPS : max(1, min(self::MOST_CLIPS, (int) $in['count'])),
                'language' => array_key_exists((string) ($in['language'] ?? ''), self::LANGUAGES) ? (string) ($in['language'] ?? '') : '',
            ],
        ]);
    }

    /**
     * The best clips in one part of the video: [from, to] s, what is said there ([start, end, words] each) and pictures ([t, jpeg]).
     *
     * @param  array{from: float, to: float, lines: list<array{0: float, 1: float, 2: string}>, pictures?: list<array{t: float, jpeg: string}>}  $in
     * @return list<array{start: float, end: float, title: string, hook: string, why: string, score: int, focus: float}>
     *
     * @throws AiClipsRefused|AiUnavailable
     */
    public function window(AiClipRun $run, array $in): array
    {
        $from = max(0.0, (float) $in['from']);
        $to = min((float) $run->seconds + 1, (float) $in['to']);
        $lines = [];
        foreach ($in['lines'] as $line) {
            $a = (float) $line[0];
            $b = (float) $line[1];
            $words = self::words((string) $line[2], 500);
            if ($words !== '' && $b > $a && $a >= $from - 1 && $b <= $to + 1) {
                $lines[] = [$a, $b, $words];
            }
        }
        // nothing said here: no clip can start and end on words
        if ($lines === []) {
            return [];
        }
        $this->spend($run);

        $s = $run->settings;
        [$where] = self::PLATFORMS[$run->platform];
        $windows = max(1, (int) ceil($run->seconds / self::WINDOW));
        $all = $s['count'] === self::ALL_CLIPS;
        $most = $all ? self::ALL_AT_ONCE : max(2, min(6, (int) ceil(2 * $s['count'] / $windows) + 1));
        $text = 'Where they go: '.$where.'. Each clip '.$s['min'].' to '.$s['max'].' seconds long.'."\n"
            .'The whole video is '.self::clock($run->seconds).' long. This part runs from '.self::clock($from).' ('.round($from).' s) to '.self::clock($to).' ('.round($to).' s).'."\n"
            .($all ? 'Find every clip good enough to post that starts and ends inside this part, at most '.$most.'.' : 'Find at most '.$most.' clips that start and end inside this part.')."\n\n"
            .'What is said (start and end in seconds from the start of the whole video, then the words):'."\n";
        foreach ($lines as [$a, $b, $words]) {
            $text .= '['.number_format($a, 1, '.', '').'–'.number_format($b, 1, '.', '').'] '.$words."\n";
        }
        $parts = [['text' => mb_substr($text, 0, 40000)]];
        foreach (array_slice($in['pictures'] ?? [], 0, 10) as $picture) {
            $jpeg = (string) $picture['jpeg'];
            if (! str_starts_with($jpeg, '/9j/') || base64_decode($jpeg, true) === false) {
                continue;
            }
            $parts[] = ['text' => 'Picture at '.round((float) $picture['t']).' s:'];
            $parts[] = ['jpeg' => $jpeg];
        }

        $answer = $this->ask($run, $this->windowSystem($run), $parts, self::WINDOW_SCHEMA, 'clips.window', 4000);
        $clips = [];
        foreach ((array) ($answer['clips'] ?? []) as $clip) {
            if (! is_array($clip)) {
                continue;
            }
            $a = max($from, (float) ($clip['start'] ?? 0));
            $b = min($to, (float) ($clip['end'] ?? 0));
            $length = $b - $a;
            // far off the lengths asked: the browser can't make a clip of it
            if ($length < $s['min'] * 0.6 || $length > $s['max'] * 1.3) {
                continue;
            }
            $clips[] = [
                'start' => round($a, 2),
                'end' => round($b, 2),
                'title' => self::words((string) ($clip['title'] ?? ''), 80) ?: 'Clip at '.self::clock($a),
                'hook' => self::words((string) ($clip['hook'] ?? ''), 160),
                'why' => self::words((string) ($clip['why'] ?? ''), 220),
                'score' => max(0, min(100, (int) ($clip['score'] ?? 0))),
                'focus' => round(max(0.0, min(1.0, is_numeric($clip['focus'] ?? null) ? (float) $clip['focus'] : 0.5)), 3),
            ];
        }

        return array_slice($clips, 0, 8);
    }

    /**
     * The best of every window's clips for the whole video, best first, each with a title and a caption.
     *
     * @param  list<array{id: int, start: float, end: float, score: int, title: string, hook?: string|null, why?: string|null, says?: string|null}>  $candidates
     * @return list<array{id: int, title: string, caption: string, why: string}>
     *
     * @throws AiClipsRefused|AiUnavailable
     */
    public function pick(AiClipRun $run, array $candidates): array
    {
        $s = $run->settings;
        $known = [];
        $all = $s['count'] === self::ALL_CLIPS;
        $text = 'The whole video is '.self::clock($run->seconds).' long. '.($all ? 'Keep every clip here that is good enough to post as ' : 'Choose the '.$s['count'].' best clips to post as ').self::PLATFORMS[$run->platform][0].".\n\n".($all ? 'Some of the clips found in it:' : 'The clips found in it:')."\n";
        foreach ($candidates as $c) {
            $id = (int) $c['id'];
            $known[$id] = true;
            $text .= '#'.$id.' ['.number_format((float) $c['start'], 1, '.', '').'–'.number_format((float) $c['end'], 1, '.', '').' s, '.round((float) $c['end'] - (float) $c['start']).' s long] score '.(int) $c['score']
                .' · '.self::words((string) $c['title'], 80)
                .(($c['hook'] ?? '') !== '' ? ' · starts: '.self::words((string) $c['hook'], 160) : '')
                .(($c['why'] ?? '') !== '' ? ' · why: '.self::words((string) $c['why'], 220) : '')
                .(($c['says'] ?? '') !== '' ? "\n    says: ".self::words((string) $c['says'], 600) : '')."\n";
        }
        if ($known === []) {
            return [];
        }
        // one clip asked for, and found: nothing to choose between, but it still gets its caption
        $this->spend($run);
        $answer = $this->ask($run, $this->pickSystem($run), [['text' => mb_substr($text, 0, 60000)]], self::PICK_SCHEMA, 'clips.pick', 5000);

        $chosen = [];
        foreach ((array) ($answer['clips'] ?? []) as $clip) {
            $id = is_array($clip) ? (int) ($clip['id'] ?? -1) : -1;
            if (! isset($known[$id]) || isset($chosen[$id])) {
                continue;
            }
            $chosen[$id] = [
                'id' => $id,
                'title' => self::words((string) ($clip['title'] ?? ''), 80),
                'caption' => self::words((string) ($clip['caption'] ?? ''), 300),
                'why' => self::words((string) ($clip['why'] ?? ''), 220),
            ];
            if (! $all && count($chosen) >= $s['count']) {
                break;
            }
        }

        return array_values($chosen);
    }

    // ------------------------------------------------------------------

    /** One more AI call for this run, as long as it has calls left. */
    private function spend(AiClipRun $run): void
    {
        if (! $run->isOpen()) {
            throw new AiClipsRefused('This search for clips has ended. Start it again.', 410);
        }
        if ($run->calls >= $run->calls_allowed) {
            throw new AiClipsRefused('This search for clips has asked the AI as often as its video needs. Start it again.', 429);
        }
        $run->increment('calls');
    }

    /** @return array<string, mixed> */
    private function ask(AiClipRun $run, string $system, array $parts, array $schema, string $purpose, int $maxTokens): array
    {
        try {
            $answer = $this->ai->json($system, $parts, $schema, $purpose, $run->user, [
                'avoid' => $run->provider === AiRouter::GEMINI ? AiRouter::CLAUDE : null,
                'maxTokens' => $maxTokens,
            ]);
        } catch (AiUnavailable $e) {
            // the rest of this run goes to Gemini first, instead of waiting on Claude again
            if (in_array(AiRouter::CLAUDE, $e->failed, true)) {
                $run->forceFill(['provider' => AiRouter::GEMINI])->save();
            }

            throw $e;
        }
        $run->increment('answered');

        return $answer['data'];
    }

    private function windowSystem(AiClipRun $run): string
    {
        $s = $run->settings;
        $where = self::PLATFORMS[$run->platform][0];

        return 'You are a video editor for social media. In a longer video you find the moments that work on their own as short, tall videos for '.$where.', each '.$s['min'].' to '.$s['max'].' seconds long.'."\n"
            .'You get one part of the video at a time: what is said, with its times in seconds from the start of the whole video, and a few pictures from it with their times.'."\n"
            .'A good clip:'."\n"
            .'- hooks the viewer in its first 3 seconds: a question, a bold claim, a surprising fact, the start of a story, a strong feeling or a striking picture;'."\n"
            .'- makes sense without the rest of the video (no "as I said before", no missing set-up);'."\n"
            .'- ends on a complete thought, a punchline or a clear takeaway, never in the middle of a sentence;'."\n"
            .'- is '.$s['min'].' to '.$s['max'].' seconds long.'."\n"
            .'Start each clip where a line starts and end it where a line ends, with the times given. Clips may not overlap. Fewer, better clips beat many weak ones; when nothing in this part is good enough, give none.'."\n"
            .'For each clip give: start and end in seconds; a title of at most 60 characters in '.self::LANGUAGES[$s['language']].' (no hashtags, no quotation marks around it); hook: the clip\'s first words, at most 120 characters; why it works, in one short English sentence; a score from 0 to 100 for how well it would hold viewers on '.$where.' (80 or more: excellent; 60: good; under 40: weak); and focus: where across the picture the person or thing to keep in view is, when the clip is cropped tall, from 0 (the left edge) to 1 (the right edge), or 0.5 when it is in the middle or you have no pictures of it.';
    }

    private function pickSystem(AiClipRun $run): string
    {
        $s = $run->settings;
        $where = self::PLATFORMS[$run->platform][0];

        $choose = $s['count'] === self::ALL_CLIPS
            ? 'From clips found in one video, you keep every one good enough to post as '.$where.'.'."\n"
                .'Keep each clip that would make someone stop scrolling and works on its own. Leave out the weak ones (most clips scored under 50 are) and, where two overlap in time (clips found in neighbouring parts can), the worse one. Give the ones you keep in the order they come in the video; give none when none is good enough.'
            : 'From the clips found in one video, you choose the '.$s['count'].' best to post as '.$where.'.'."\n"
                .'Choose clips that do not overlap in time (clips found in neighbouring parts can: keep the better one), that show different moments or topics, and that would each make someone stop scrolling. Put the best first. Choose fewer when the rest are weak.';

        return 'You are a video editor for social media. '.$choose."\n"
            .'For each one give: its id (the number after #); a title of at most 60 characters in '.self::LANGUAGES[$s['language']].', better than the one it has if you can (no hashtags, no quotation marks around it); a caption for the post of at most 150 characters in the same language, then 2 to 4 fitting hashtags; and why it was chosen, in one short English sentence.';
    }

    /** Plain words: no tags, no runs of spaces, at most $most characters. */
    private static function words(string $text, int $most): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

        return mb_strlen($text) > $most ? rtrim(mb_substr($text, 0, $most - 1)).'…' : $text;
    }

    /** 754 → 12:34 (1:02:03 past an hour). */
    private static function clock(float|int $seconds): string
    {
        $s = (int) round($seconds);

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }
}
