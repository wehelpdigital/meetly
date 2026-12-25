<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * No AI answered (AiRouter::json), in words for the person. again: the same
 * call may well work when it is sent again (a timeout, an overloaded
 * provider); failed: the providers that were asked and failed.
 */
class AiUnavailable extends RuntimeException
{
    /** @param  list<string>  $failed */
    public function __construct(string $message, public readonly bool $again = true, public readonly array $failed = [])
    {
        parent::__construct($message);
    }
}
