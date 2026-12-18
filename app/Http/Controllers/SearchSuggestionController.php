<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Services\Lookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The list that opens under the search box while somebody types: the first few of each kind.
 */
class SearchSuggestionController extends Controller
{
    use ReadsQueryText;

    private const int MAX_OF_A_KIND = 5;

    public function __invoke(Request $request, Lookup $lookup): JsonResponse
    {
        return response()->json($lookup->named($this->text($request, 'q') ?? '', self::MAX_OF_A_KIND));
    }
}
