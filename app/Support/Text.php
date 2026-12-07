<?php

namespace App\Support;

use App\Services\Ai\AiClient;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Words written by AI (port of DS AXIS's StudioText, reduced to what Meetly
 * uses): one completion call for OpenAI (chat completions) or Google Gemini
 * (generateContent), whichever has a key (App\Services\Ai\AiClient), and the
 * readers for the JSON the prompts ask for. The recordings use it for AI
 * highlight clips and show notes (App\Services\Meet\MeetClipFinder).
 */
final class Text
{
    private const TIMEOUT = 90;

    public static function provider(): ?string
    {
        return AiClient::textProvider();
    }

    public static function available(): bool
    {
        return self::provider() !== null;
    }

    /**
     * The model's answer to $system + $user (at most $max output tokens).
     * Throws a RuntimeException fit for the screen when it cannot.
     */
    public static function complete(string $system, string $user, int $max, float $temp): string
    {
        $provider = self::provider();
        if (! $provider) {
            throw new RuntimeException('AI is not set up on Meetly yet, so this cannot be written now.');
        }
        $key = (string) AiClient::key($provider);
        $model = AiClient::textModel($provider);
        // Current models think before they write, and the thinking counts against the
        // output limit: they get room for it. Reasoning OpenAI models answer 400 to a
        // temperature other than the default.
        $room = 4096;
        if ($provider === 'openai') {
            $reasoning = (bool) preg_match('/^(o\d|gpt-5)/i', $model);
            $res = Http::withToken($key)->timeout(self::TIMEOUT)->post(AiClient::OPENAI_BASE.'/chat/completions', array_merge([
                'model' => $model,
                'max_completion_tokens' => $reasoning ? max($max, $room) : $max,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            ], $reasoning ? [] : ['temperature' => $temp]));
            AiClient::check($res, 'OpenAI');
            $text = (string) $res->json('choices.0.message.content', '');
        } else {
            $config = ['maxOutputTokens' => preg_match('/^gemini-(2\.5|[3-9])/i', $model) ? max($max, $room) : $max];
            if (! preg_match('/^gemini-[3-9]/i', $model)) {
                $config['temperature'] = $temp;
            }
            $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(self::TIMEOUT)
                ->post(AiClient::GEMINI_BASE.'/v1beta/models/'.rawurlencode($model).':generateContent', [
                    'system_instruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
                    'generationConfig' => $config,
                ]);
            AiClient::check($res, 'Gemini');
            $text = collect((array) $res->json('candidates.0.content.parts', []))
                ->reject(fn ($part) => ! empty($part['thought']))->pluck('text')->filter()->implode('');
        }
        if (trim($text) === '') {
            throw new RuntimeException('The AI answered with nothing. Try again.');
        }

        return $text;
    }

    /** The JSON list (or value) in an answer that may wrap it in ```json fences or a sentence. */
    public static function json(string $text): mixed
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $start = strpos($text, '[');
        $end = strrpos($text, ']');
        if ($start !== false && $end !== false && $end > $start) {
            $text = substr($text, $start, $end - $start + 1);
        }

        return json_decode($text, true);
    }

    /** The JSON object in an answer that may wrap it in ```json fences or a sentence. */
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
        $value = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($value) && ! array_is_list($value) ? $value : null;
    }
}
