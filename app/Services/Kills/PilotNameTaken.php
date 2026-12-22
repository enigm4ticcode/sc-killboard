<?php

namespace App\Services\Kills;

use RuntimeException;

/**
 * This account cannot report as this pilot yet. The RSI profile check shows whose pilot it is.
 */
final class PilotNameTaken extends RuntimeException
{
    private function __construct(public readonly string $pilot, string $message)
    {
        parent::__construct($message);
    }

    public static function byAnother(string $pilot): self
    {
        return new self($pilot, "Another account already reports kills as {$pilot}. Show that this pilot is yours to go on.");
    }

    public static function byNumber(string $pilot): self
    {
        return new self($pilot, "Another account already reports kills with the game number of {$pilot}. Show that this pilot is yours to go on.");
    }

    public static function byTooMany(string $pilot): self
    {
        return new self($pilot, "This account already reports kills as several pilots. Show that {$pilot} is yours to go on.");
    }
}
