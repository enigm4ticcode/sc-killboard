<?php

namespace App\Services\Kills;

use App\Enums\ReporterRole;
use App\Models\Player;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Who sent a report and from which server.
 */
final readonly class Reporter
{
    /**
     * @param  string|null  $gameId  the pilot's number, or null when it belongs to another account's pilot
     * @param  CarbonInterface|null  $knownSince  when that number was first reported as theirs
     */
    public function __construct(
        public User $user,
        public Player $pilot,
        public ?string $gameId,
        public ?CarbonInterface $knownSince,
        public string $environment,
        public ?string $gameVersion,
        public string $appVersion,
    ) {}

    public function roleIn(string $ownerId, string $killerId): ReporterRole
    {
        return match ($this->gameId) {
            $ownerId => ReporterRole::Victim,
            $killerId => ReporterRole::Killer,
            default => ReporterRole::Witness,
        };
    }

    /**
     * Whether the pilot was who they say before this moment. Otherwise anybody could read a number in their log and
     * claim it to rewrite the kill.
     */
    public function wasKnownBefore(CarbonInterface $moment): bool
    {
        return $this->pilot->verified_at !== null || $this->knownSince?->isBefore($moment->startOfSecond()) === true;
    }
}
