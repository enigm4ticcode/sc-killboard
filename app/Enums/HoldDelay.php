<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * How much later the kills of a protected player appear, as an admin chooses it. The words for it are in
 * lang/<locale>/admin.php under "delay.".
 */
enum HoldDelay: string
{
    case QuarterHour = '15m';
    case HalfHour = '30m';
    case OneHour = '1h';
    case TwoHours = '2h';
    case ThreeHours = '3h';
    case SixHours = '6h';
    case TwelveHours = '12h';
    case OneDay = '24h';

    public function minutes(): int
    {
        return (int) $this->value * (str_ends_with($this->value, 'h') ? 60 : 1);
    }

    /**
     * Kills from after this moment are still held.
     */
    public function since(): CarbonImmutable
    {
        return CarbonImmutable::now()->subMinutes($this->minutes());
    }

    public static function longest(): self
    {
        return self::OneDay;
    }
}
