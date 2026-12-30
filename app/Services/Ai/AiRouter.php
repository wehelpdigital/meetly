<?php

namespace App\Services\Ai;

use App\Models\AiClipRun;
use App\Models\AiUsage;
use App\Models\User;
use App\Support\Plans;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Meetly's AI, for AI clips in the video editor: Claude first, then Gemini.
 *
 * Claude answers while it has budget left in the current cycle of the Claude
 * credits: DS AXIS (Meetly > Settings > AI clips, read from GET /site) sets the
 * budget in US dollars, the day the credits renew and both models; no budget
 * means Claude until its credits run out, 0 means Gemini only. Gemini, which
 * costs less, takes over once the budget is spent, and whenever Claude is out
 * of credit, refuses its key or does not answer in time; a Claude out of
 * credit or with a refused key is skipped for an hour.
 *
 * Every call must be answered inside the host's 20-second request limit, so
 * json() keeps to a deadline: what is left of it after a failed Claude call
 * goes to Gemini. Every call is written down (AiUsage) at list prices: that is
 * how the budget is kept, and what meetly:sync reports to DS AXIS.
 *
 * Keys: ANTHROPIC_API_KEY and GEMINI_API_KEY (config meetly.ai), never sent
 * anywhere but to their provider.
 *
 * Someone's own key (Settings › AI, AiConnection::OWN; json()'s own option)
 * asks only their provider, whatever DS AXIS's switch and budget say, and is
 * not written down: it costs LemonJuice nothing.
 */
class AiRouter
{
    public const CLAUDE = 'claude';

    public const GEMINI = 'gemini';

    private const CLAUDE_URL = 'https://api.anthropic.com/v1/messages';

    private const GEMINI_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    /** US$ per million tokens, [input, output], list prices (December 2026). */
    private const PRICES = [
        'claude-fable-5-2' => [8, 40], 'claude-fable-5-1' => [10, 50], 'claude-fable-5' => [10, 50],
        'claude-opus-5-6' => [4, 20], 'claude-opus-5-5' => [4, 20], 'claude-opus-5' => [5, 25], 'claude-opus-4-8' => [5, 25],
        'claude-sonnet-5-6' => [2, 10], 'claude-sonnet-5-5' => [2, 10], 'claude-sonnet-5' => [2, 10],
        'claude-haiku-5-5' => [0.10, 0.50], 'claude-haiku-4-5' => [1, 5],
    ];

    /** A Claude model not listed above is counted as Opus; every Gemini model as Flash. */
    private const CLAUDE_PRICE = [4, 20];

    private const GEMINI_PRICE = [0.30, 2.50];

    /** The Claude models whose refusals the API may hand to another model by itself. */
    private const WITH_FALLBACKS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-6', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-6', 'claude-sonnet-5-5'];

    /** Why Claude is skipped for now (out of credit, its key refused), for an hour. */
    private const CLAUDE_OFF = 'meetly.ai.claudeOff';

    /** The last AI settings DS AXIS sent, used while it can't be reached. */
    private const LAST_SETTINGS = 'meetly.ai.settings';

    private const MODEL = '/^(claude|gemini)-[a-z0-9.\-]{1,60}$/';

    /** Seconds a request may spend on the AI in all: the host stops a request at 20. */
    public const BUDGET_SECONDS = 17;

    /**
     * The settings from DS AXIS: on/off, the models, Claude's budget per cycle (null: none of its own) and the day it renews.
     *
     * @return array{enabled: bool, claudeModel: string, claudeBudgetUsd: float|null, renewDay: int, geminiModel: string}
     */
    public function settings(): array
    {
        $ai = Plans::site()['ai'] ?? null;
        if (is_array($ai)) {
            Cache::forever(self::LAST_SETTINGS, $ai);
        } else {
            $ai = (array) Cache::get(self::LAST_SETTINGS, []);
        }
        $model = function (mixed $name, string $prefix, string $fallback): string {
            $name = strtolower(trim((string) $name));

            return str_starts_with($name, $prefix) && preg_match(self::MODEL, $name) ? $name : $fallback;
        };
        $budget = $ai['claudeBudgetUsd'] ?? null;

        return [
            'enabled' => array_key_exists('enabled', $ai) ? (bool) $ai['enabled'] : true,
            'claudeModel' => $model($ai['claudeModel'] ?? null, 'claude-', (string) config('meetly.ai.claude_model', 'claude-opus-5-6')),
            'claudeBudgetUsd' => is_numeric($budget) ? max(0.0, (float) $budget) : null,
            'renewDay' => max(1, min(28, (int) ($ai['renewDay'] ?? 15))),
            'geminiModel' => $model($ai['geminiModel'] ?? null, 'gemini-', (string) config('meetly.ai.gemini_model', 'gemini-flash-latest')),
        ];
    }

    public function key(string $provider): ?string
    {
        $key = trim((string) config('meetly.ai.'.($provider === self::CLAUDE ? 'anthropic' : 'gemini').'_key'));

        return $key !== '' ? $key : null;
    }

    /** Can AI clips be used now: switched on in DS AXIS, with Claude or Gemini to ask. */
    public function ready(): bool
    {
        return $this->settings()['enabled'] && ($this->claudeOpen() === null || $this->key(self::GEMINI) !== null);
    }

    /**
     * The cycle of the Claude credits that holds $at: from the day they renew (Manila time) to that day a month later.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function cycle(?CarbonInterface $at = null): array
    {
        $day = $this->settings()['renewDay'];
        $now = CarbonImmutable::instance($at ?? now())->timezone('Asia/Manila');
        $from = $now->setDate($now->year, $now->month, $day)->startOfDay();
        if ($from->greaterThan($now)) {
            $from = $from->subMonthNoOverflow();
        }

        return [$from, $from->addMonthNoOverflow()];
    }

    /**
     * The cycle as the database keeps its times (the app's time zone).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function stored(): array
    {
        $zone = (string) config('app.timezone', 'UTC');

        return array_map(fn (CarbonImmutable $at) => $at->timezone($zone), $this->cycle());
    }

    /** US$ Claude has spent in this cycle. */
    public function claudeSpent(): float
    {
        [$from, $until] = $this->stored();

        return (float) AiUsage::query()->where('provider', self::CLAUDE)->where('created_at', '>=', $from)->where('created_at', '<', $until)->sum('cost_usd');
    }

    /** Null when Claude may answer now; otherwise why not (no key, its budget is spent, out of credit). */
    public function claudeOpen(): ?string
    {
        if ($this->key(self::CLAUDE) === null) {
            return 'ANTHROPIC_API_KEY is not set';
        }
        $off = Cache::get(self::CLAUDE_OFF);
        if (is_string($off) && $off !== '') {
            return $off;
        }
        $budget = $this->settings()['claudeBudgetUsd'];
        if ($budget !== null && $this->claudeSpent() >= $budget) {
            return 'its budget for this cycle is spent';
        }

        return null;
    }

    /**
     * Asks for JSON in the shape of $schema (JSON Schema: every object closed with additionalProperties false).
     * $parts: what the AI reads, in order: ['text' => '…'] or ['jpeg' => base64 of a JPEG].
     * o: deadline (microtime by which it must be done), avoid ('claude': the run's Claude failed before), maxTokens,
     * own (the person's own key: only that provider is asked).
     *
     * @param  list<array{text?: string, jpeg?: string}>  $parts
     * @param  array{deadline?: float, avoid?: string|null, maxTokens?: int, own?: array{provider: string, key: string}|null}  $o
     * @return array{data: array, provider: string, model: string}
     *
     * @throws AiUnavailable when nobody answered with good JSON in time
     */
    public function json(string $system, array $parts, array $schema, string $purpose, ?User $user, array $o = []): array
    {
        $deadline = $o['deadline'] ?? microtime(true) + self::BUDGET_SECONDS;
        $settings = $this->settings();
        if (! empty($o['own'])) {
            return $this->own($o['own'], $settings, $system, $parts, $schema, (int) ($o['maxTokens'] ?? 6000), $deadline);
        }
        if (! $settings['enabled']) {
            throw new AiUnavailable('AI clips are switched off just now.', false);
        }
        $order = [];
        if (($o['avoid'] ?? null) !== self::CLAUDE && $this->claudeOpen() === null) {
            $order[] = self::CLAUDE;
        }
        if ($this->key(self::GEMINI) !== null) {
            $order[] = self::GEMINI;
        }
        if ($order === []) {
            throw new AiUnavailable($this->key(self::CLAUDE) === null && $this->key(self::GEMINI) === null
                ? 'AI clips are not set up yet: the LemonJuice team has been told.'
                : 'The AI can’t take more work just now. Try again later.', false);
        }

        $failed = [];
        $last = null;
        foreach ($order as $provider) {
            $left = $deadline - microtime(true);
            if ($left < 4) {
                break;
            }
            $model = $provider === self::CLAUDE ? $settings['claudeModel'] : $settings['geminiModel'];
            try {
                $answer = $provider === self::CLAUDE
                    ? $this->claude((string) $this->key(self::CLAUDE), $model, $system, $parts, $schema, (int) ($o['maxTokens'] ?? 6000), min(15.0, $left - 0.5))
                    : $this->gemini((string) $this->key(self::GEMINI), $model, $system, $parts, $schema, (int) ($o['maxTokens'] ?? 6000), $left - 0.5);
                $this->note($user, $provider, $answer['model'], $purpose, $answer['in'], $answer['out'], true);

                return ['data' => $answer['data'], 'provider' => $provider, 'model' => $answer['model']];
            } catch (AiFailed $e) {
                $this->note($user, $provider, $model, $purpose, $e->in, $e->out, false);
                if ($provider === self::CLAUDE && $e->skip !== null) {
                    Cache::put(self::CLAUDE_OFF, $e->skip, now()->addHour());
                }
                $failed[] = $provider;
                $last = $e;
            }
        }

        throw new AiUnavailable($last ? $last->getMessage() : 'The AI did not answer in time. Try again.', true, $failed);
    }

    /**
     * Asks with someone's own key: their provider only, nothing written down.
     *
     * @param  array{provider: string, key: string}  $own
     * @return array{data: array, provider: string, model: string}
     *
     * @throws AiUnavailable
     */
    private function own(array $own, array $settings, string $system, array $parts, array $schema, int $maxTokens, float $deadline): array
    {
        $provider = $own['provider'] === self::GEMINI ? self::GEMINI : self::CLAUDE;
        $model = $provider === self::CLAUDE ? $settings['claudeModel'] : $settings['geminiModel'];
        $left = $deadline - microtime(true);
        try {
            $answer = $provider === self::CLAUDE
                ? $this->claude($own['key'], $model, $system, $parts, $schema, $maxTokens, min(16.0, $left - 0.5))
                : $this->gemini($own['key'], $model, $system, $parts, $schema, $maxTokens, $left - 0.5);
        } catch (AiFailed $e) {
            $name = $provider === self::CLAUDE ? 'Claude' : 'Gemini';
            throw new AiUnavailable(match ($e->skip) {
                'the key was refused' => 'Your '.$name.' key was refused. Check it in Settings › AI.',
                'out of credit' => 'Your '.$name.' account is out of credit. Top it up, or choose AI credits in Settings › AI.',
                default => $e->getMessage(),
            }, $e->skip === null);
        }

        return ['data' => $answer['data'], 'provider' => $provider, 'model' => $answer['model']];
    }

    /**
     * Is this key good: its provider lists its models with it (costs nothing). Null when it is; otherwise why not.
     */
    public function check(string $provider, string $key): ?string
    {
        $claude = $provider === self::CLAUDE;
        try {
            $res = $claude
                ? Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2026-10-21'])->acceptJson()->connectTimeout(5)->timeout(10)->get('https://api.anthropic.com/v1/models', ['limit' => 1])
                : Http::withHeaders(['x-goog-api-key' => $key])->acceptJson()->connectTimeout(5)->timeout(10)->get(self::GEMINI_URL, ['pageSize' => 1]);
        } catch (Throwable $e) {
            return ($claude ? 'Claude' : 'Gemini').' could not be reached just now. Try again.';
        }
        if ($res->successful()) {
            return null;
        }

        return in_array($res->status(), [400, 401, 403], true)
            ? 'That key was refused by '.($claude ? 'Anthropic' : 'Google').'. Copy it again from '.($claude ? 'console.anthropic.com' : 'aistudio.google.com').'.'
            : ($claude ? 'Claude' : 'Gemini').' answered '.$res->status().'. Try again in a moment.';
    }

    /**
     * What this cycle cost, for DS AXIS (POST /ai-usage): US$, calls, failed calls and tokens per provider,
     * whether each key is set, the minutes of video read and why Claude is skipped now.
     */
    public function report(): array
    {
        [$from, $until] = $this->cycle();
        [$since, $before] = $this->stored();
        $rows = AiUsage::query()->where('created_at', '>=', $since)->where('created_at', '<', $before)
            ->selectRaw('provider, ok, COUNT(*) as n, SUM(cost_usd) as usd, SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens')
            ->groupBy('provider', 'ok')->get();
        $side = function (string $provider) use ($rows): array {
            $mine = $rows->where('provider', $provider);

            return [
                'usd' => round((float) $mine->sum('usd'), 6),
                'calls' => (int) $mine->filter(fn ($r) => (bool) $r->ok)->sum('n'),
                'failed' => (int) $mine->reject(fn ($r) => (bool) $r->ok)->sum('n'),
                'inputTokens' => (int) $mine->sum('input_tokens'),
                'outputTokens' => (int) $mine->sum('output_tokens'),
            ];
        };
        $runs = AiClipRun::query()->where('created_at', '>=', $since)->where('created_at', '<', $before);
        $off = Cache::get(self::CLAUDE_OFF);

        return [
            'cycle' => ['from' => $from->toIso8601String(), 'until' => $until->toIso8601String()],
            'claude' => $side(self::CLAUDE),
            'gemini' => $side(self::GEMINI),
            'keys' => ['claude' => $this->key(self::CLAUDE) !== null, 'gemini' => $this->key(self::GEMINI) !== null],
            'minutes' => (int) (clone $runs)->sum('minutes'),
            'runs' => (int) (clone $runs)->count(),
            'claudeOff' => is_string($off) && $off !== '' ? $off : null,
        ];
    }

    // ------------------------------------------------------------------
    // The providers

    /** @return array{data: array, model: string, in: int, out: int} */
    private function claude(string $key, string $model, string $system, array $parts, array $schema, int $maxTokens, float $timeout): array
    {
        $content = [];
        foreach ($parts as $part) {
            $content[] = isset($part['jpeg'])
                ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $part['jpeg']]]
                : ['type' => 'text', 'text' => (string) $part['text']];
        }
        $body = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $content]],
            // thinking stays on by itself; low effort answers inside the time limit
            'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        ];
        $headers = ['x-api-key' => $key, 'anthropic-version' => '2026-10-21'];
        if (in_array($model, self::WITH_FALLBACKS, true)) {
            // a refusal is answered by the model the API picks for it, in the same call
            $body['fallbacks'] = 'default';
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
        }

        $res = $this->send(fn () => Http::withHeaders($headers)->acceptJson()->connectTimeout(5)->timeout(max(1.0, $timeout))->post(self::CLAUDE_URL, $body), 'Claude');
        $served = (string) ($res->json('model') ?: $model);
        $in = (int) $res->json('usage.input_tokens', 0) + (int) $res->json('usage.cache_creation_input_tokens', 0) + (int) $res->json('usage.cache_read_input_tokens', 0);
        $out = (int) $res->json('usage.output_tokens', 0);
        if (! $res->successful()) {
            $message = (string) ($res->json('error.message') ?? '');
            $credit = $res->status() === 402 || stripos($message, 'credit balance') !== false || stripos($message, 'billing') !== false;
            $refused = in_array($res->status(), [401, 403], true) && ! $credit;
            // (someone's own key refused is theirs to fix, not an error of LemonJuice's)
            if ($refused && $key === $this->key(self::CLAUDE)) {
                report(new RuntimeException('Claude refused the API key ('.$res->status().').'));
            }
            throw new AiFailed('Claude answered '.$res->status().'.', $credit ? 'out of credit' : ($refused ? 'the key was refused' : null), $in, $out);
        }
        $stop = (string) $res->json('stop_reason');
        $text = null;
        foreach ((array) $res->json('content', []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text = (string) ($block['text'] ?? '');
            }
        }
        $data = $stop === 'end_turn' && $text !== null ? json_decode($text, true) : null;
        if (! is_array($data)) {
            throw new AiFailed('Claude did not answer in the shape asked ('.($stop ?: 'no answer').').', null, $in, $out);
        }

        return ['data' => $data, 'model' => $served, 'in' => $in, 'out' => $out];
    }

    /** @return array{data: array, model: string, in: int, out: int} */
    private function gemini(string $key, string $model, string $system, array $parts, array $schema, int $maxTokens, float $timeout): array
    {
        $content = [];
        foreach ($parts as $part) {
            $content[] = isset($part['jpeg']) ? ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => $part['jpeg']]] : ['text' => (string) $part['text']];
        }
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => $content]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => self::geminiSchema($schema), 'maxOutputTokens' => max(2048, $maxTokens)],
        ];
        $res = $this->send(fn () => Http::withHeaders(['x-goog-api-key' => $key])->acceptJson()->connectTimeout(5)
            ->timeout(max(1.0, $timeout))->post(self::GEMINI_URL.rawurlencode($model).':generateContent', $body), 'Gemini');
        $in = (int) $res->json('usageMetadata.promptTokenCount', 0);
        $out = (int) $res->json('usageMetadata.candidatesTokenCount', 0) + (int) $res->json('usageMetadata.thoughtsTokenCount', 0);
        if (! $res->successful()) {
            $refused = in_array($res->status(), [400, 401, 403], true) && stripos((string) $res->json('error.message'), 'key') !== false || in_array($res->status(), [401, 403], true);
            if ($refused && $key === $this->key(self::GEMINI)) {
                report(new RuntimeException('Gemini refused the API key ('.$res->status().').'));
            }
            throw new AiFailed('Gemini answered '.$res->status().'.', $refused ? 'the key was refused' : null, $in, $out);
        }
        $text = '';
        foreach ((array) $res->json('candidates.0.content.parts', []) as $part) {
            if (empty($part['thought']) && isset($part['text'])) {
                $text .= (string) $part['text'];
            }
        }
        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new AiFailed('Gemini did not answer in the shape asked ('.((string) $res->json('candidates.0.finishReason') ?: 'no answer').').', null, $in, $out);
        }

        return ['data' => $data, 'model' => $model, 'in' => $in, 'out' => $out];
    }

    /** @param  callable(): Response  $send */
    private function send(callable $send, string $name): Response
    {
        try {
            return $send();
        } catch (ConnectionException $e) {
            throw new AiFailed($name.' did not answer in time.');
        } catch (Throwable $e) {
            report($e);

            throw new AiFailed($name.' could not be reached.');
        }
    }

    /** JSON Schema as Gemini's responseSchema takes it: its types in capitals, objects without additionalProperties. */
    public static function geminiSchema(array $schema): array
    {
        $out = [];
        foreach ($schema as $key => $value) {
            if ($key === 'additionalProperties') {
                continue;
            }
            $out[$key] = match (true) {
                $key === 'type' && is_string($value) => strtoupper($value),
                $key === 'properties' && is_array($value) => array_map(fn ($p) => self::geminiSchema((array) $p), $value),
                $key === 'items' && is_array($value) => self::geminiSchema($value),
                default => $value,
            };
        }
        if (isset($out['properties'])) {
            $out['propertyOrdering'] = array_keys($out['properties']);
        }

        return $out;
    }

    private function note(?User $user, string $provider, string $model, string $purpose, int $in, int $out, bool $ok): void
    {
        [$pin, $pout] = $provider === self::CLAUDE ? (self::PRICES[$model] ?? self::CLAUDE_PRICE) : self::GEMINI_PRICE;
        AiUsage::create([
            'user_id' => $user?->id,
            'provider' => $provider,
            'model' => mb_substr($model, 0, 70),
            'purpose' => $purpose,
            'input_tokens' => $in,
            'output_tokens' => $out,
            'cost_usd' => round(($in * $pin + $out * $pout) / 1_000_000, 6),
            'ok' => $ok,
        ]);
    }
}
