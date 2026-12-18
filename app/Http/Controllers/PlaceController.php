<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Services\Board;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A star system, or one place in it. Both exist as soon as a kill was reported from there.
 */
class PlaceController extends Controller
{
    use ReadsQueryText;

    public function __invoke(Request $request, Board $board, string $system, ?string $place = null): Response
    {
        abort_unless($board->hasKillsAt($system, $place), 404);

        $url = (string) Present::placeUrl($system, $place);
        $systemUrl = (string) Present::placeUrl($system);

        return Inertia::render('PlaceShow', [
            'system' => ['name' => $system, 'url' => $systemUrl],
            'place' => $place === null ? null : ['name' => $place, 'url' => $url],
            ...$board->placeFacts($system, $place),
            'feed' => fn (): array => $board->placeFeed($system, $place, $url, $this->text($request, 'cursor')),
        ])->withViewData('structuredData', StructuredData::breadcrumbs(
            [$system, $systemUrl],
            ...($place === null ? [] : [[$place, $url]]),
        ));
    }
}
