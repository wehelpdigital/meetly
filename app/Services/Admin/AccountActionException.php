<?php

namespace App\Services\Admin;

use RuntimeException;

/** An admin action that was refused, with a message the admin reads and an HTTP status for API callers. */
class AccountActionException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
