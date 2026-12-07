<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Meetly's AI providers (port of DS AXIS's StudioAi, reduced to what the
 * recordings need): the keys and model names from config('meetly.ai.*')
 * (OPENAI_API_KEY, GEMINI_API_KEY, OPENAI_TRANSCRIBE_MODEL, OPENAI_TEXT_MODEL,
 * GEMINI_MODEL) and one way to turn a provider's error answer into a message
 * fit for the screen.
 *
 * Keys are the operator's, never a user's: when none is set, transcripts fall
 * back to the meeting's live captions and the AI highlight / notes buttons say
 * that AI is not set up yet (instead of failing).
 */
class AiClient
{
    public const PROVIDERS = ['openai', 'gemini'];

    public const OPENAI_BASE = 'https://api.openai.com/v1';

    public const GEMINI_BASE = 'https://generativelanguage.googleapis.com';

    public static function key(string $provider): ?string
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return null;
        }
        $key = trim((string) config('meetly.ai.'.$provider.'_key'));

        return $key !== '' ? $key : null;
    }

    /** Is any AI provider set up? */
    public static function configured(): bool
    {
        return self::key('openai') !== null || self::key('gemini') !== null;
    }

    /** The provider that writes text (clip ideas, notes): OpenAI when there is a key, else Gemini, else null. */
    public static function textProvider(): ?string
    {
        foreach (self::PROVIDERS as $provider) {
            if (self::key($provider)) {
                return $provider;
            }
        }

        return null;
    }

    public static function transcribeModel(): string
    {
        return (string) (config('meetly.ai.openai_transcribe_model') ?: 'gpt-4o-mini-transcribe');
    }

    public static function textModel(string $provider): string
    {
        return $provider === 'gemini'
            ? self::geminiModel()
            : (string) (config('meetly.ai.openai_text_model') ?: 'gpt-4.1-mini');
    }

    public static function geminiModel(): string
    {
        return (string) (config('meetly.ai.gemini_model') ?: 'gemini-2.5-flash');
    }

    public static function label(string $provider): string
    {
        return match ($provider) {
            'openai' => 'OpenAI',
            'gemini' => 'Google Gemini',
            default => ucfirst($provider),
        };
    }

    /**
     * Throws a RuntimeException written for people when $res is not a success:
     * "OpenAI answered 429: ... The account is out of credit or over its rate limit."
     * Keys never appear in it (providers do not echo them).
     */
    public static function check(Response $res, string $name): void
    {
        if ($res->successful()) {
            return;
        }
        $detail = (string) ($res->json('error.message') ?: mb_substr(strip_tags((string) $res->body()), 0, 200));
        $hint = match (true) {
            $res->status() === 401 || $res->status() === 403 => ' The '.$name.' key is not accepted: the Meetly team has been told.',
            $res->status() === 404 => ' The model name may be wrong or retired.',
            $res->status() === 413 => ' The file is too big for '.$name.'.',
            $res->status() === 429 => ' The account is out of credit or over its rate limit. Try again later.',
            default => '',
        };
        $detail = rtrim(mb_substr(trim($detail), 0, 200));
        if ($detail !== '' && ! preg_match('/[.!?]$/', $detail)) {
            $detail .= '.';
        }
        if ($res->status() === 401 || $res->status() === 403) {
            report(new RuntimeException($name.' refused the API key ('.$res->status().').'));
        }

        throw new RuntimeException($name.' answered '.$res->status().($detail !== '' ? ': '.$detail : '.').$hint);
    }
}
