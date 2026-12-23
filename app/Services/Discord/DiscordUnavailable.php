<?php

namespace App\Services\Discord;

use RuntimeException;
use Throwable;

/**
 * Discord does not answer, has trouble of its own or asks the site to slow down. The same request works later.
 */
class DiscordUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
