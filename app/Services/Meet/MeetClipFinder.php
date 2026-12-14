<?php

namespace App\Services\Meet;

use App\Models\MeetClip;
use App\Models\MeetRecording;
use App\Support\Text;
use RuntimeException;

/**
 * What AI makes of a recording's transcript (ported from DS AXIS's Meet module):
 *
 *   clips()  moments that work on their own as Reels / Shorts / TikToks
 *            (20-75 s), with an on-screen hook, a post caption and hashtags.
 *            A long transcript is read in ~40-minute windows. Times are
 *            snapped to the transcript's segments, overlaps dropped (the
 *            higher score stays), and the earlier AI ideas that were never
 *            made are replaced (made and hand-made clips stay).
 *   notes()  the AI summary (the recording page's Summarize) and show notes:
 *            title, summary (a short overview), takeaways (the key points),
 *            decisions, actions (action items, with who does each when it was
 *            said), a YouTube-ready description with chapter lines
 *            ("00:00 Intro"), chapters, quotes, tags.
 *
 * The words come from App\Support\Text::complete (OpenAI or Gemini, whichever has a key).
 * Only on plans with AI clips (Starter and up): the callers check the plan.
 */
class MeetClipFinder
{
    /** Seconds of transcript per request. */
    public const WINDOW = 2400;

    public const MIN_LEN = 20;

    public const MAX_LEN = 75;

    /** The most transcript text one request carries (about 90k tokens). */
    private const MAX_CHARS = 360000;

    /** @return MeetClip[] the new AI clips, best first */
    public static function clips(MeetRecording $rec): array
    {
        $segments = self::segments($rec);
        $duration = self::duration($rec, $segments);
        $windows = [];
        for ($from = 0; $from < $duration; $from += self::WINDOW) {
            $to = $from + self::WINDOW;
            // a short tail joins the window before
            if ($duration - $to < 600) {
                $to = $duration + 1;
            }
            $windows[] = [$from, $to];
            if ($to > $duration) {
                break;
            }
        }

        $system = 'You are a social video producer. From the transcript of a recorded online meeting or podcast, you pick the moments that work ON THEIR OWN as short vertical videos (Instagram Reels, YouTube Shorts, TikTok) for the people the meeting is for (most Meetly users are in the Philippines: teams, classes, coaches and creators; Taglish is fine).'
            ."\nA good moment is a strong opinion, a surprising fact or number, a clear tip or how-to, a short story with a point, a funny or emotional beat, or a line people would quote. It must make sense without the rest of the talk, start right where a thought begins (never on \"and so\" or half a sentence) and end when the point lands."
            ."\nRules: pick 3 to 8 moments; each ".self::MIN_LEN.' to '.self::MAX_LEN.' seconds long; never overlapping; use the times exactly as the transcript gives them (minutes:seconds from the start of the recording; minutes can go past 59). Never invent anything that was not said.'
            ."\nFor each moment write: title (at most 80 characters, says what it is about), hook (at most 70 characters, the words on screen in its first seconds: a curiosity gap or a bold claim, with the one key word wrapped in *stars*), caption (the post caption: one to three short lines and a question or call to action, no hashtags), hashtags (3 to 6, space separated, each starting with #), score (1 to 10: how well it holds a scrolling viewer), why (one sentence)."
            ."\nWrite the title, hook and caption in the language the speakers used."
            ."\nAnswer ONLY with JSON: [{\"start\": \"mm:ss\", \"end\": \"mm:ss\", \"title\": \"...\", \"hook\": \"...\", \"caption\": \"...\", \"hashtags\": \"#a #b #c\", \"score\": 8, \"why\": \"...\"}]";

        $ideas = [];
        foreach ($windows as $i => [$from, $to]) {
            $lines = self::lines($segments, $from, $to);
            if ($lines === '') {
                continue;
            }
            $user = 'Recording: '.($rec->title ?: 'Untitled')
                .($rec->room ? "\nRoom: ".$rec->room->title : '')
                ."\nLength: ".self::stamp($duration)
                .(count($windows) > 1 ? "\nThis is part ".($i + 1).' of '.count($windows).' of the transcript: from '.self::stamp($from).' to '.self::stamp(min($to, $duration)).'. Pick moments only from this part.' : '')
                ."\n\nTranscript ([minutes:seconds] Speaker: words):\n".$lines;
            $answer = Text::complete($system, $user, 3000, 0.6);
            $rows = Text::json($answer);
            if (! is_array($rows)) {
                if (count($windows) === 1) {
                    throw new RuntimeException('The AI did not give usable clip ideas. Try again.');
                }

                continue;
            }
            foreach (array_slice($rows, 0, 10) as $row) {
                if (is_array($row) && ($idea = self::idea($row, $segments, $duration))) {
                    $ideas[] = $idea;
                }
            }
        }

        // the best first; a moment overlapping a better one goes, as does one already made or marked by hand
        usort($ideas, fn ($a, $b) => [$b['score'], $a['startSec']] <=> [$a['score'], $b['startSec']]);
        $keep = MeetClip::active()->where('recordingId', $rec->id)
            ->where(fn ($q) => $q->where('status', 'made')->orWhere('source', 'manual'))
            ->get(['startSec', 'endSec'])->map(fn ($c) => ['startSec' => (float) $c->startSec, 'endSec' => (float) $c->endSec, 'kept' => true])->all();
        $chosen = [];
        foreach ($ideas as $idea) {
            $clash = false;
            foreach (array_merge($keep, $chosen) as $other) {
                $overlap = min($idea['endSec'], $other['endSec']) - max($idea['startSec'], $other['startSec']);
                $shorter = min($idea['endSec'] - $idea['startSec'], $other['endSec'] - $other['startSec']);
                if (! empty($other['kept']) ? $overlap > 0.5 * $shorter : $overlap > 2) {
                    $clash = true;
                    break;
                }
            }
            if (! $clash) {
                $chosen[] = $idea;
            }
            if (count($chosen) >= 8 * count($windows)) {
                break;
            }
        }
        if (! $chosen && ! $ideas) {
            throw new RuntimeException('The AI found no moments that fit a reel (20 to 75 seconds) in this recording.');
        }

        // the old ideas that were never made give way to the new ones
        MeetClip::active()->where('recordingId', $rec->id)->where('source', 'ai')->where('status', 'idea')->update(['delete_status' => 'deleted']);
        $made = [];
        foreach ($chosen as $idea) {
            $made[] = MeetClip::create($idea + [
                'recordingId' => $rec->id,
                'usersId' => $rec->usersId,
                'source' => 'ai',
                'status' => 'idea',
                'delete_status' => 'active',
            ]);
        }

        return $made;
    }

    /** One AI idea checked: times snapped to the transcript and kept 20-75 s; null when it does not hold. */
    public static function idea(array $row, array $segments, float $duration): ?array
    {
        $start = MeetTranscriber::seconds($row['start'] ?? null);
        $end = MeetTranscriber::seconds($row['end'] ?? null);
        if ($start === null || $end === null || $end <= $start || $start >= $duration) {
            return null;
        }
        [$start, $end] = self::snap($segments, $start, min($end, $duration), $duration);
        $len = $end - $start;
        if ($len < 10 || $len > 120) {
            return null;
        }
        $title = self::clean($row['title'] ?? '', 150);
        $hook = self::clean($row['hook'] ?? '', 70);
        if ($title === '' && $hook === '') {
            return null;
        }

        return [
            'startSec' => round($start, 2),
            'endSec' => round($end, 2),
            'title' => $title !== '' ? $title : str_replace('*', '', $hook),
            'hook' => $hook !== '' ? $hook : mb_substr($title, 0, 70),
            'caption' => mb_substr(trim(str_replace(['**', '__'], '', (string) ($row['caption'] ?? ''))), 0, 2000),
            'hashtags' => self::hashtags($row['hashtags'] ?? ''),
            'score' => max(1, min(10, (int) round((float) ($row['score'] ?? 5)))),
            'reason' => self::clean($row['why'] ?? ($row['reason'] ?? ''), 500),
        ];
    }

    /**
     * [start, end] moved onto the transcript: the start to the beginning of
     * the segment it falls in (or the next one, in a pause), the end to the end
     * of its segment; then kept between MIN_LEN and MAX_LEN where the
     * segments allow, and inside the recording.
     */
    public static function snap(array $segments, float $start, float $end, float $duration): array
    {
        if (! $segments) {
            return [max(0.0, (float) $start), min((float) $duration, (float) $end)];
        }
        $s = $start;
        foreach ($segments as $seg) {
            if ($seg['e'] > $start + 0.05) {
                // back to where its sentence starts (not far), or on to one starting just after
                $s = $seg['s'] <= $start ? ($start - $seg['s'] <= 8 ? (float) $seg['s'] : $start) : ($seg['s'] - $start < 4 ? (float) $seg['s'] : $start);
                break;
            }
        }
        $e = $end;
        foreach ($segments as $seg) {
            if ($seg['e'] >= $end - 0.5 && $seg['s'] < $end) {
                $e = $seg['e'] - $end <= 8 ? (float) $seg['e'] : $end;
                break;
            }
        }
        if ($e - $s > self::MAX_LEN + 5) {
            // too long: end on the last segment end that fits
            $fit = null;
            foreach ($segments as $seg) {
                if ($seg['e'] > $s + 1 && $seg['e'] <= $s + self::MAX_LEN) {
                    $fit = (float) $seg['e'];
                }
            }
            $e = $fit ?? $s + self::MAX_LEN;
        }
        if ($e - $s < self::MIN_LEN - 3) {
            // too short: run on to the first segment end that makes it long enough
            foreach ($segments as $seg) {
                if ($seg['e'] >= $s + self::MIN_LEN && $seg['e'] <= $s + self::MAX_LEN) {
                    $e = (float) $seg['e'];
                    break;
                }
            }
        }

        return [max(0.0, (float) $s), min((float) $duration, (float) $e)];
    }

    /** The AI summary and show notes (see the class comment); the description ends with the chapter lines. */
    public static function notes(MeetRecording $rec): array
    {
        $segments = self::segments($rec);
        $duration = self::duration($rec, $segments);
        $lines = self::lines($segments, 0, INF);
        $system = 'You write the summary and notes of a recorded meeting, class, talk or podcast episode, from its transcript. Most Meetly users are in the Philippines: teams, classes, coaches and creators.'
            ."\nNever invent anything that was not said. Write in the language the speakers used (English, Filipino or Taglish)."
            ."\nAnswer ONLY with JSON: {\"title\": \"the episode title, at most 90 characters, specific, not clickbait\", \"summary\": \"a short overview: 2 to 4 sentences on what it was about and what came out of it\", \"takeaways\": [\"3 to 7 key points, one short sentence each\"], \"decisions\": [\"each thing that was decided or agreed, one short sentence each\"], \"actions\": [{\"task\": \"what someone will do\", \"owner\": \"who will do it, only if the transcript says so, else null\", \"due\": \"when, only if it was said, else null\"}], \"description\": \"a YouTube description: two short paragraphs on what the episode covers and who it helps, then one line inviting comments. No chapter list (it is added for you), no hashtags, no links.\", \"chapters\": [{\"start\": \"mm:ss\", \"title\": \"at most 60 characters\"}], \"quotes\": [{\"start\": \"mm:ss\", \"text\": \"a line said word for word\", \"speaker\": \"Name\"}], \"tags\": [\"8 to 15 keywords for YouTube, no #\"]}"
            ."\nDecisions and actions: only what was really decided or promised; empty lists when there were none (a talk or a class often has none). An owner is a speaker's name as the transcript gives it."
            ."\nChapters: 4 to 12 of them in order, the first at 00:00, at least 30 seconds apart, at the start of each topic. Quotes: 2 to 5. Times are minutes:seconds from the start of the recording, exactly as the transcript gives them (minutes can go past 59).";
        $user = 'Recording: '.($rec->title ?: 'Untitled')
            .($rec->room ? "\nRoom: ".$rec->room->title.($rec->room->description ? ' ('.mb_substr(trim((string) $rec->room->description), 0, 300).')' : '') : '')
            ."\nLength: ".self::stamp($duration)
            ."\n\nTranscript ([minutes:seconds] Speaker: words):\n".$lines;
        $answer = Text::complete($system, $user, 4000, 0.5);
        $json = Text::object($answer);
        if (! $json) {
            throw new RuntimeException('The AI did not give a usable summary. Try again.');
        }

        // chapters: in order, the first at 0, at least 10 s apart, inside the recording
        $chapters = [];
        foreach ((array) ($json['chapters'] ?? []) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $t = MeetTranscriber::seconds($c['start'] ?? ($c['t'] ?? null));
            $title = self::clean($c['title'] ?? '', 80);
            if ($t !== null && $title !== '' && $t < max(1, $duration - 5)) {
                $chapters[] = ['t' => round($t, 2), 'title' => $title];
            }
        }
        usort($chapters, fn ($a, $b) => $a['t'] <=> $b['t']);
        $kept = [];
        foreach ($chapters as $i => $c) {
            if (! $kept) {
                $c['t'] = 0;
                $kept[] = $c;
            } elseif ($c['t'] - end($kept)['t'] >= 10) {
                $kept[] = $c;
            }
        }
        $chapters = array_slice($kept, 0, 25);

        $quotes = [];
        foreach ((array) ($json['quotes'] ?? []) as $q) {
            if (! is_array($q)) {
                continue;
            }
            $text = self::clean($q['text'] ?? '', 300);
            if ($text === '') {
                continue;
            }
            $t = MeetTranscriber::seconds($q['start'] ?? ($q['t'] ?? null));
            $t = $t !== null ? min($t, $duration) : null;
            $speaker = self::clean($q['speaker'] ?? '', 80);
            if ($speaker === '' && $t !== null) {
                $speaker = (string) (self::segmentAt($segments, $t)['speaker'] ?? '');
            }
            $quotes[] = ['t' => $t !== null ? round($t, 2) : null, 'text' => trim($text, ' "“”'), 'speaker' => $speaker !== '' ? $speaker : null];
        }

        $tags = [];
        foreach ((array) ($json['tags'] ?? []) as $tag) {
            $tag = self::clean(ltrim(is_string($tag) ? $tag : '', '#'), 40);
            if ($tag !== '' && ! in_array(mb_strtolower($tag), array_map('mb_strtolower', $tags), true)) {
                $tags[] = $tag;
            }
        }
        $takeaways = array_values(array_filter(array_map(fn ($t) => self::clean(is_string($t) ? $t : '', 240), (array) ($json['takeaways'] ?? []))));
        $decisions = array_values(array_filter(array_map(fn ($t) => self::clean(is_string($t) ? $t : '', 300), (array) ($json['decisions'] ?? []))));
        $actions = [];
        foreach ((array) ($json['actions'] ?? []) as $a) {
            $task = self::clean(is_array($a) ? ($a['task'] ?? ($a['text'] ?? '')) : $a, 300);
            if ($task === '') {
                continue;
            }
            $owner = is_array($a) ? self::clean($a['owner'] ?? '', 80) : '';
            $due = is_array($a) ? self::clean($a['due'] ?? '', 80) : '';
            $none = fn (string $v) => $v === '' || in_array(mb_strtolower($v), ['null', 'none', 'n/a', 'unknown', '-'], true);
            $actions[] = ['task' => $task, 'owner' => $none($owner) ? null : $owner, 'due' => $none($due) ? null : $due];
        }

        $about = trim(str_replace(['**', '__'], '', (string) ($json['description'] ?? '')));
        // the AI's own chapter lines (if it wrote some anyway) give way to the checked ones
        $about = trim(preg_replace('/^\s*\(?\d{1,2}:\d{2}(?::\d{2})?\)?\s*[-–—:]?\s+.*$/m', '', $about));
        $about = trim(preg_replace("/\n{3,}/", "\n\n", $about));
        $description = $about;
        if ($chapters) {
            $long = $duration >= 3600;
            $description .= ($description !== '' ? "\n\n" : '')."Chapters\n".implode("\n", array_map(
                fn ($c) => ($c['t'] == 0 ? ($long ? '0:00:00' : '00:00') : MeetTranscriber::clock($c['t'])).' '.$c['title'],
                $chapters
            ));
        }

        return [
            'title' => self::clean($json['title'] ?? '', 150) ?: (string) $rec->title,
            'summary' => self::clean($json['summary'] ?? '', 1000),
            'description' => mb_substr($description, 0, 4900),
            'chapters' => $chapters,
            'takeaways' => array_slice($takeaways, 0, 10),
            'decisions' => array_slice($decisions, 0, 15),
            'actions' => array_slice($actions, 0, 25),
            'quotes' => array_slice($quotes, 0, 8),
            'tags' => array_slice($tags, 0, 15),
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** The transcript, or a message for the owner when there is none. */
    private static function segments(MeetRecording $rec): array
    {
        $out = [];
        foreach ((array) $rec->json('transcript') as $seg) {
            if (is_array($seg) && isset($seg['s'], $seg['text']) && trim((string) $seg['text']) !== '') {
                $out[] = ['s' => (float) $seg['s'], 'e' => (float) ($seg['e'] ?? $seg['s']), 'text' => trim((string) $seg['text']), 'speaker' => $seg['speaker'] ?? null];
            }
        }
        if (! $out) {
            throw new RuntimeException('Make the transcript first.');
        }
        usort($out, fn ($a, $b) => $a['s'] <=> $b['s']);

        return $out;
    }

    private static function duration(MeetRecording $rec, array $segments): float
    {
        $last = $segments ? max(array_column($segments, 'e')) : 0;

        return $rec->durationMs > 0 ? $rec->durationMs / 1000 : (float) $last;
    }

    /** "[mm:ss] Name: words" lines for segments starting in [from, to). */
    public static function lines(array $segments, float $from, float $to): string
    {
        $out = [];
        $chars = 0;
        foreach ($segments as $seg) {
            if ($seg['s'] < $from || $seg['s'] >= $to) {
                continue;
            }
            $line = '['.self::stamp($seg['s']).'] '.(($seg['speaker'] ?? null) ? $seg['speaker'].': ' : '').preg_replace('/\s+/u', ' ', (string) $seg['text']);
            $chars += strlen($line) + 1;
            if ($chars > self::MAX_CHARS) {
                break;
            }
            $out[] = $line;
        }

        return implode("\n", $out);
    }

    /** 75.4 → "01:15", 3725 → "62:05" (minutes past 59, like the transcript lines). */
    public static function stamp(float $sec): string
    {
        $sec = max(0, (int) floor($sec));

        return sprintf('%02d:%02d', intdiv($sec, 60), $sec % 60);
    }

    private static function segmentAt(array $segments, float $t): ?array
    {
        $hit = null;
        foreach ($segments as $seg) {
            if ($seg['s'] <= $t + 0.5) {
                $hit = $seg;
            } else {
                break;
            }
        }

        return $hit;
    }

    /** The JSON object in an answer that may wrap it in ```json fences or a sentence (Text::json() reads lists). */
    public static function object(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $v = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($v) && ! array_is_list($v) ? $v : null;
    }

    /** "#a #b": at most 8, each a word (letters, digits, _), no repeats. */
    public static function hashtags(mixed $raw): string
    {
        $raw = is_array($raw) ? implode(' ', array_map('strval', $raw)) : (string) $raw;
        $out = [];
        foreach (preg_split('/[\s,;]+/u', $raw) ?: [] as $tag) {
            $tag = preg_replace('/[^\p{L}\p{N}_]/u', '', $tag);
            if ($tag !== '' && ! in_array(mb_strtolower($tag), array_map('mb_strtolower', $out), true)) {
                $out[] = $tag;
            }
        }

        return mb_substr(implode(' ', array_map(fn ($t) => '#'.$t, array_slice($out, 0, 8))), 0, 255);
    }

    private static function clean(mixed $v, int $max): string
    {
        $v = is_scalar($v) ? (string) $v : '';
        $v = trim(preg_replace('/\s+/u', ' ', str_replace(['**', '__'], '', $v)));

        return mb_substr($v, 0, $max);
    }
}
