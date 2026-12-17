<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Services\Board;
use App\Support\Present;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class SearchController extends Controller
{
    use ReadsQueryText;

    private const int MIN_LENGTH = 2;

    private const int MAX_RESULTS = 8;

    public function __invoke(Request $request, Board $board): Response
    {
        $query = $this->text($request, 'q') ?? '';
        $term = mb_strlen($query) < self::MIN_LENGTH ? null : $query;

        return Inertia::render('Search', [
            'query' => $query,
            'pilots' => $term === null ? [] : $this->matching(Player::query()->with('organization'), ['name_key'], $term)
                ->get()->map(Present::pilot(...))->all(),
            'organizations' => $term === null ? [] : $this->matching(Organization::query(), ['lower(name)', 'lower(spectrum_id)'], $term)
                ->get()->map(Present::organization(...))->all(),
            'ships' => $term === null ? [] : $this->matching(Ship::query()->with('baseShip'), ['lower(name)'], $term)
                ->get()->map(Present::ship(...))->all(),
            'places' => $term === null ? [] : $board->placesNamed($term, self::MAX_RESULTS),
        ]);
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
            ->orderByRaw($expressions[0])
            ->limit(self::MAX_RESULTS);
    }
}
