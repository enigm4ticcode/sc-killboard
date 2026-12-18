<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Services\Board;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class KillController extends Controller
{
    use ReadsQueryText;

    public function index(Request $request, Board $board): Response
    {
        $system = $this->text($request, 'system');
        $ship = $this->text($request, 'ship');

        return Inertia::render('Kills', [
            'feed' => fn (): array => $board->filteredFeed(
                route('kills.index', absolute: false), $this->text($request, 'cursor'), $system, $ship,
            ),
            'systems' => fn (): array => $board->systems(),
            'filters' => ['system' => $system, 'ship' => $ship],
            'latestId' => fn (): int => $board->latestId(),
            'newest' => ! $board->isOlderPage($this->text($request, 'cursor')),
        ]);
    }

    public function show(string $kill, Board $board): Response
    {
        // More digits than an id can have would be an error in the database instead of "not found".
        $found = strlen($kill) <= 18 ? $board->find((int) $kill) : null;

        abort_if($found === null, 404);

        return Inertia::render('KillShow', [
            'kill' => Present::kill($found),
            'alsoToday' => fn (): array => $board->aroundTheSameTime($found),
            // For the sentence that says why a confirmed kill is not counted.
            'limits' => [
                'tenMinutes' => (int) config('killboard.counting.most_in_ten_minutes'),
                'day' => (int) config('killboard.counting.most_in_a_day'),
                'sameVictim' => (int) config('killboard.counting.most_of_one_victim_in_a_day'),
            ],
        ])->withViewData('structuredData', StructuredData::breadcrumbs(
            [StructuredData::text('nav.kills'), route('kills.index', absolute: false)],
            [StructuredData::killName($found), route('kills.show', $found->id, absolute: false)],
        ));
    }
}
