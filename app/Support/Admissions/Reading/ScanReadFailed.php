<?php

namespace App\Support\Admissions\Reading;

use RuntimeException;
use Throwable;

/**
 * A scan could not be read. `retryable` says whether trying again later can
 * help (the service was busy, rate-limited, or unreachable) or not (the key
 * is wrong, the request was refused). The message is shown to staff beside
 * the scan, so it is written for them.
 */
class ScanReadFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
