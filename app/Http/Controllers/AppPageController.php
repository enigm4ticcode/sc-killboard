<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Present;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page that explains the Windows app and, for somebody signed in, shows how far they have got.
 */
class AppPageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        return Inertia::render('AppPage', [
            'release' => Present::release(),
            'progress' => fn (): ?array => $this->progress($request->user()),
        ]);
    }

    /**
     * @return array{connected: bool, firstKillUrl: string|null}|null
     */
    private function progress(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        $killId = $user->killReports()->latest('id')->value('kill_id');

        return [
            'connected' => $user->tokens()->exists(),
            'firstKillUrl' => $killId === null ? null : route('kills.show', $killId, absolute: false),
        ];
    }
}
