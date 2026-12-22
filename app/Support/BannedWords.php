<?php

namespace App\Support;

use App\Models\MeetRoom;
use App\Models\User;

/**
 * The owner's banned words (Settings > Chat): in every one of their rooms
 * they are covered with asterisks in the chat ("****"), and they keep a
 * Facebook or YouTube comment off the screen and out of the chat
 * (App\Services\Streaming\LiveComments). A room's own list (Comments > On the
 * screen, banned words, chat: scene.social.banned) adds to it.
 *
 * Until the owner changes it, the list is STARTER: swear words and insults
 * in English and Filipino, and the phrases of the usual money scams. Words
 * match whole ("ass" is not in "class"), whatever their capitals.
 */
final class BannedWords
{
    /** Words (or phrases) an owner keeps at most, and how long one may be. */
    public const MAX = 300;

    public const LENGTH = 40;

    /** Meetly's starter list: what a new account has until its owner changes it. */
    public const STARTER = [
        // English: swearing and insults
        'fuck', 'fucking', 'fucker', 'fucked', 'motherfucker', 'shit', 'bullshit', 'bitch', 'bitches', 'asshole', 'bastard',
        'dick', 'dickhead', 'pussy', 'cunt', 'slut', 'whore', 'wanker', 'prick', 'twat', 'nigger', 'nigga', 'faggot', 'fag',
        'retard', 'retarded', 'stfu', 'gtfo', 'kys', 'kill yourself',
        // Filipino: swearing and insults
        'putang ina', 'putangina', 'putang ina mo', 'tang ina', 'tangina', 'tanginamo', 'puta', 'gago', 'gaga', 'tarantado',
        'tarantada', 'ulol', 'ulul', 'bobo', 'tanga', 'inutil', 'leche', 'letse', 'pakyu', 'pakshet', 'punyeta', 'hinayupak',
        'kupal', 'tite', 'titi', 'burat', 'bayag', 'puke', 'pekpek', 'kantot', 'jakol', 'hayop ka', 'pokpok', 'malandi',
        'ogag', 'bwakanangina', 'bwakananginamo', 'lintik ka',
        // money scams and spam
        'double your money', 'guaranteed profit', 'guaranteed income', 'guaranteed return', 'free bitcoin', 'crypto giveaway',
        'investment opportunity', 'send me your otp', 'give me your otp', 'your otp', 'click my profile', 'check my profile',
        'earn money fast', 'easy money', 'sugar daddy', 'onlyfans', 'paldo agad', 'kumita agad', 'libreng pera',
        'i-send ang otp', 'pa-send ng otp',
    ];

    /**
     * "word, another word" or one per line (or a list) → a clean list: lower case, no repeats, MAX at most.
     *
     * @return list<string>
     */
    public static function parse(mixed $input): array
    {
        $parts = is_array($input) ? $input : preg_split('/[\r\n,]+/u', is_string($input) ? $input : '');
        $out = [];
        foreach ($parts ?: [] as $word) {
            $word = is_string($word) ? preg_replace('/\s+/u', ' ', mb_strtolower(trim($word))) : '';
            if ($word !== '' && mb_strlen($word) <= self::LENGTH && ! in_array($word, $out, true)) {
                $out[] = $word;
            }
            if (count($out) >= self::MAX) {
                break;
            }
        }

        return $out;
    }

    /**
     * The owner's list: their own, or the starter list while they have not changed it (null).
     *
     * @return list<string>
     */
    public static function forUser(?User $user): array
    {
        if (! $user) {
            return [];
        }
        $own = $user->chat_banned_words;

        return is_array($own) ? self::parse($own) : self::STARTER;
    }

    /**
     * The words a room's chat covers: its owner's list and the room's own.
     *
     * @return list<string>
     */
    public static function forRoom(MeetRoom $room): array
    {
        // the room may have been read without its stage (the meeting API reads only the columns it needs)
        $scene = array_key_exists('scene', $room->getAttributes()) ? $room->sceneArray() : MeetRoom::find($room->id)?->sceneArray();
        $social = $scene['social'] ?? null;
        $own = is_array($social) && is_array($social['banned'] ?? null) ? self::parse($social['banned']) : [];

        return array_values(array_unique(array_merge(self::forUser($room->owner), $own)));
    }

    /** $text with every banned word (or phrase) covered by as many asterisks as it has letters. */
    public static function mask(string $text, array $words): string
    {
        $pattern = self::pattern($words);
        if ($pattern === null) {
            return $text;
        }

        return (string) preg_replace_callback($pattern, fn (array $m) => str_repeat('*', max(3, mb_strlen($m[0]))), $text);
    }

    /** Has $text one of the words, whole, whatever its capitals? */
    public static function has(string $text, array $words): bool
    {
        $pattern = self::pattern($words);

        return $pattern !== null && preg_match($pattern, $text) === 1;
    }

    /** One pattern for the whole list: the longest first, so "putang ina mo" wins over "puta". */
    private static function pattern(array $words): ?string
    {
        $words = array_filter(array_map(fn ($w) => is_string($w) ? trim($w) : '', $words));
        if (! $words) {
            return null;
        }
        usort($words, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        $alternatives = array_map(fn (string $w) => str_replace(' ', '\s+', preg_quote($w, '/')), $words);

        return '/(?<![\p{L}\p{N}])(?:'.implode('|', $alternatives).')(?![\p{L}\p{N}])/iu';
    }
}
