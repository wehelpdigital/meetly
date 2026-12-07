<?php

namespace App\Services\Meet;

use App\Models\MeetMedia;
use App\Models\MeetRecording;
use RuntimeException;

/**
 * "Edit a copy" of a meeting recording (ported from DS AXIS's Meet module, 2026-12-05; pieces 2026-12-06).
 *
 * The draft lives in meet_recordings.edit as JSON (version 2); every time is
 * in seconds of the ORIGINAL recording, boxes are fractions (0..1) of the frame:
 *
 *   {version: 2,
 *    pieces: [{id, s, e}],            what the copy keeps, IN THE COPY'S ORDER: the
 *                                     editor splits the recording into pieces, removes
 *                                     some, drags others to a new place, trims their ends;
 *                                     no moment of the original is in two pieces
 *    cuts:  [{s, e}],                 derived: what no piece keeps (sorted, merged)
 *    mutes: [{s, e}],                 silent in the copy
 *    blurs: [{id, s, e, x, y, w, h, style: blur|pixelate, strength: 0..1, label?}],
 *    updatedAt}
 *
 * A version 1 draft (cuts only, before pieces) reads as the recording minus
 * the cuts, in order.
 *
 * The copy is made in the owner's browser (public/meet-app/js/meet-recording-edit.js:
 * Mediabunny streams the original by HTTP ranges, decodes each piece in the
 * copy's order with its blur boxes, re-encodes, writes to the browser's private
 * disk and uploads it to the library as source "edit"). The original file is never changed.
 *
 * The public share page (/r/{token}) can play the copy: its chapter, transcript and
 * quote times are moved through the pieces here (mapTime, snapTime,
 * mapTranscript, mapNotes).
 */
final class MeetEdit
{
    public const VERSION = 2;

    public const MAX_ITEMS = 500;

    /** Seconds an end may pass the recording's length (the file and the clock rarely agree to the frame). */
    public const SLACK = 0.5;

    /** The smallest box side, as a fraction of the frame. */
    public const MIN_BOX = 0.02;

    /** What the edit must keep, in seconds. */
    public const MIN_KEEP = 1.0;

    public const STYLES = ['blur', 'pixelate'];

    public static function blank(): array
    {
        return ['version' => self::VERSION, 'pieces' => [], 'cuts' => [], 'mutes' => [], 'blurs' => [], 'updatedAt' => null];
    }

    /** The recording's draft edit (a version 1 draft read as pieces), or null. */
    public static function of(MeetRecording $rec): ?array
    {
        $edit = $rec->json('edit');
        if (! $edit) {
            return null;
        }
        $edit = array_merge(self::blank(), $edit);
        if (! $edit['pieces']) {
            $edit['pieces'] = self::piecesFromCuts((array) $edit['cuts'], self::lengthOf($rec));
            $edit['version'] = self::VERSION;
        }

        return $edit;
    }

    /** The recording's length in seconds (the longer of its clock and its video), 0 when unknown. */
    public static function lengthOf(MeetRecording $rec): float
    {
        $media = $rec->media;

        return max((int) $rec->durationMs, (int) ($media ? $media->durationMs : 0)) / 1000;
    }

    /**
     * The edit as sent (JSON text or an array), checked and tidied: times
     * rounded, overlapping mutes merged, blurs sorted, the cuts worked out
     * from the pieces. An edit with no pieces is read from its cuts (version 1).
     * Throws a RuntimeException whose message is fit for the screen.
     *
     * $duration: the recording's length in seconds (0 when unknown).
     */
    public static function clean($input, float $duration): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new RuntimeException('The edit is not in the right shape.');
        }
        $limit = $duration > 0 ? $duration + self::SLACK : 86400.0;
        $end = $duration > 0 ? $duration : $limit;
        $names = ['pieces' => 'piece', 'cuts' => 'cut', 'mutes' => 'muted part', 'blurs' => 'blur'];
        foreach ($names as $key => $one) {
            $list = $input[$key] ?? [];
            if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
                throw new RuntimeException('The edit\'s '.$key.' must be a list.');
            }
            if (count($list) > self::MAX_ITEMS) {
                throw new RuntimeException('An edit can have at most '.self::MAX_ITEMS.' of each kind ('.count($list).' '.$key.' were sent).');
            }
        }

        $sent = $input['pieces'] ?? [];
        if ($sent) {
            $pieces = self::pieces($sent, $limit);
            $none = 'The edit leaves less than a second of the recording. Keep at least a second.';
        } else {
            $pieces = self::piecesFromCuts(self::merge(self::ranges($input['cuts'] ?? [], $limit, 'Cut')), $end);
            $none = 'The cuts leave nothing of the recording. Keep at least a second.';
        }
        $mutes = self::merge(self::ranges($input['mutes'] ?? [], $limit, 'Muted part'));

        $blurs = [];
        $ids = [];
        foreach ($input['blurs'] ?? [] as $i => $b) {
            $n = $i + 1;
            if (! is_array($b)) {
                throw new RuntimeException('Blur '.$n.' is not in the right shape.');
            }
            [$s, $e] = self::range($b, $limit, 'Blur '.$n);
            $box = [];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                if (! isset($b[$k]) || ! is_numeric($b[$k]) || ! is_finite((float) $b[$k])) {
                    throw new RuntimeException('Blur '.$n.' has no box on the picture.');
                }
                $box[$k] = (float) $b[$k];
            }
            if ($box['w'] < self::MIN_BOX || $box['h'] < self::MIN_BOX) {
                throw new RuntimeException('Blur '.$n.'\'s box is too small. Make it bigger.');
            }
            if ($box['x'] < -0.001 || $box['y'] < -0.001 || $box['x'] + $box['w'] > 1.001 || $box['y'] + $box['h'] > 1.001) {
                throw new RuntimeException('Blur '.$n.'\'s box goes off the picture.');
            }
            $x = min(1 - self::MIN_BOX, max(0.0, $box['x']));
            $y = min(1 - self::MIN_BOX, max(0.0, $box['y']));
            $w = min(1 - $x, $box['w']);
            $h = min(1 - $y, $box['h']);

            $style = isset($b['style']) ? (string) $b['style'] : 'blur';
            if (! in_array($style, self::STYLES, true)) {
                throw new RuntimeException('Blur '.$n.' has to be a blur or pixelate.');
            }
            $strength = $b['strength'] ?? 0.7;
            if (! is_numeric($strength) || (float) $strength < 0 || (float) $strength > 1) {
                throw new RuntimeException('Blur '.$n.'\'s strength has to be between 0 and 1.');
            }

            $row = [
                'id' => self::id($b['id'] ?? null, 'b', $n.'|'.$s, $ids),
                's' => $s,
                'e' => $e,
                'x' => round($x, 4),
                'y' => round($y, 4),
                'w' => round($w, 4),
                'h' => round($h, 4),
                'style' => $style,
                'strength' => round((float) $strength, 3),
            ];
            $label = isset($b['label']) && is_scalar($b['label']) ? trim(preg_replace('/\s+/u', ' ', (string) $b['label'])) : '';
            if ($label !== '') {
                $row['label'] = mb_substr($label, 0, 60);
            }
            $blurs[] = $row;
        }
        usort($blurs, fn ($a, $b) => [$a['s'], $a['e']] <=> [$b['s'], $b['e']]);

        if (! $pieces || ($duration > 0 && self::keptLength($pieces, $duration) < self::MIN_KEEP)) {
            throw new RuntimeException($none);
        }

        return [
            'version' => self::VERSION,
            'pieces' => $pieces,
            'cuts' => self::cutsFrom($pieces, $end),
            'mutes' => $mutes,
            'blurs' => $blurs,
            'updatedAt' => now()->format('Y-m-d H:i:s'),
        ];
    }

    /** [{s, e}] sorted, overlapping or touching ranges joined. */
    public static function merge(array $ranges): array
    {
        usort($ranges, fn ($a, $b) => [$a['s'], $a['e']] <=> [$b['s'], $b['e']]);
        $out = [];
        foreach ($ranges as $r) {
            $last = count($out) - 1;
            if ($last >= 0 && $r['s'] <= $out[$last]['e'] + 0.001) {
                $out[$last]['e'] = max($out[$last]['e'], $r['e']);
            } else {
                $out[] = ['s' => $r['s'], 'e' => $r['e']];
            }
        }

        return $out;
    }

    /**
     * The recording ($end seconds long) minus the cuts, as pieces in order
     * ([{id: p1.., s, e}]); [] when the length is unknown.
     */
    public static function piecesFromCuts(array $cuts, float $end): array
    {
        if ($end <= 0) {
            return [];
        }
        $cuts = self::merge(array_values(array_filter($cuts, fn ($c) => is_array($c) && isset($c['s'], $c['e']) && is_numeric($c['s']) && is_numeric($c['e']) && $c['e'] > $c['s'])));
        $out = [];
        $t = 0.0;
        foreach ($cuts as $c) {
            $s = max(0.0, (float) $c['s']);
            if ($s >= $end) {
                break;
            }
            if ($s - $t >= 0.02) {
                $out[] = ['s' => round($t, 3), 'e' => round(min($s, $end), 3)];
            }
            $t = max($t, (float) $c['e']);
        }
        if ($end - $t >= 0.02) {
            $out[] = ['s' => round($t, 3), 'e' => round($end, 3)];
        }

        return array_map(fn ($p, $i) => ['id' => 'p'.($i + 1), 's' => $p['s'], 'e' => $p['e']], $out, array_keys($out));
    }

    /** What no piece keeps of [0, $end]: [{s, e}] sorted. */
    public static function cutsFrom(array $pieces, float $end): array
    {
        $out = [];
        $t = 0.0;
        foreach (self::merge(array_map(fn ($p) => ['s' => (float) $p['s'], 'e' => (float) $p['e']], $pieces)) as $u) {
            if ($u['s'] - $t >= 0.001) {
                $out[] = ['s' => round($t, 3), 'e' => round(min($u['s'], $end), 3)];
            }
            $t = max($t, $u['e']);
            if ($t >= $end) {
                break;
            }
        }
        if ($end - $t >= 0.001) {
            $out[] = ['s' => round($t, 3), 'e' => round($end, 3)];
        }

        return array_values(array_filter($out, fn ($c) => $c['e'] > $c['s']));
    }

    /** Seconds the copy keeps of a $duration-long recording ([] keeps all of it). */
    public static function keptLength(array $pieces, float $duration): float
    {
        if (! $pieces) {
            return max(0.0, $duration);
        }
        $kept = 0.0;
        foreach ($pieces as $p) {
            $s = max(0.0, (float) $p['s']);
            $e = $duration > 0 ? min($duration, (float) $p['e']) : (float) $p['e'];
            if ($e > $s) {
                $kept += $e - $s;
            }
        }

        return $kept;
    }

    // ------------------------------------------------------------------
    // Original time → time on the copy ([] pieces: the copy is the original)
    // ------------------------------------------------------------------

    /** $t of the original on the copy; null when no piece keeps it. */
    public static function mapTime(float $t, array $pieces): ?float
    {
        if (! $pieces) {
            return round($t, 3);
        }
        $laid = self::laid($pieces);
        foreach ($laid as $p) {
            if ($t >= $p['s'] && $t < $p['e']) {
                return round($p['o'] + $t - $p['s'], 3);
            }
        }
        foreach ($laid as $p) { // the very end of a piece
            if (abs($t - $p['e']) < 1e-6) {
                return round($p['o'] + $p['e'] - $p['s'], 3);
            }
        }

        return null;
    }

    /**
     * Like mapTime, but a removed moment lands where the next kept moment of
     * the original starts on the copy (after the last one: where that ends).
     */
    public static function snapTime(float $t, array $pieces): float
    {
        $at = self::mapTime($t, $pieces);
        if ($at !== null) {
            return $at;
        }
        $next = null;
        $last = null;
        foreach (self::laid($pieces) as $p) {
            if ($p['s'] >= $t && (! $next || $p['s'] < $next['s'])) {
                $next = $p;
            }
            if ($p['e'] <= $t && (! $last || $p['e'] > $last['e'])) {
                $last = $p;
            }
        }
        if ($next) {
            return round($next['o'], 3);
        }

        return $last ? round($last['o'] + $last['e'] - $last['s'], 3) : 0.0;
    }

    /** Seconds of [s, e] some piece keeps. */
    public static function keptOf(float $s, float $e, array $pieces): float
    {
        if (! $pieces) {
            return max(0.0, $e - $s);
        }
        $kept = 0.0;
        foreach ($pieces as $p) {
            $a = max($s, (float) $p['s']);
            $b = min($e, (float) $p['e']);
            if ($b > $a) {
                $kept += $b - $a;
            }
        }

        return $kept;
    }

    /**
     * Transcript lines ({s, e, text, speaker?, words?: [[s, e, w]]}) on the
     * copy, in the copy's order: a line no piece keeps is dropped, the others
     * move; words that were removed are dropped. A line whose kept bits are
     * apart on the copy (pieces moved) becomes one line per bit, each with its
     * own words (no words: only the longest bit is kept, with the whole text).
     */
    public static function mapTranscript(array $lines, array $pieces): array
    {
        if (! $pieces) {
            return array_values($lines);
        }
        $laid = self::laid($pieces);
        $out = [];
        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['s']) || ! is_numeric($line['s'])) {
                continue;
            }
            $s = (float) $line['s'];
            $e = isset($line['e']) && is_numeric($line['e']) ? max($s, (float) $line['e']) : $s;

            // the line's bits on the copy, a run of bits that follow each other there as one stretch
            $stretches = [];
            foreach ($laid as $p) {
                if ($e > $s) {
                    $a = max($s, $p['s']);
                    $b = min($e, $p['e']);
                    if ($b - $a <= 0.0005) {
                        continue;
                    }
                } elseif ($s >= $p['s'] && $s < $p['e']) {
                    $a = $b = $s;
                } else {
                    continue;
                }
                $oa = $p['o'] + $a - $p['s'];
                $ob = $p['o'] + $b - $p['s'];
                $k = count($stretches) - 1;
                if ($k >= 0 && abs($stretches[$k]['ob'] - $oa) < 0.01) {
                    $stretches[$k]['ob'] = $ob;
                    $stretches[$k]['kept'] += $b - $a;
                    $stretches[$k]['bits'][] = [$p, $a, $b];
                } else {
                    $stretches[] = ['oa' => $oa, 'ob' => $ob, 'kept' => $b - $a, 'bits' => [[$p, $a, $b]]];
                }
            }
            if ($e > $s) {
                $stretches = array_values(array_filter($stretches, fn ($x) => $x['kept'] > 0.05));
            }
            if (! $stretches) {
                continue;
            }
            $hasWords = isset($line['words']) && is_array($line['words']) && $line['words'];
            if (count($stretches) > 1 && ! $hasWords) {
                usort($stretches, fn ($x, $y) => $y['kept'] <=> $x['kept']);
                $stretches = [$stretches[0]];
            }
            foreach ($stretches as $x) {
                $row = $line;
                $row['s'] = round($x['oa'], 3);
                $row['e'] = round(max($x['oa'], $x['ob']), 3);
                if (isset($line['words']) && is_array($line['words'])) {
                    $words = [];
                    foreach ($line['words'] as $w) {
                        if (! is_array($w) || ! isset($w[0]) || ! is_numeric($w[0])) {
                            continue;
                        }
                        $ws = (float) $w[0];
                        foreach ($x['bits'] as [$p, $a, $b]) {
                            if ($ws >= $a - 1e-6 && ($ws < $b || ($ws <= $b && $b === $a))) {
                                $at = round($p['o'] + $ws - $p['s'], 3);
                                $w[0] = $at;
                                if (isset($w[1]) && is_numeric($w[1])) {
                                    $w[1] = max($at, round($p['o'] + min((float) $w[1], $b) - $p['s'], 3));
                                }
                                $words[] = $w;
                                break;
                            }
                        }
                    }
                    $row['words'] = $words;
                    if (count($stretches) > 1) {
                        $text = trim(implode(' ', array_map(fn ($w) => isset($w[2]) && is_scalar($w[2]) ? trim((string) $w[2]) : '', $words)));
                        if ($text === '') {
                            continue;
                        }
                        $row['text'] = $text;
                    }
                }
                $out[] = $row;
            }
        }
        usort($out, fn ($a, $b) => (float) $a['s'] <=> (float) $b['s']);

        return $out;
    }

    /**
     * Show notes on the copy: chapters move (one in a removed part moves to
     * where the next kept part starts), quotes said in a removed part are left
     * out, the rest move.
     */
    public static function mapNotes(array $notes, array $pieces): array
    {
        if (! $pieces) {
            return $notes;
        }
        if (isset($notes['chapters']) && is_array($notes['chapters'])) {
            $chapters = [];
            foreach ($notes['chapters'] as $c) {
                if (! is_array($c)) {
                    continue;
                }
                if (isset($c['t']) && is_numeric($c['t'])) {
                    $c['t'] = self::snapTime((float) $c['t'], $pieces);
                }
                $chapters[] = $c;
            }
            usort($chapters, fn ($a, $b) => (float) ($a['t'] ?? 0) <=> (float) ($b['t'] ?? 0));
            $notes['chapters'] = $chapters;
        }
        if (isset($notes['quotes']) && is_array($notes['quotes'])) {
            $quotes = [];
            foreach ($notes['quotes'] as $q) {
                if (! is_array($q)) {
                    continue;
                }
                if (isset($q['t']) && is_numeric($q['t'])) {
                    $at = self::mapTime((float) $q['t'], $pieces);
                    if ($at === null) {
                        continue;
                    }
                    $q['t'] = $at;
                }
                $quotes[] = $q;
            }
            $notes['quotes'] = $quotes;
        }

        return $notes;
    }

    /**
     * The pieces the copy was made with (kept in the copy's library meta when
     * it was linked; a copy made before pieces kept its cuts), else the draft's.
     */
    public static function piecesOf(MeetRecording $rec, ?MeetMedia $copy): array
    {
        $meta = $copy ? (array) $copy->meta : [];
        if (! empty($meta['meetPieces']) && is_array($meta['meetPieces'])) {
            return array_values(array_filter($meta['meetPieces'], fn ($p) => is_array($p) && isset($p['s'], $p['e']) && is_numeric($p['s']) && is_numeric($p['e']) && $p['e'] > $p['s']));
        }
        if (isset($meta['meetCuts']) && is_array($meta['meetCuts'])) {
            return self::piecesFromCuts($meta['meetCuts'], self::lengthOf($rec));
        }
        $edit = self::of($rec);

        return $edit ? (array) $edit['pieces'] : [];
    }

    // ------------------------------------------------------------------

    /** Pieces with where each starts on the copy: [{s, e, o}]. */
    private static function laid(array $pieces): array
    {
        $o = 0.0;
        $out = [];
        foreach ($pieces as $p) {
            if (! is_array($p) || ! isset($p['s'], $p['e']) || ! is_numeric($p['s']) || ! is_numeric($p['e'])) {
                continue;
            }
            $s = (float) $p['s'];
            $e = (float) $p['e'];
            if ($e <= $s) {
                continue;
            }
            $out[] = ['s' => $s, 'e' => $e, 'o' => $o];
            $o += $e - $s;
        }

        return $out;
    }

    /** The pieces as sent, checked: each inside the recording, no moment of it in two pieces. */
    private static function pieces(array $list, float $limit): array
    {
        $out = [];
        $ids = [];
        foreach ($list as $i => $p) {
            $n = $i + 1;
            if (! is_array($p)) {
                throw new RuntimeException('Piece '.$n.' is not in the right shape.');
            }
            [$s, $e] = self::range($p, $limit, 'Piece '.$n);
            $out[] = ['id' => self::id($p['id'] ?? null, 'p', $n.'|'.$s, $ids), 's' => $s, 'e' => $e];
        }
        $sorted = $out;
        usort($sorted, fn ($a, $b) => $a['s'] <=> $b['s']);
        for ($k = 1; $k < count($sorted); $k++) {
            if ($sorted[$k]['s'] < $sorted[$k - 1]['e'] - 0.001) {
                throw new RuntimeException('Two pieces use the same part of the recording (at '.MeetTranscriber::clock($sorted[$k]['s']).'). Trim one of them.');
            }
        }

        return $out;
    }

    /** The id as sent when it is a plain, unused one, else a new one; marks it used. */
    private static function id($raw, string $prefix, string $seed, array &$used): string
    {
        $id = is_scalar($raw) ? trim((string) $raw) : '';
        if (! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($used[$id])) {
            do {
                $id = $prefix.substr(md5($seed.'|'.microtime().'|'.mt_rand()), 0, 10);
            } while (isset($used[$id]));
        }
        $used[$id] = true;

        return $id;
    }

    /** @return array<int, array{s: float, e: float}> */
    private static function ranges(array $list, float $limit, string $what): array
    {
        $out = [];
        foreach ($list as $i => $r) {
            if (! is_array($r)) {
                throw new RuntimeException($what.' '.($i + 1).' is not in the right shape.');
            }
            [$s, $e] = self::range($r, $limit, $what.' '.($i + 1));
            $out[] = ['s' => $s, 'e' => $e];
        }

        return $out;
    }

    /** [s, e] of one item, checked: 0 <= s < e <= the recording's end. */
    private static function range(array $r, float $limit, string $name): array
    {
        if (! isset($r['s'], $r['e']) || ! is_numeric($r['s']) || ! is_numeric($r['e']) || ! is_finite((float) $r['s']) || ! is_finite((float) $r['e'])) {
            throw new RuntimeException($name.' needs a start and an end.');
        }
        $s = round((float) $r['s'], 3);
        $e = round((float) $r['e'], 3);
        if ($s < 0) {
            throw new RuntimeException($name.' starts before the recording does.');
        }
        if ($e <= $s) {
            throw new RuntimeException($name.' has to end after it starts.');
        }
        if ($e > $limit) {
            throw new RuntimeException($name.' ends after the recording does ('.MeetTranscriber::clock($limit - self::SLACK).').');
        }

        return [$s, $e];
    }
}
