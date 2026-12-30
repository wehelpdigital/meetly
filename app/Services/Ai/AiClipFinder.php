<?php

namespace App\Services\Ai;

use App\Models\AiClipRun;
use App\Models\User;
use App\Services\Usage\UsageMeter;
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
 * and, for clips already made, captions(): a caption and hashtags for each post, written
 * in the tone, voice and length asked (CAPTION_STYLE), with what the AI understood of it.
 *
 * Credits (AiCredits): reading a video costs 1 AI credit a minute, the plan's credits for
 * the month first, then packs bought; captions 1 for every 5 clips. A run counts once the
 * AI has answered it, and the same edit read again in the same cycle is free.
 *
 * How the AI runs is the person's choice (AiConnection): LemonJuice's AI with credits,
 * their own Claude or Gemini key (no credits), or the AI on their computer (no credits:
 * each step first answers with what to ask, AiAskLocal, and the browser sends the same
 * step again with the answer). Admins use LemonJuice's AI with no limit. Paid plans only.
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

    /**
     * How captions are written: [key => what the AI is told], per choice. Keep in step with the editor's caption window
     * (studio-aiclips.js, CAPTION_STYLE).
     */
    public const CAPTION_STYLE = [
        'tone' => [
            'friendly' => 'friendly and warm', 'professional' => 'professional and clear', 'funny' => 'funny and playful',
            'bold' => 'bold and confident', 'inspiring' => 'inspiring and uplifting', 'calm' => 'calm and thoughtful',
        ],
        'voice' => [
            'i' => 'in the first person, as "I"', 'we' => 'as "we" (a team, a show or a business)',
            'brand' => 'as the page or brand, talking to the viewer, without "I" or "we"',
        ],
        'goal' => [
            'views' => 'get it watched to the end and shared', 'comments' => 'get people to comment: end with a short question',
            'follows' => 'get people to follow for more', 'click' => 'get people to visit the link: say where it is, such as "link in bio"',
            'teach' => 'teach one clear, useful thing', 'sell' => 'make people want the product or service, without sounding pushy',
        ],
        'length' => ['short' => 'one short line, at most 80 characters', 'medium' => 'one or two sentences, at most 180 characters', 'long' => 'a short paragraph, at most 400 characters'],
        'emojis' => ['none' => 'no emojis', 'few' => 'one or two fitting emojis', 'many' => 'several fitting emojis'],
        'hashtags' => ['none' => 'no hashtags (an empty list)', 'few' => '2 to 4 fitting hashtags', 'many' => '6 to 10 fitting hashtags'],
    ];

    /** The style used when none is chosen. */
    public const CAPTION_DEFAULTS = ['tone' => 'friendly', 'voice' => 'i', 'goal' => 'views', 'length' => 'medium', 'emojis' => 'few', 'hashtags' => 'few', 'language' => '', 'extra' => ''];

    /** Clips one captions() call writes for: its answer must come inside the request limit. */
    public const CAPTIONS_AT_ONCE = 10;

    private const CAPTIONS_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['captions'],
        'properties' => ['captions' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['id', 'caption', 'hashtags'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'caption' => ['type' => 'string'],
                'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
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

    /** What "no limit" is sent as, for a run that uses no credits. */
    public const NO_LIMIT = 1_000_000;

    public function __construct(private AiRouter $ai, private UsageMeter $usage, private AiCredits $credits) {}

    /**
     * What the editor needs to offer the AI features: the plan has them, how the AI runs (mode), it is set up,
     * the AI credits left (the month's and the packs'; NO_LIMIT when the run uses none) and when the month's renew.
     *
     * @return array{plan: bool, ready: bool, mode: string, cap: int, month: int, bought: int, left: int, renews: string, window: int, perCaptions: int, canBuy: bool}
     */
    public function forEditor(User $user): array
    {
        $mode = AiConnection::mode($user);
        $credits = $this->credits->summary($user);

        return [
            'plan' => (bool) $user->currentPlan()['aiClips'],
            'ready' => in_array($mode, [AiConnection::OWN, AiConnection::LOCAL], true) || $this->ai->ready(),
            'mode' => $mode,
            'cap' => $credits['cap'],
            'month' => $credits['month'],
            'bought' => $credits['bought'],
            'left' => $mode === AiConnection::CREDITS ? $credits['left'] : self::NO_LIMIT,
            'renews' => $credits['renews'],
            'window' => self::WINDOW,
            'perCaptions' => AiCredits::CLIPS_PER_CREDIT,
            'canBuy' => $this->credits->canBuy($user),
        ];
    }

    /**
     * The plan's AI credits in this usage cycle, and when they renew.
     *
     * @return array{cap: int, used: int, left: int, renews: string}
     */
    public function minutes(User $user): array
    {
        return $this->credits->monthly($user);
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
        $mode = $this->mode($user);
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
        $readBefore = AiClipRun::query()->where('user_id', $user->id)->where('subject', $in['subject'])->where('answered', '>', 0)->where('mode', $mode)
            ->whereBetween('seconds', [$seconds - 2, $seconds + 2])->where('created_at', '>=', $start)->where('created_at', '<', $end)->exists();
        // own key, the computer's AI: no credits; an admin's are written down but never counted
        $minutes = $readBefore || ! in_array($mode, [AiConnection::CREDITS, AiConnection::ADMIN], true) ? 0 : (int) ceil($seconds / 60);
        $bought = 0;
        if ($mode === AiConnection::CREDITS) {
            $paid = $this->credits->plan($user, $minutes);
            if ($paid === null) {
                throw new AiClipsRefused($this->credits->shortBy($user, $minutes, 'This '.$minutes.'-minute video'), 429);
            }
            $bought = $paid['bought'];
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
            'mode' => $mode,
            'bought' => $bought,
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
     * $in['answer']: the AI on the computer's answer (AiConnection::LOCAL), sent with the same step again.
     *
     * @param  array{from: float, to: float, lines: list<array{0: float, 1: float, 2: string}>, pictures?: list<array{t: float, jpeg: string}>, answer?: array|null}  $in
     * @return list<array{start: float, end: float, title: string, hook: string, why: string, score: int, focus: float}>
     *
     * @throws AiClipsRefused|AiUnavailable|AiAskLocal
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

        $answer = $this->ask($run, $this->windowSystem($run), $parts, self::WINDOW_SCHEMA, 'clips.window', 4000, $in['answer'] ?? null);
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
     * @param  array|null  $local  the AI on the computer's answer (AiConnection::LOCAL)
     * @return list<array{id: int, title: string, caption: string, why: string}>
     *
     * @throws AiClipsRefused|AiUnavailable|AiAskLocal
     */
    public function pick(AiClipRun $run, array $candidates, ?array $local = null): array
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
        $answer = $this->ask($run, $this->pickSystem($run), [['text' => mb_substr($text, 0, 60000)]], self::PICK_SCHEMA, 'clips.pick', 5000, $local);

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

    /**
     * A caption and hashtags for each clip's post, written as $in['style'] asks, from what the AI understood of it
     * (its title, why it works, what is said). $in['answer']: the AI on the computer's answer (AiConnection::LOCAL).
     *
     * @param  array{platform: string, clips: list<array{id: int, title: string, why?: string|null, says?: string|null, caption?: string|null}>, style?: array<string, string|null>, answer?: array|null}  $in
     * @return array{captions: list<array{id: int, caption: string, hashtags: list<string>}>, credits: int}
     *
     * @throws AiClipsRefused|AiUnavailable|AiAskLocal
     */
    public function captions(User $user, array $in): array
    {
        $mode = $this->mode($user);
        $platform = isset(self::PLATFORMS[(string) $in['platform']]) ? (string) $in['platform'] : 'own';
        $style = self::style((array) ($in['style'] ?? []));
        $clips = array_slice(array_values((array) $in['clips']), 0, self::CAPTIONS_AT_ONCE);
        $known = [];
        $text = 'Where they are posted: '.self::PLATFORMS[$platform][0].'.

The clips:
';
        foreach ($clips as $c) {
            $id = (int) $c['id'];
            $known[$id] = true;
            $text .= '#'.$id.' · '.self::words((string) $c['title'], 120)
                .(($c['why'] ?? '') !== '' ? '
    what it is about: '.self::words((string) $c['why'], 300) : '')
                .(($c['says'] ?? '') !== '' ? '
    what is said: '.self::words((string) $c['says'], 1500) : '')
                .(($c['caption'] ?? '') !== '' ? '
    its caption now: '.self::words((string) $c['caption'], 600) : '').'
';
        }
        if ($known === []) {
            return ['captions' => [], 'credits' => 0];
        }
        $system = $this->captionsSystem($platform, $style);
        $parts = [['text' => mb_substr($text, 0, 30000)]];

        $cost = 0;
        if ($mode === AiConnection::LOCAL) {
            $answer = $in['answer'] ?? null;
            if (! is_array($answer)) {
                throw AiAskLocal::for($system, $parts, self::CAPTIONS_SCHEMA);
            }
        } else {
            $cost = in_array($mode, [AiConnection::CREDITS, AiConnection::ADMIN], true) ? AiCredits::forCaptions(count($known)) : 0;
            $bought = 0;
            if ($mode === AiConnection::CREDITS) {
                $paid = $this->credits->plan($user, $cost);
                if ($paid === null) {
                    throw new AiClipsRefused($this->credits->shortBy($user, $cost, 'Writing '.count($known).' caption'.(count($known) === 1 ? '' : 's')), 429);
                }
                $bought = $paid['bought'];
            }
            $run = AiClipRun::create([
                'user_id' => $user->id,
                'token' => Str::random(40),
                'subject' => hash('sha256', 'captions:'.Str::random(24)),
                'seconds' => 0,
                'minutes' => $cost,
                'calls' => 0,
                'calls_allowed' => 2,
                'platform' => $platform,
                'mode' => $mode,
                'bought' => $bought,
                'settings' => ['kind' => 'captions', 'clips' => count($known)] + $style,
            ]);
            $this->spend($run);
            $answer = $this->ask($run, $system, $parts, self::CAPTIONS_SCHEMA, 'clips.captions', 4000);
        }

        $most = ['short' => 120, 'medium' => 260, 'long' => 600][$style['length']];
        $tags = ['none' => 0, 'few' => 5, 'many' => 12][$style['hashtags']];
        $out = [];
        foreach ((array) ($answer['captions'] ?? []) as $c) {
            $id = is_array($c) ? (int) ($c['id'] ?? -1) : -1;
            if (! isset($known[$id]) || isset($out[$id])) {
                continue;
            }
            $hashtags = [];
            foreach ((array) ($c['hashtags'] ?? []) as $tag) {
                $tag = preg_replace('/[^\p{L}\p{N}_]/u', '', (string) $tag);
                if ($tag !== '' && ! in_array('#'.$tag, $hashtags, true)) {
                    $hashtags[] = '#'.mb_substr($tag, 0, 40);
                }
            }
            $out[$id] = ['id' => $id, 'caption' => self::lines((string) ($c['caption'] ?? ''), $most), 'hashtags' => array_slice($hashtags, 0, $tags)];
        }

        return ['captions' => array_values($out), 'credits' => $cost];
    }

    /**
     * A caption style from what was sent: every choice one of CAPTION_STYLE's (else the default), the language one of LANGUAGES,
     * extra plain words.
     *
     * @return array{tone: string, voice: string, goal: string, length: string, emojis: string, hashtags: string, language: string, extra: string}
     */
    public static function style(array $in): array
    {
        $style = [];
        foreach (self::CAPTION_STYLE as $key => $choices) {
            $style[$key] = isset($choices[(string) ($in[$key] ?? '')]) ? (string) $in[$key] : self::CAPTION_DEFAULTS[$key];
        }
        $style['language'] = array_key_exists((string) ($in['language'] ?? ''), self::LANGUAGES) ? (string) ($in['language'] ?? '') : '';
        $style['extra'] = self::words((string) ($in['extra'] ?? ''), 300);

        return $style;
    }

    // ------------------------------------------------------------------

    /**
     * How this person's AI runs, once it may: a paid plan, and LemonJuice's AI set up when it is the one used.
     *
     * @throws AiClipsRefused
     */
    private function mode(User $user): string
    {
        if (! $user->currentPlan()['aiClips']) {
            throw new AiClipsRefused('The AI features come with a paid plan. Upgrade to let the AI find your best clips and write their captions.', 403);
        }
        $mode = AiConnection::mode($user);
        if (in_array($mode, [AiConnection::CREDITS, AiConnection::ADMIN], true) && ! $this->ai->ready()) {
            throw new AiClipsRefused('LemonJuice’s AI is not available just now. Try again later, or use your own AI key or the AI on your computer (Settings › AI).', 503);
        }

        return $mode;
    }

    /** One more AI call for this run, as long as it has calls left (the AI on the computer costs nothing: not counted). */
    private function spend(AiClipRun $run): void
    {
        if (! $run->isOpen()) {
            throw new AiClipsRefused('This search for clips has ended. Start it again.', 410);
        }
        if ($run->mode === AiConnection::LOCAL) {
            return;
        }
        if ($run->calls >= $run->calls_allowed) {
            throw new AiClipsRefused('This search for clips has asked the AI as often as its video needs. Start it again.', 429);
        }
        $run->increment('calls');
    }

    /**
     * Asks the run's AI. On the computer (AiConnection::LOCAL): what to ask first (AiAskLocal), then $local, its answer.
     *
     * @return array<string, mixed>
     */
    private function ask(AiClipRun $run, string $system, array $parts, array $schema, string $purpose, int $maxTokens, ?array $local = null): array
    {
        if ($run->mode === AiConnection::LOCAL) {
            if ($local === null) {
                throw AiAskLocal::for($system, $parts, $schema);
            }
            $this->answered($run);

            return $local;
        }
        $own = null;
        if ($run->mode === AiConnection::OWN) {
            $own = AiConnection::ownKey($run->user);
            if ($own === null) {
                throw new AiUnavailable('Your own AI key is not saved any more. Add it again in Settings › AI.', false);
            }
        }
        try {
            $answer = $this->ai->json($system, $parts, $schema, $purpose, $run->user, [
                'avoid' => $run->provider === AiRouter::GEMINI ? AiRouter::CLAUDE : null,
                'maxTokens' => $maxTokens,
                'own' => $own,
            ]);
        } catch (AiUnavailable $e) {
            // the rest of this run goes to Gemini first, instead of waiting on Claude again
            if (in_array(AiRouter::CLAUDE, $e->failed, true)) {
                $run->forceFill(['provider' => AiRouter::GEMINI])->save();
            }

            throw $e;
        }
        $this->answered($run);

        return $answer['data'];
    }

    /** The AI answered: counted, and the first answer takes the run's credits from packs. */
    private function answered(AiClipRun $run): void
    {
        $first = (int) $run->answered === 0;
        $run->increment('answered');
        if ($first) {
            $this->credits->charge($run);
        }
    }

    private function captionsSystem(string $platform, array $style): string
    {
        $s = self::CAPTION_STYLE;

        return 'You write the captions of short videos posted on '.self::PLATFORMS[$platform][0].'. For each clip you get its title, what it is about and what is said in it.'."\n"
            .'Write each caption in '.self::LANGUAGES[$style['language']].', '.$s['tone'][$style['tone']].', '.$s['voice'][$style['voice']].'. Its goal: '.$s['goal'][$style['goal']].'.'."\n"
            .'Length: '.$s['length'][$style['length']].', with '.$s['emojis'][$style['emojis']].'. Start with a hook that makes someone stop scrolling. Say only what the clip really says: no made-up facts, numbers or promises. No hashtags inside the caption.'."\n"
            .'Hashtags: '.$s['hashtags'][$style['hashtags']].', without the # sign, no spaces in them, fitting the clip and where it is posted.'."\n"
            .($style['extra'] !== '' ? 'Also: '.$style['extra']."\n" : '')
            .'For each clip give its id (the number after #), the caption and the hashtags. When a clip has a caption now, write a better one in the style asked.';
    }

    /** Plain words that may keep their line breaks (at most 2 in a row), at most $most characters. */
    private static function lines(string $text, int $most): string
    {
        $text = trim((string) preg_replace(["/[ \t]+/u", "/\n{3,}/u"], [' ', "\n\n"], str_replace("\r", '', strip_tags($text))));

        return mb_strlen($text) > $most ? rtrim(mb_substr($text, 0, $most - 1)).'…' : $text;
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
