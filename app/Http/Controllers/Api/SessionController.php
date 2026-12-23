<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Services\Audit\AuditLog;
use App\Services\Kills\AppVersion;
use App\Services\Terms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SessionController extends Controller
{
    /**
     * What the app shows about the account it is connected to.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $pilots = $user->players()->orderBy('name_key')->get();

        return response()->json([
            'account' => ['name' => $user->name],
            'pilots' => $pilots->map(fn (Player $player): array => [
                'name' => $player->name,
                'verified' => $player->verified_at !== null,
            ]),
            'minimum_version' => AppVersion::minimum(),
            'latest' => AppVersion::latest(),
            // The button "My kills on the website". The account page lists the pilots of somebody with several.
            'kills_url' => $pilots->count() === 1 ? route('players.show', $pilots->first()->name) : route('account'),
            // So that the app can say it at once, and not only with the next kill.
            'ban' => $user->isBanned() ? ['until' => $user->banned_until?->toJSON(), 'url' => route('account')] : null,
            'log_only' => (bool) config('killboard.app.log_only'),
            // The app says here that its owner has agreed (AgreementController), or asks them once more.
            'terms' => ['version' => Terms::version(), 'agreed' => Terms::areAgreedBy($user)],
        ]);
    }

    public function destroy(Request $request, AuditLog $log): Response
    {
        $request->user()->currentAccessToken()->delete();
        $log->record(AuditAction::AppDisconnected, $request->user()->id);

        return response()->noContent();
    }
}
