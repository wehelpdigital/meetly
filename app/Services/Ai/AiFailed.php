<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * One AI provider did not give a usable answer (AiRouter): an error, a timeout,
 * or JSON not in the shape asked. skip: why Claude should be left alone for a
 * while (out of credit, its key refused); in and out: the tokens it billed anyway.
 */
class AiFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $skip = null, public readonly int $in = 0, public readonly int $out = 0)
    {
        parent::__construct($message);
    }
}
