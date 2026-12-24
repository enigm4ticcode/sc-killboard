<?php

namespace App\Services\Kills;

use App\Models\Player;
use App\Models\Protection;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Whose kills are held now, for every question about kills (Kill::notHeld()).
 *
 * A page asks dozens of them, and nearly always nobody is protected, so the protections are read once in a request:
 * there is one of these for each (AppServiceProvider). A protection that changes in between is forgotten here
 * (Protection), and one that ends is not counted from that moment on.
 */
class ProtectedPilots
{
    /** @var Collection<int, Protection>|null */
    private ?Collection $protections = null;

    /**
     * @return list<array{CarbonInterface, list<int>}> kills from after this moment with one of these pilots are held
     */
    public function held(): array
    {
        $this->protections ??= Protection::query()->current()->get()->toBase();

        return $this->protections->filter->isCurrent()->groupBy(fn (Protection $protection): string => $protection->delay->value)
            // Read each time: the report of a first kill gives an account its pilot in the middle of a request.
            ->map(fn (Collection $same): array => [$same->first()->delay->since(), Player::query()->whereIn('user_id', $same->pluck('user_id'))->pluck('id')->all()])
            ->values()->all();
    }

    public function forget(): void
    {
        $this->protections = null;
    }
}
