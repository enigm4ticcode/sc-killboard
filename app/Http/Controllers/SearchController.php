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

    private const int MAX_RESULTS = 8;

    public function __invoke(Request $request, Lookup $lookup): Response
    {
        $query = $this->text($request, 'q') ?? '';

        return Inertia::render('Search', ['query' => $query, ...$lookup->named($query, self::MAX_RESULTS)]);
    }
}
