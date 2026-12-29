<?php

namespace App\Services\Meet;

/**
 * The Studio's scenes (studio workstream): limits on the room's stage JSON
 * and on saved scene templates. The browser keeps the JSON compact (short
 * keys, rounded numbers, defaults left out; see public/meet-app/js/meet-scenes.js);
 * these checks only keep a room or an account from storing something huge.
 *
 *   room stage   {..., scenes: [{id, n, items: [{id, t, x, y, w, h, ...}], tin?, af?}], live, tr, bumpers?, bump?}
 *   template     {n, items: [{id, t, x, y, w, h, ...}], st?: the scene's own look, af?}
 *   preset       {v, live, scenes: [{n, items, st, tin?, af?}], sponsors?, sponsorSet?, ctas?, bumpers?, bump?}: a whole Studio setup
 *
 * af is a scene's auto focus ({on?, area?, name?, anim?, secs?}): each browser
 * zooms in on whoever is talking, so it is stored as it comes.
 *
 * Bumpers (short videos played between scenes, public/meet-app/js/meet-bumpers.js)
 * are a few small objects counted in the same byte limits.
 *
 * Old stages (no `scenes`) stay valid: the browser turns them into one
 * scene with a People box on load.
 */
final class MeetScenes
{
    /** The room's whole stage, as JSON. */
    public const MAX_BYTES = 393216;

    /** One saved template, as JSON. */
    public const TEMPLATE_MAX_BYTES = 32768;

    /** One saved Studio preset (every scene of a room), as JSON. */
    public const PRESET_MAX_BYTES = 262144;

    public const MAX_SCENES = 24;

    public const MAX_ITEMS = 40;

    /** How every size error starts. */
    private const TOO_BIG = 'This is too big';

    /** The source types a scene can hold. */
    public const ITEM_TYPES = [
        'people', 'cam', 'screen', 'cam2', 'img', 'video', 'text', 'color', 'lower', 'timer', 'banner', 'card', 'slides', 'phone', 'link', 'product', 'poll', 'qa', 'deck', 'comment', 'reel',
    ];

    /**
     * Why the room's stage can't be saved, or null when it can.
     *
     * @param  mixed  $scene  the decoded stage (objects stay stdClass)
     */
    public static function roomError(mixed $scene, ?string $json): ?string
    {
        if ($json === null) {
            return null;
        }
        if (strlen($json) > self::MAX_BYTES) {
            return self::TOO_BIG.' for the stage ('.intdiv(self::MAX_BYTES, 1024).' KB at most). Remove a few scenes or sources.';
        }
        $scenes = self::field($scene, 'scenes');
        if ($scenes === null) {
            return null;
        }
        if (! is_array($scenes) || ! array_is_list($scenes)) {
            return 'The scenes are a list.';
        }
        if (count($scenes) > self::MAX_SCENES) {
            return 'A room can have '.self::MAX_SCENES.' scenes at most.';
        }
        foreach ($scenes as $one) {
            if (! is_object($one) && ! is_array($one)) {
                return 'Each scene is an object.';
            }
            $error = self::itemsError(self::field($one, 'items'));
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * Why a template can't be saved, or null when it can.
     *
     * @param  mixed  $scene  the decoded scene
     */
    public static function templateError(mixed $scene): ?string
    {
        if (! is_object($scene) && ! (is_array($scene) && ! array_is_list($scene))) {
            return 'A template is one scene (a JSON object).';
        }
        $json = json_encode($scene, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::TEMPLATE_MAX_BYTES) {
            return self::TOO_BIG.' to save as a template ('.intdiv(self::TEMPLATE_MAX_BYTES, 1024).' KB at most).';
        }

        return self::itemsError(self::field($scene, 'items'), true);
    }

    /**
     * Why a Studio preset can't be saved, or null when it can: one object
     * with 1 to MAX_SCENES scenes, each with its sources checked like a room's.
     *
     * @param  mixed  $preset  the decoded preset ({v, live, scenes: [{n, items, st}], ...})
     */
    public static function presetError(mixed $preset): ?string
    {
        if (! is_object($preset) && ! (is_array($preset) && ! array_is_list($preset))) {
            return 'A preset is a JSON object.';
        }
        $json = json_encode($preset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::PRESET_MAX_BYTES) {
            return self::TOO_BIG.' to save as a preset ('.intdiv(self::PRESET_MAX_BYTES, 1024).' KB at most). Remove a few scenes or sources.';
        }
        $scenes = self::field($preset, 'scenes');
        if (! is_array($scenes) || ! array_is_list($scenes) || $scenes === []) {
            return 'A preset has a list of scenes.';
        }

        return self::roomError((object) ['scenes' => $scenes], $json);
    }

    /** Whether an error from these checks is about size (the answer is then a 413). */
    public static function isTooBig(string $error): bool
    {
        return str_starts_with($error, self::TOO_BIG);
    }

    /** A scene's sources: a list of at most MAX_ITEMS objects of a known type. */
    private static function itemsError(mixed $items, bool $required = false): ?string
    {
        if ($items === null && ! $required) {
            return null;
        }
        if (! is_array($items) || ! array_is_list($items)) {
            return 'A scene’s sources are a list.';
        }
        if (count($items) > self::MAX_ITEMS) {
            return 'A scene can have '.self::MAX_ITEMS.' sources at most.';
        }
        foreach ($items as $item) {
            $type = self::field($item, 't');
            if (! is_string($type) || ! in_array($type, self::ITEM_TYPES, true)) {
                return 'A scene has a source of an unknown type.';
            }
        }

        return null;
    }

    private static function field(mixed $from, string $key): mixed
    {
        if (is_object($from)) {
            return $from->{$key} ?? null;
        }

        return is_array($from) ? ($from[$key] ?? null) : null;
    }
}
