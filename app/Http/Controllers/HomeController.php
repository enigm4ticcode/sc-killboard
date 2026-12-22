<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Services\Board;
use App\Services\ServerStatus;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    use ReadsQueryText;

    private const int TOP = 5;

    public function __invoke(Request $request, Board $board, ServerStatus $servers): Response
    {
        return Inertia::render('Home', [
            'latest' => fn (): ?array => $board->latest(),
            'feed' => fn (): array => $board->feed(route('home', absolute: false), $this->text($request, 'cursor')),
            'biggest' => fn (): array => $board->shipsOfTheWeek()['biggest'],
            'activity' => fn (): array => $board->activity(),
            'top' => fn (): array => $this->top($board, 'pilots'),
            'organizations' => fn (): array => $this->top($board, 'organizations'),
            'ships' => fn (): array => $board->shipsOfTheWeek()['ships'],
            'places' => fn (): array => $board->dangerousPlaces(),
            'fleet' => fn (): array => $board->latest() === null ? $board->showcase() : [],
            'release' => fn (): array => Present::release(),
            'boardVersion' => fn (): string => $board->version(),
            'servers' => fn (): string => $servers->current(),
        ])->withViewData('structuredData', StructuredData::website());
    }

    /**
     * The first few of the week on each of the two leaderboards.
     *
     * @param  'pilots'|'organizations'  $list
     * @return array<string, list<array<string, mixed>>>
     */
    private function top(Board $board, string $list): array
    {
        return Arr::mapWithKeys(Board::BOARDS, fn (string $name): array => [
            $name => array_slice($board->rankings($name, 'week')[$list], 0, self::TOP),
        ]);
    }
}
