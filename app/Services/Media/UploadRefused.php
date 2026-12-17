<?php

namespace App\Services\Media;

use RuntimeException;

/**
 * A chunk or a finish the upload could not take as it came, with what the
 * browser should do about it (Studio.upload in studio-core.js reads these):
 *
 *   409 + next     the server expects chunk `next`: send from there
 *   503            the chunk arrived cut short (the connection or a time
 *                  limit): send the same chunk again
 *   410 + restart  the stored file is not whole: the upload starts over
 */
class UploadRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly ?int $next = null, public readonly bool $restart = false)
    {
        parent::__construct($message);
    }

    /**
     * The JSON answer's extra fields.
     *
     * @return array{next?: int, restart?: bool}
     */
    public function hints(): array
    {
        return array_filter(['next' => $this->next, 'restart' => $this->restart ?: null], fn (mixed $value): bool => $value !== null);
    }
}
