<?php

namespace App\Jobs;

use App\Models\Organization;
use App\Models\Player;
use App\Services\Pictures\Pictures;
use App\Services\Rsi\CitizenPage;
use App\Services\Rsi\Pace;
use App\Services\Rsi\RsiUnreachable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Carbon;

/**
 * Updates a pilot's picture and organization from their public RSI profile. When RSI cannot be reached the
 * job is tried again, every hour for about ten hours, and nothing that is stored changes. Nothing else asks for a
 * pilot who is named only once, so giving up early would leave them without a picture for good.
 *
 * RSI is asked at a pace (App\Services\Rsi\Pace). A job whose turn it is not yet goes back to the queue and
 * waits. That is no failure, so it has no limit of tries; only real failures are counted, by the attribute. It
 * is an attribute and no property because the release that still runs during a deploy has to be able to read
 * this job as well.
 */
#[MaxExceptions(12)]
class RefreshPlayerProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    /** @var list<int> */
    public array $backoff = [60, 600, 3600];

    /** A day: the wait for a turn can be long, and until then no second job for the same pilot is needed. */
    public int $uniqueFor = 86400;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Player $player)
    {
        $this->onQueue('profiles');
    }

    public function uniqueId(): string
    {
        return (string) $this->player->id;
    }

    /**
     * @throws RsiUnreachable
     */
    public function handle(CitizenPage $rsi, Pace $pace, Pictures $pictures): void
    {
        if ($this->player->removed_key !== null || $this->isDoneAlready()) {
            return;
        }

        $wait = $pace->wait(Pace::PROFILES);

        if ($wait > 0) {
            $this->comeBackIn($wait);

            return;
        }

        try {
            $profile = $rsi->find($this->player->name);
        } catch (RsiUnreachable $exception) {
            // A break began with this very answer: wait like everybody else. Anything else is a failure.
            if ($pace->pausedFor(Pace::PROFILES) === 0) {
                throw $exception;
            }

            $this->comeBackIn($pace->pausedFor(Pace::PROFILES));

            return;
        }

        if ($profile === null) {
            // Renamed, or not a pilot after all. What is stored stays; the next look is due in a month.
            $this->player->update(['profile_checked_at' => now()]);

            return;
        }

        $organization = $this->organization($profile->organization);

        if (! $this->store(['avatar' => $profile->avatar, 'organization_id' => $organization?->id, 'profile_checked_at' => now()])) {
            return;
        }

        // The copies are made at once when the pace has turns left. Else they wait for pictures:catch-up.
        $pictures->follow($this->player);

        if ($organization !== null) {
            $pictures->follow($organization);
        }
    }

    /**
     * Stores what the profile shows, unless the pilot was taken off the board while RSI was being asked. This job
     * read the pilot before that, and would give a removed pilot the picture and the organization back.
     *
     * @param  array{avatar: string|null, organization_id: int|null, profile_checked_at: Carbon}  $shown
     * @return bool whether the pilot is still on the board
     */
    private function store(array $shown): bool
    {
        if (Player::query()->whereKey($this->player->id)->whereNull('removed_key')->update($shown) === 0) {
            return false;
        }

        $this->player->forceFill($shown)->syncOriginal();

        return true;
    }

    /**
     * Organizations are recognized by their id only: names and logos change.
     *
     * @param  array{sid: string, name: string, logo: string|null}|null  $shown
     */
    private function organization(?array $shown): ?Organization
    {
        if ($shown === null) {
            return null;
        }

        return Organization::query()->updateOrCreate(
            ['spectrum_id' => $shown['sid']],
            ['name' => $shown['name'], 'icon' => $shown['logo']],
        );
    }

    /**
     * A job that waited longer than its lock lasts can be followed by a second one for the same pilot. The
     * second one finds that the profile was looked up after it was queued, and asks RSI nothing.
     */
    private function isDoneAlready(): bool
    {
        $queuedAt = $this->job?->payload()['createdAt'] ?? null;

        return $queuedAt !== null && $this->player->profile_checked_at?->getTimestamp() > $queuedAt;
    }

    /**
     * Back to the queue, for as long as the pace says: it gives every job that waits a minute of its own to come
     * back in (Pace::wait), so a long line empties as fast as the pace allows. A job looks again after an hour at
     * the latest, also during a longer break.
     */
    private function comeBackIn(int $seconds): void
    {
        $this->release(min(3600, $seconds));
    }
}
