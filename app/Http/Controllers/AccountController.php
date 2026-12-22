<?php

namespace App\Http\Controllers;

use App\Models\AppLink;
use App\Models\Player;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

class AccountController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Account', [
            'pilots' => $user->players()
                ->withCount(['kills' => fn ($query) => $query->onTheBoard()->live(), 'kills as confirmed_count' => fn ($query) => $query->counted()])
                ->orderBy('name_key')
                ->get()
                ->map(fn (Player $player): array => [
                    'name' => $player->name,
                    'url' => route('players.show', $player->name, absolute: false),
                    'verified' => $player->verified_at !== null,
                    'kills' => ['total' => $player->kills_count, 'confirmed' => $player->confirmed_count],
                ]),
            'apps' => $user->tokens()
                ->latest('id')
                ->get()
                ->map(fn (PersonalAccessToken $token): array => [
                    'id' => $token->id,
                    'name' => $token->name,
                    'connectedAt' => $token->created_at->toJSON(),
                    'lastUsedAt' => $token->last_used_at?->toJSON(),
                ]),
        ]);
    }

    public function disconnectApp(Request $request, int $token): RedirectResponse
    {
        // One that is gone already, disconnected in another tab or by the app itself, is what the visitor wanted.
        $request->user()->tokens()->whereKey($token)->delete();

        return to_route('account')->with('status', 'app.disconnected');
    }

    /**
     * Deletes the account. The kills stay: they are part of other people's history. Its reports only keep a random
     * number in common, so that false ones can still be removed together.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        // First, because signing out saves the user, which would bring a deleted account back.
        Auth::logout();

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->players()->update(['user_id' => null, 'verified_at' => null]);
            $user->killReports()->update(['user_id' => null, 'former_account' => (string) Str::uuid()]);
            AppLink::query()->whereBelongsTo($user)->delete();
            DB::table(config('session.table'))->where('user_id', $user->id)->delete();
            $user->delete();
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home')->with('status', 'account.deleted');
    }
}
