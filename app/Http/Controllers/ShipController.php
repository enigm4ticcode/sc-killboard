<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Models\Ship;
use App\Services\Board;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ShipController extends Controller
{
    use ReadsQueryText;

    public function __invoke(string $ship, Request $request, Board $board): Response|RedirectResponse
    {
        $found = preg_match('/^[A-Za-z0-9_-]{1,96}$/', $ship) === 1
            ? Ship::query()->with('baseShip', 'listedAs')->whereRaw('lower(class_name) = ?', [strtolower($ship)])->first()
            : null;

        abort_if($found === null, 404);

        // Another spelling of the class name, or a class name that shares the page of another one.
        $listed = $found->listedAs ?? $found;

        if ($listed->class_name !== $ship) {
            return redirect()->route('ships.show', [...$request->query(), 'ship' => $listed->class_name]);
        }

        $show = $this->side($request);

        return Inertia::render('ShipShow', [
            'ship' => Present::ship($found),
            ...$board->shipFacts($found),
            'feed' => fn (): array => $board->shipFeed(
                $found, $show, route('ships.show', $found->class_name, absolute: false), $this->text($request, 'cursor'),
            ),
            'show' => $show,
        ])->withViewData('structuredData', StructuredData::breadcrumbs(
            [$found->name, route('ships.show', $found->class_name, absolute: false)],
        ));
    }
}
