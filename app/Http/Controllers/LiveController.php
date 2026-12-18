<?php

namespace App\Http\Controllers;

use App\Services\Board;
use Illuminate\Http\JsonResponse;

/**
 * Open pages ask here every few seconds whether there is a new kill, and reload their list only then.
 */
class LiveController extends Controller
{
    public function __invoke(Board $board): JsonResponse
    {
        return response()->json(['latestId' => $board->latestId()])->header('Cache-Control', 'public, max-age=5');
    }
}
