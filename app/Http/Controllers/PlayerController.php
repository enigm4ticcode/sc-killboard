<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Models\Player;
use App\Services\Board;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PlayerController extends Controller
{
    use ReadsQueryText;

    public function __invoke(string $name, Request $request, Board $board): Response|RedirectResponse
    {
        $player = preg_match(Player::NAME_PATTERN, $name) === 1 ? Player::findByName($name) : null;

        abort_if($player === null, 404);

        if ($player->name !== $name) {
            return redirect()->route('players.show', [...$request->query(), 'name' => $player->name]);
        }

        $show = $this->side($request);
        $facts = null;

        // Five props share the facts, and a visitor who only asks for older kills needs none of them: read when the
        // first is asked for, and once.
        $fact = function (string $name) use ($board, $player, &$facts): ?array {
            $facts ??= $board->pilotFacts($player);

            return $facts[$name];
        };

        return Inertia::render('PlayerShow', [
            'pilot' => fn (): array => Present::pilot($player->loadMissing('organization')),
            'ban' => fn (): ?array => $fact('ban'),
            'tally' => fn (): array => $fact('tally'),
            'marks' => fn (): array => $fact('marks'),
            'flown' => fn (): array => $fact('flown'),
            'places' => fn (): array => $fact('places'),
            'feed' => fn (): array => $board->pilotFeed(
                $player, $show, route('players.show', $player->name, absolute: false), $this->text($request, 'cursor'),
            ),
            'show' => $show,
            'isViewer' => $request->user() !== null && $player->user_id === $request->user()->id,
        ])->withViewData('structuredData', StructuredData::breadcrumbs(
            [$player->name, route('players.show', $player->name, absolute: false)],
        ));
    }
}
