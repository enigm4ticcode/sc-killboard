<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Support\Present;
use App\Support\Spelling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Finds pilots, organizations, ships and places by name, for the results page and for the list under the search box.
 */
class Lookup
{
    private const int MIN_LENGTH = 2;

    /**
     * How many rows Postgres hands over to be checked for a typing mistake.
     */
    private const int CANDIDATES = 50;

    /**
     * How much of the text has to be in a name for Postgres to hand the row over, from 0 to 1. Low on purpose: it
     * only has to let through every name that is one or two letters away.
     */
    private const string CANDIDATE_CLOSENESS = '0.3';

    public function __construct(private Board $board) {}

    /**
     * What the board has under a name, each kind by itself. Nothing for text of fewer than two characters.
     *
     * @return array{pilots: list<array<string, mixed>>, organizations: list<array<string, mixed>>, ships: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    public function named(string $text, int $limit): array
    {
        if (mb_strlen($text) < self::MIN_LENGTH) {
            return ['pilots' => [], 'organizations' => [], 'ships' => [], 'places' => []];
        }

        return [
            'pilots' => $this->found(Player::query()->with('organization'), ['name_key'], ['name'], $text, $limit)
                ->map(Present::pilot(...))->all(),
            'organizations' => $this->found(Organization::query(), ['lower(name)', 'lower(spectrum_id)'], ['name', 'spectrum_id'], $text, $limit)
                ->map(Present::organization(...))->all(),
            'ships' => $this->found(Ship::query()->with('baseShip', 'listedAs')->whereNull('listed_as_id'), ['lower(name)'], ['name'], $text, $limit)
                ->map(Present::ship(...))->all(),
            'places' => $this->board->placesNamed($text, $limit),
        ];
    }

    /**
     * Rows whose name contains the term. When there are none, rows whose name is the term but for a typing mistake.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $rows
     * @param  non-empty-list<literal-string>  $expressions  the names in lower case, for the database
     * @param  non-empty-list<string>  $names  the attributes that hold the same names
     * @return Collection<int, T>
     */
    private function found(Builder $rows, array $expressions, array $names, string $term, int $limit): Collection
    {
        $found = $this->matching($rows->clone(), $expressions, $term)->limit($limit)->get();

        return $found->isEmpty() && Spelling::canGuessFrom($term) && $rows->getConnection()->getDriverName() === 'pgsql'
            ? $this->misspelled($rows, $expressions, $names, $term, $limit)
            : $found;
    }

    /**
     * Rows where one of the names is the term but for a typing mistake, those with the fewest mistakes first.
     *
     * Only Postgres can pick the candidates (pg_trgm): its "<%" finds names that share enough groups of three
     * letters with the term. How much is enough comes from a setting, which "set local" changes for this one
     * question only. Postgres also has to be told to use the index: it prices comparing every name far too low,
     * and would do that until the table is large (150 ms instead of 7 with 60,000 pilots).
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $rows
     * @param  non-empty-list<literal-string>  $expressions
     * @param  non-empty-list<string>  $names
     * @return Collection<int, T>
     */
    private function misspelled(Builder $rows, array $expressions, array $names, string $term, int $limit): Collection
    {
        $close = implode(' or ', array_map(static fn (string $expression): string => "? <% {$expression}", $expressions));
        $closeness = implode(', ', array_map(static fn (string $expression): string => "word_similarity(?, {$expression})", $expressions));
        $terms = array_fill(0, count($expressions), Str::lower($term));
        $connection = $rows->getConnection();

        $candidates = $connection->transaction(function () use ($connection, $rows, $expressions, $close, $closeness, $terms): Collection {
            $connection->statement('set local pg_trgm.word_similarity_threshold = '.self::CANDIDATE_CLOSENESS);
            $connection->statement('set local enable_seqscan = off');

            return $rows
                ->whereRaw("({$close})", $terms)
                ->orderByRaw("greatest({$closeness}) desc", $terms)
                ->orderByRaw($expressions[0])
                ->limit(self::CANDIDATES)
                ->get();
        });

        $mistakes = $candidates->mapWithKeys(fn (Model $row): array => [
            $row->getKey() => Spelling::mistakes($term, ...array_map(static fn (string $name): string => (string) $row->getAttribute($name), $names)),
        ]);

        return $candidates
            ->filter(fn (Model $row): bool => $mistakes[$row->getKey()] !== null)
            ->sortBy(fn (Model $row): int => $mistakes[$row->getKey()])
            ->take($limit)
            ->values();
    }

    /**
     * Rows where one of the lower-case expressions contains the term, those that start with it first.
     * "!" is the escape character because both SQLite and Postgres accept it without surprises.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $rows
     * @param  non-empty-list<literal-string>  $expressions
     * @return Builder<T>
     */
    private function matching(Builder $rows, array $expressions, string $term): Builder
    {
        $term = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($term));
        $matches = implode(' or ', array_map(static fn (string $expression): string => "{$expression} like ? escape '!'", $expressions));

        return $rows
            ->whereRaw("({$matches})", array_fill(0, count($expressions), "%{$term}%"))
            ->orderByRaw("case when {$matches} then 0 else 1 end", array_fill(0, count($expressions), "{$term}%"))
            ->orderByRaw($expressions[0]);
    }
}
