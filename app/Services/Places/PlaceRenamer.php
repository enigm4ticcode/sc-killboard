<?php

namespace App\Services\Places;

use App\Models\Kill;
use App\Services\Board;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Gives kills that are already stored the name their place has now. Names get better later: through places:sync,
 * a correction in config/places.php or a second account that saw the same name.
 */
class PlaceRenamer
{
    private const int KILLS_AT_ONCE = 500;

    private const string CORRECTIONS_KEY = 'places.corrections';

    public function __construct(
        private readonly PlaceNames $names,
        private readonly PlaceCatalog $catalog,
        private readonly Board $board,
    ) {}

    /**
     * @param  string|null  $code  only the kills at this place, otherwise all
     * @return int how many kills changed
     */
    public function rename(?string $code = null): int
    {
        $corrections = $this->fingerprint();
        $changed = 0;

        $stored = Kill::query()->toBase()
            ->whereNotNull('place_code')
            ->when($code !== null, fn ($query) => $query->where('place_code', $code))
            ->select('place_code', 'place_source', 'system', 'place')->distinct()
            ->get()->groupBy('place_code');

        foreach ($stored as $placeCode => $variants) {
            $changed += $this->renameAt((string) $placeCode, $variants);
        }

        if ($changed > 0) {
            $this->board->refresh();
        }

        if ($code === null) {
            Cache::forever(self::CORRECTIONS_KEY, $corrections);
        }

        return $changed;
    }

    /**
     * Whether config/places.php changed since the last time all kills were looked at, as it does with a deploy.
     */
    public function hasNewCorrections(): bool
    {
        return Cache::get(self::CORRECTIONS_KEY) !== $this->fingerprint();
    }

    /**
     * @param  Collection<int, object{place_code: string, place_source: string|null, system: string|null, place: string|null}>  $variants  the different names stored for this code
     */
    private function renameAt(string $code, Collection $variants): int
    {
        $name = $this->names->forCode($code);
        $changed = 0;

        foreach ($variants as $variant) {
            // Only the star system was known: a name somebody reported for its code is none for these kills.
            if ($variant->place_source === 'telemetry' && $variant->place === null && $name['is_settled']) {
                continue;
            }

            $new = $variant->place_source === 'telemetry' && ! $name['is_settled']
                // The telemetry named the place itself; that is better than a guess from the code.
                ? ['system' => $this->systemFor($variant->system, $name['system']), 'place' => $variant->place]
                // A code that does not tell the system leaves the one the report knew.
                : ['system' => $name['system'] ?? $variant->system, 'place' => $name['place']];

            if ($new !== ['system' => $variant->system, 'place' => $variant->place]) {
                $changed += $this->store((array) $variant, $new);
            }
        }

        return $changed;
    }

    /**
     * The star system the telemetry named, unless that is no system this site knows: before the list had a new
     * system, its name was stored as the reporter's game showed it, also in another language.
     */
    private function systemFor(?string $reported, ?string $inCode): ?string
    {
        return $inCode === null || $inCode === $reported || $this->catalog->isSystem($reported) ? $reported : $inCode;
    }

    /**
     * "updated_at" stays: nothing about the kill itself changed.
     *
     * @param  array<string, string|null>  $old
     * @param  array{system: string|null, place: string|null}  $new
     */
    private function store(array $old, array $new): int
    {
        $changed = 0;

        Kill::query()->where($old)->select('id')->chunkById(self::KILLS_AT_ONCE, function ($kills) use ($old, $new, &$changed): void {
            // Asks for the old name again: a report that came in since then may have moved the kill to another place.
            $changed += Kill::query()->whereKey($kills->modelKeys())->where($old)->toBase()->update($new);
        });

        return $changed;
    }

    private function fingerprint(): string
    {
        return hash('xxh128', serialize(config('places')));
    }
}
