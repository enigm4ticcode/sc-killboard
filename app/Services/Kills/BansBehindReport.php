<?php

namespace App\Services\Kills;

use App\Models\Ban;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * The bans, past and present, that have to do with one report (Bans::behind).
 */
final readonly class BansBehindReport
{
    /**
     * @param  string  $pilot  the name of the pilot, for an answer
     * @param  Collection<int, Ban>  $theirs  on the person who reports, or on the pilot by name and number
     * @param  Collection<int, Ban>  $sameName  on a pilot of this name with another number
     * @param  Collection<int, Ban>  $sameNumber  on a pilot with this number and another name
     * @param  bool  $hasProof  whether the reporting account has shown that the pilot is its own
     */
    public function __construct(
        public string $pilot,
        private Collection $theirs,
        private Collection $sameName,
        private Collection $sameNumber,
        private bool $hasProof,
    ) {}

    /**
     * The ban because of which the report counts for nothing, or null: the one that lasts longest.
     */
    public function current(): ?Ban
    {
        return $this->theirs->filter->isCurrent()
            ->sortByDesc(fn (Ban $ban): int => $ban->ends_at?->getTimestamp() ?? PHP_INT_MAX)
            ->first();
    }

    /**
     * Whether another account's ban is on a pilot of this name, unless the reporting account has shown that the pilot
     * is its own and the banned one had not. Nothing here says that there is a ban: the answer is the one for every
     * pilot that belongs to somebody else.
     */
    public function takesTheName(): bool
    {
        return $this->sameName->contains(fn (Ban $ban): bool => $ban->isCurrent() && ($ban->is_proven || ! $this->hasProof));
    }

    /**
     * Whether a banned pilot has this number, and the reporting account has not shown whose pilot it is.
     */
    public function takesTheNumber(): bool
    {
        return ! $this->hasProof && $this->sameNumber->contains->isCurrent();
    }

    /**
     * The account that is or was banned with this number under another name, or null.
     */
    public function bannedAccountWithTheNumber(): ?int
    {
        return $this->sameNumber->first()?->user_id;
    }

    /**
     * Whether something happened while one of these bans lasted. The app may send it later, and it does not count then
     * either. A ban that was taken back covers nothing.
     */
    public function cover(CarbonInterface $moment): bool
    {
        return $this->theirs->concat($this->sameName->where('is_proven', true))->contains(fn (Ban $ban): bool => $ban->covers($moment));
    }
}
