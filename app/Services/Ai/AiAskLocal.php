<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * A step of an AI run on the person's computer (AiConnection::LOCAL): instead of
 * asking an AI here, the browser is given what to ask (system, text, the JSON
 * Schema of the answer), asks the AI on the computer, and sends the same step
 * again with its answer. Pictures are left out: most AIs on a computer read text only.
 */
class AiAskLocal extends RuntimeException
{
    /** @param  array<string, mixed>  $schema */
    public function __construct(public readonly string $system, public readonly string $text, public readonly array $schema)
    {
        parent::__construct('Ask the AI on this computer.');
    }

    /** @param  list<array{text?: string, jpeg?: string}>  $parts */
    public static function for(string $system, array $parts, array $schema): self
    {
        $text = implode("\n", array_filter(array_map(fn (array $part) => isset($part['text']) && ! str_starts_with((string) $part['text'], 'Picture at ') ? (string) $part['text'] : null, $parts)));

        return new self(
            $system."\n\nAnswer with one JSON object only, nothing before or after it, in the shape of this JSON Schema:\n".json_encode($schema, JSON_UNESCAPED_SLASHES),
            $text,
            $schema,
        );
    }

    /** @return array{system: string, text: string, schema: array<string, mixed>} */
    public function toArray(): array
    {
        return ['system' => $this->system, 'text' => $this->text, 'schema' => $this->schema];
    }
}
