<?php

namespace App\Jobs;

use App\Models\Organization;
use App\Models\Player;
use App\Services\Rsi\CitizenPage;
use App\Services\Rsi\RsiUnreachable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Updates a pilot's picture and organization from their public RSI profile. When RSI cannot be reached the
 * job is tried again and nothing that is stored changes.
 */
class RefreshPlayerProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public int $uniqueFor = 3600;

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
    public function handle(CitizenPage $rsi): void
    {
        if ($this->player->removed_key !== null) {
            return;
        }

        $profile = $rsi->find($this->player->name);

        if ($profile === null) {
            // Renamed, or not a pilot after all. What is stored stays; the next look is due in some days.
            $this->player->update(['profile_checked_at' => now()]);

            return;
        }

        $this->player->update([
            'avatar' => $profile->avatar,
            'organization_id' => $this->organization($profile->organization)?->id,
            'profile_checked_at' => now(),
        ]);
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
}
