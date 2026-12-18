<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Services\Board;
use App\Services\ServerStatus;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    use ReadsQueryText;

    private const int TOP = 5;

    private const int TOP_PILOTS = 10;

    public function __invoke(Request $request, Board $board, ServerStatus $servers): Response
    {
        return Inertia::render('Home', [
            'latest' => fn (): ?array => $board->latest(),
            'feed' => fn (): array => $board->feed(route('home', absolute: false), $this->text($request, 'cursor')),
            'biggest' => fn (): array => $board->rankings('week')['biggest'],
            'activity' => fn (): array => $board->activity(),
            'top' => fn (): array => array_slice($board->rankings('week')['pilots'], 0, self::TOP_PILOTS),
            'organizations' => fn (): array => array_slice($board->rankings('week')['organizations'], 0, self::TOP),
            'ships' => fn (): array => array_slice($board->rankings('week')['ships'], 0, self::TOP),
            'places' => fn (): array => $board->dangerousPlaces(),
            'fleet' => fn (): array => $board->latest() === null ? $board->showcase() : [],
            'release' => fn (): array => Present::release(),
            'latestId' => fn (): int => $board->latestId(),
            'servers' => fn (): string => $servers->current(),
        ])->withViewData('structuredData', StructuredData::website());
    }
}
