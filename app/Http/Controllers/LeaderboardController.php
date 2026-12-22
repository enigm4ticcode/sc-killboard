<?php

namespace App\Http\Controllers;

use App\Services\Board;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LeaderboardController extends Controller
{
    public function __invoke(Request $request, Board $board): Response
    {
        $period = $request->query('period');
        $period = in_array($period, Board::RANKED_PERIODS, true) ? $period : Board::RANKED_PERIODS[0];

        $kills = $request->query('kills');
        $kills = in_array($kills, Board::BOARDS, true) ? $kills : Board::BOARDS[0];

        return Inertia::render('Leaderboards', ['board' => $kills, 'period' => $period, ...$board->rankings($kills, $period)]);
    }
}
