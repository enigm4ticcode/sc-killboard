<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsQueryText;
use App\Models\Organization;
use App\Services\Board;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    use ReadsQueryText;

    public function __invoke(string $organization, Request $request, Board $board): Response|RedirectResponse
    {
        $found = preg_match('/^[A-Za-z0-9_-]{1,32}$/', $organization) === 1
            ? Organization::query()->whereRaw('lower(spectrum_id) = ?', [strtolower($organization)])->first()
            : null;

        abort_if($found === null, 404);

        if ($found->spectrum_id !== $organization) {
            return redirect()->route('organizations.show', [...$request->query(), 'organization' => $found->spectrum_id]);
        }

        $show = $this->side($request);

        return Inertia::render('OrganizationShow', [
            'organization' => Present::organization($found),
            ...$board->organizationFacts($found),
            'feed' => fn (): array => $board->organizationFeed(
                $found, $show, route('organizations.show', $found->spectrum_id, absolute: false), $this->text($request, 'cursor'),
            ),
            'show' => $show,
        ])->withViewData('structuredData', StructuredData::breadcrumbs(
            [$found->name, route('organizations.show', $found->spectrum_id, absolute: false)],
        ));
    }
}
