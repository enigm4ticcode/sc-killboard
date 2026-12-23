<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * How long a ban lasts, as an admin chooses it. The words for it are in lang/<locale>/admin.php under "length.".
 */
enum BanLength: string
{
    case OneDay = '1d';
    case ThreeDays = '3d';
    case OneWeek = '7d';
    case TwoWeeks = '14d';
    case OneMonth = '30d';
    case ThreeMonths = '90d';
    case SixMonths = '180d';
    case OneYear = '365d';
    case Forever = 'forever';

    /**
     * When a ban that begins now is over, or null when it never is.
     */
    public function until(): ?CarbonImmutable
    {
        return $this === self::Forever ? null : CarbonImmutable::now()->addDays((int) $this->value);
    }
}
