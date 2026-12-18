<?php

namespace App\Http\Controllers;

use App\Services\Board;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LeaderboardController extends Controller
{
    private const array PERIODS = ['week', 'month', 'all'];

    public function __invoke(Request $request, Board $board): Response
    {
        $period = $request->query('period');
        $period = in_array($period, self::PERIODS, true) ? $period : self::PERIODS[0];

        return Inertia::render('Leaderboards', ['period' => $period, ...$board->rankings($period)]);
    }
}
