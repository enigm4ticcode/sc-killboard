<?php

namespace App\Models;

use App\Enums\HoldDelay;
use App\Services\Kills\ProtectedPilots;
use Database\Factories\ProtectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * While it lasts, the kills this account's pilots are part of appear later by "delay" (Kill::held()). An account has one
 * row at most. One that is over does nothing any more, and is replaced when the account is protected again.
 *
 * Nothing that everybody can see may tell who is protected, or that anybody is.
 */
#[Fillable(['user_id', 'delay', 'ends_at'])]
class Protection extends Model
{
    /** @use HasFactory<ProtectionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::saved(fn () => app(ProtectedPilots::class)->forget());
        static::deleted(fn () => app(ProtectedPilots::class)->forget());
    }

    protected function casts(): array
    {
        return ['delay' => HoldDelay::class, 'ends_at' => 'datetime'];
    }

    public function isCurrent(): bool
    {
        return $this->ends_at->isFuture();
    }

    /**
     * @param  Builder<Protection>  $protections
     */
    #[Scope]
    protected function current(Builder $protections): void
    {
        $protections->where('ends_at', '>', now());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
