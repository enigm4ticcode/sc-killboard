<?php

namespace App\Services\Kills;

use App\Models\KillReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Whoever sent reports: an account by its number, or one that was deleted by the random number its reports still have
 * in common.
 */
final readonly class ReportingAccount
{
    private function __construct(public ?int $userId, public ?string $former) {}

    public static function existing(int $userId): self
    {
        return new self($userId, null);
    }

    public static function behind(KillReport $report): self
    {
        return new self($report->user_id, $report->user_id === null ? $report->former_account : null);
    }

    /**
     * The account an address or a job names, or null when it can be none.
     */
    public static function fromKey(string $key): ?self
    {
        return match (true) {
            preg_match('/^[1-9]\d{0,17}$/D', $key) === 1 => new self((int) $key, null),
            Str::isUuid($key) => new self(null, Str::lower($key)),
            default => null,
        };
    }

    public function key(): string
    {
        return (string) ($this->userId ?? $this->former);
    }

    public function exists(): bool
    {
        return ($this->userId !== null && User::query()->whereKey($this->userId)->exists()) || $this->reports()->exists();
    }

    /**
     * @return Builder<KillReport>
     */
    public function reports(): Builder
    {
        // "" is nobody: a report without a trace of its account belongs to no other.
        return $this->userId !== null
            ? KillReport::query()->where('user_id', $this->userId)
            : KillReport::query()->where('former_account', $this->former ?? '');
    }
}
