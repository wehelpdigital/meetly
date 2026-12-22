<?php

namespace App\Services\Decks;

use Illuminate\Support\Str;

/**
 * What a deck's JSON document holds, and making a saved one safe to keep and
 * to draw (public/deck-app/js/deck-render.js reads the same shape):
 *
 *   {v: 1, slides: [slide, ...]}
 *   slide    {id, bg?: {t: color|grad|img|pat, c, c2, ang, src, fit, dim, pat, pc, ...},
 *             tr?: {t: a transition key, d: seconds}, notes?, els: [element, ...] (bottom first)}
 *   element  {id, t: text|img|shape|line|emoji|icon|table|chart, x, y, w, h (pixels of the deck), r?: degrees,
 *             o?: opacity, fx?: {shadow, glow, blur...}, an?: {t, d, dl} (how it comes in), ...its own keys}
 *
 * Anything else the browser sends is kept as plain values (strings, numbers,
 * booleans, nested a few levels), except two keys that point outside the
 * document: "src" must be a picture of this account's own (the same site's
 * /media/asset?p=media/{user}/... address, so a stage that draws it can still
 * be recorded), and "svg" (an icon's drawing) may only hold plain shapes.
 */
final class DeckDocument
{
    /** The quick sizes a new deck can have (the editor and the Decks page offer these). */
    public const SIZES = [
        'desktop' => ['label' => 'Desktop', 'hint' => 'Wide 16:9, for screens and meetings', 'width' => 1920, 'height' => 1080],
        'mobile' => ['label' => 'Mobile', 'hint' => 'Tall 9:16, for phones, Reels and TikTok', 'width' => 1080, 'height' => 1920],
        'square' => ['label' => 'Square', 'hint' => '1:1, for posts', 'width' => 1080, 'height' => 1080],
        'portrait' => ['label' => 'Portrait', 'hint' => '4:5, for feeds', 'width' => 1080, 'height' => 1350],
        'classic' => ['label' => 'Classic', 'hint' => '4:3, like older slides', 'width' => 1440, 'height' => 1080],
    ];

    /** A custom size's smallest and largest side, in pixels. */
    public const MIN_SIDE = 320;

    public const MAX_SIDE = 3840;

    public const MAX_SLIDES = 200;

    public const MAX_ELEMENTS = 150;

    /** The most a saved document may be, as JSON. */
    public const MAX_BYTES = 4_000_000;

    public const TYPES = ['text', 'img', 'shape', 'line', 'emoji', 'icon', 'table', 'chart'];

    private const MAX_DEPTH = 7;

    private const MAX_LIST = 400;

    private const MAX_STRING = 20000;

    /** One empty white slide, for a new deck. */
    public static function blank(): array
    {
        return ['v' => 1, 'slides' => [['id' => self::id('s'), 'bg' => ['t' => 'color', 'c' => '#ffffff'], 'els' => []]]];
    }

    /**
     * The document made safe to keep: at most MAX_SLIDES slides of
     * MAX_ELEMENTS elements, every slide and element with an id, elements
     * of a known type only, pictures of this account only.
     *
     * @param  array<mixed>  $doc
     * @return array{v: int, slides: list<array<string, mixed>>}
     */
    public static function clean(array $doc, int $userId): array
    {
        $slides = [];
        $seen = [];
        foreach (array_slice(array_values(array_filter((array) ($doc['slides'] ?? []), 'is_array')), 0, self::MAX_SLIDES) as $slide) {
            $clean = self::value(array_diff_key($slide, ['els' => 1]), $userId, 1);
            $clean = is_array($clean) ? $clean : [];
            $clean['id'] = self::freshId($slide['id'] ?? null, 's', $seen);
            $els = [];
            foreach (array_slice(array_values(array_filter((array) ($slide['els'] ?? []), 'is_array')), 0, self::MAX_ELEMENTS) as $el) {
                if (! in_array($el['t'] ?? null, self::TYPES, true)) {
                    continue;
                }
                $one = self::value($el, $userId, 2);
                if (! is_array($one)) {
                    continue;
                }
                $one['id'] = self::freshId($el['id'] ?? null, 'e', $seen);
                $els[] = $one;
            }
            $clean['els'] = $els;
            $slides[] = $clean;
        }

        return ['v' => 1, 'slides' => $slides ?: self::blank()['slides']];
    }

    /** Is "src" a picture of this account's, on this site (the only kind a deck may show)? */
    public static function ownPicture(mixed $src, int $userId): bool
    {
        if (! is_string($src) || strlen($src) > 400) {
            return false;
        }

        return (bool) preg_match('#^/media/asset\?p=media/'.$userId.'/[A-Za-z0-9/_.\-]+\.(?:png|jpe?g|webp|gif)$#', $src) && ! str_contains($src, '..');
    }

    /** An icon's drawing: Lucide's plain shapes and their attributes, nothing else. */
    public static function plainSvg(mixed $svg): bool
    {
        return is_string($svg) && strlen($svg) <= 6000
            && (bool) preg_match('#^\s*(?:<(?:path|circle|rect|line|polyline|polygon|ellipse)(?:\s+(?:(?:d|cx|cy|r|rx|ry|x|y|x1|y1|x2|y2|width|height|points)="[0-9A-Za-z .,\-]*"|fill="(?:currentColor|none)"))*\s*/>\s*)+$#', $svg);
    }

    private static function value(mixed $value, int $userId, int $depth): mixed
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? max(-1_000_000, min(1_000_000, $value)) : null;
        }
        if (is_string($value)) {
            return mb_substr(str_replace("\0", '', $value), 0, self::MAX_STRING);
        }
        if (! is_array($value) || $depth > self::MAX_DEPTH) {
            return null;
        }
        $out = [];
        $isList = array_is_list($value);
        foreach (array_slice($value, 0, self::MAX_LIST, true) as $key => $item) {
            if (! $isList && ! (is_string($key) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,23}$/', $key))) {
                continue;
            }
            if ($key === 'src' && ! self::ownPicture($item, $userId)) {
                continue;
            }
            if ($key === 'svg' && ! self::plainSvg($item)) {
                continue;
            }
            $clean = self::value($item, $userId, $depth + 1);
            if ($clean === null) {
                continue;
            }
            if ($isList) {
                $out[] = $clean;
            } else {
                $out[$key] = $clean;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, true>  $seen
     */
    private static function freshId(mixed $id, string $prefix, array &$seen): string
    {
        $id = is_string($id) && preg_match('/^[A-Za-z0-9_\-]{1,24}$/', $id) && ! isset($seen[$id]) ? $id : self::id($prefix);
        while (isset($seen[$id])) {
            $id = self::id($prefix);
        }
        $seen[$id] = true;

        return $id;
    }

    private static function id(string $prefix): string
    {
        return $prefix.Str::lower(Str::random(9));
    }
}
