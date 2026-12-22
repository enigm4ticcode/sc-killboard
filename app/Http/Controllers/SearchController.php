<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Services\Lookup;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SearchController extends Controller
{
    use ReadsQueryText;

    /** Of each kind. The page says when there are more. */
    private const int MAX_RESULTS = 24;

    public function __invoke(Request $request, Lookup $lookup): Response
    {
        $query = $this->text($request, 'q') ?? '';

        // One more than is shown, which tells whether there are more.
        $found = $lookup->named($query, self::MAX_RESULTS + 1);

        return Inertia::render('Search', [
            'query' => $query,
            ...array_map(fn (array $rows): array => array_slice($rows, 0, self::MAX_RESULTS), $found),
            'cut' => array_keys(array_filter($found, fn (array $rows): bool => count($rows) > self::MAX_RESULTS)),
        ]);
    }
}
