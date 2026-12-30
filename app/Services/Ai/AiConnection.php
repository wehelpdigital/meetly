<?php

namespace App\Services\Ai;

use App\Models\User;

/**
 * How someone's AI features run, chosen in Settings › AI (paid plans only):
 *
 *   credits  LemonJuice's AI (AiRouter: Claude, then Gemini), paid with AI credits (AiCredits)
 *   own      their own Claude or Gemini key, kept encrypted; the AI bills them, no credits are used
 *   local    an AI on their computer (Ollama or LM Studio): the browser asks it and sends its answer
 *            here to be checked (public/meet-app/js/meet-localai.js); its address stays in that browser
 *   admin    LemonJuice's admins always use LemonJuice's own AI, with no limit
 */
final class AiConnection
{
    public const CREDITS = 'credits';

    public const OWN = 'own';

    public const LOCAL = 'local';

    public const ADMIN = 'admin';

    public const MODES = [self::CREDITS, self::OWN, self::LOCAL];

    public const PROVIDERS = [AiRouter::CLAUDE => 'Claude (Anthropic)', AiRouter::GEMINI => 'Gemini (Google)'];

    /** How this person's AI runs now. A chosen key that is missing falls back to credits. */
    public static function mode(User $user): string
    {
        if ($user->hasNoLimits()) {
            return self::ADMIN;
        }
        $mode = (string) $user->ai_mode;
        if ($mode === self::OWN && self::ownKey($user) === null) {
            return self::CREDITS;
        }

        return in_array($mode, self::MODES, true) ? $mode : self::CREDITS;
    }

    /**
     * Their own key, when they gave one.
     *
     * @return array{provider: string, key: string}|null
     */
    public static function ownKey(User $user): ?array
    {
        $provider = (string) $user->ai_provider;
        $key = trim((string) $user->ai_key);

        return isset(self::PROVIDERS[$provider]) && $key !== '' ? ['provider' => $provider, 'key' => $key] : null;
    }

    /** Saves the choice. A key left empty keeps the one saved before (for the same provider). */
    public static function save(User $user, string $mode, ?string $provider, ?string $key): void
    {
        $fields = ['ai_mode' => in_array($mode, self::MODES, true) ? $mode : self::CREDITS];
        if ($provider !== null && isset(self::PROVIDERS[$provider])) {
            if ($provider !== $user->ai_provider && ($key === null || trim($key) === '')) {
                $fields['ai_key'] = null;
            }
            $fields['ai_provider'] = $provider;
        }
        if ($key !== null && trim($key) !== '') {
            $fields['ai_key'] = trim($key);
        }
        $user->forceFill($fields)->save();
    }

    /** Forgets their key (and goes back to credits when it was in use). */
    public static function forgetKey(User $user): void
    {
        $user->forceFill(['ai_key' => null, 'ai_mode' => $user->ai_mode === self::OWN ? self::CREDITS : $user->ai_mode])->save();
    }

    /**
     * What the pages show: the mode, the provider, whether a key is saved and its last 4 characters.
     *
     * @return array{mode: string, chosen: string, provider: string, keySet: bool, keyEnd: string|null}
     */
    public static function forView(User $user): array
    {
        $own = self::ownKey($user);

        return [
            'mode' => self::mode($user),
            'chosen' => in_array((string) $user->ai_mode, self::MODES, true) ? (string) $user->ai_mode : self::CREDITS,
            'provider' => isset(self::PROVIDERS[(string) $user->ai_provider]) ? (string) $user->ai_provider : AiRouter::CLAUDE,
            'keySet' => $own !== null,
            'keyEnd' => $own !== null ? mb_substr($own['key'], -4) : null,
        ];
    }
}
