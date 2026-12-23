<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\DiscordChannel;
use App\Models\Player;
use App\Services\AccountRemoval;
use App\Services\Audit\AuditLog;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\Channels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
            'discord' => [
                'isSetUp' => ChannelPicker::isSetUp(),
                'channels' => $user->discordChannels()
                    ->oldest('id')
                    ->get()
                    ->map(fn (DiscordChannel $channel): array => [
                        'id' => $channel->id,
                        'url' => $channel->url(),
                        'addedAt' => $channel->created_at->toJSON(),
                        'works' => $channel->failure === null,
                    ]),
                'most' => Channels::MOST,
            ],
        ]);
    }

    public function disconnectApp(Request $request, string $token, AuditLog $log): RedirectResponse
    {
        // One that is gone already, disconnected in another tab or by the app itself, is what the visitor wanted. A
        // number that is too long for one becomes the largest there is, which none has.
        if ($request->user()->tokens()->whereKey((int) $token)->delete() > 0) {
            $log->record(AuditAction::AppDisconnected, $request->user()->id);
        }

        return to_route('account')->with('status', 'app.disconnected');
    }

    /**
     * Deletes the account (AccountRemoval says what stays).
     */
    public function destroy(Request $request, AccountRemoval $removal, AuditLog $log): RedirectResponse
    {
        $user = $request->user();

        // First, because signing out saves the user, which would bring a deleted account back.
        Auth::logout();
        $removal->remove($user);
        $log->record(AuditAction::AccountDeleted, $user->id);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home')->with('status', 'account.deleted');
    }
}
