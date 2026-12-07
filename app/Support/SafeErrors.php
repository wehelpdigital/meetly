<?php

namespace App\Support;

use RuntimeException;
use Throwable;

/**
 * Which error messages may reach the screen. Meetly's own errors are plain
 * RuntimeExceptions written for people ("Your storage is full"). Database
 * errors (QueryException) and the bucket's (AwsException) are
 * RuntimeExceptions too, but they carry SQL, hosts and keys: those are logged
 * and replaced. (Port of DS AXIS's StudioErrors.)
 */
final class SafeErrors
{
    public static function isOwn(Throwable $e): bool
    {
        return get_class($e) === RuntimeException::class;
    }

    /** Meetly's own message as it is; anything else logged and replaced by $fallback. */
    public static function say(Throwable $e, string $fallback): string
    {
        if (self::isOwn($e)) {
            return $e->getMessage();
        }
        report($e);

        return $fallback;
    }
}
