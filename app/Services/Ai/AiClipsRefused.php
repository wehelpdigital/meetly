<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * AI clips can't do this for the person (AiClipFinder): not on their plan, no
 * minutes left this month, a search that has ended. Its message is for them;
 * status is the HTTP status it is answered with.
 */
class AiClipsRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
