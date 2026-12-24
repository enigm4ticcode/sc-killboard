<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\EndedChannel;
use App\Models\Player;
use App\Services\AccountRemoval;
use App\Services\Audit\AuditLog;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\Channels;
use App\Support\AdminText;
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
            // In words from the server: the texts of the pages, which every visitor's browser loads, say nothing of this.
            'protection' => $user->protection?->isCurrent() ? [
                'until' => $user->protection->ends_at->toJSON(),
                'text' => AdminText::say('protection.yours', ['delay' => AdminText::say('delay.'.$user->protection->delay->value)]),
            ] : null,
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
                    ->with(['guests.user:id,name', 'guests.user.players:id,user_id,name'])
                    ->oldest('id')
                    ->get()
                    ->map(fn (DiscordChannel $channel): array => [
                        ...$this->channel($channel),
                        'addedAt' => $channel->created_at->toJSON(),
                        'invitation' => $channel->invitation === null ? null : route('join', $channel->invitation),
                        // The messages in Discord name the pilot, so the pilots tell who sent one.
                        'guests' => $channel->guests->map(fn (ChannelGuest $guest): array => [
                            'id' => $guest->id, 'name' => $guest->user->name, 'pilots' => $guest->user->players->pluck('name')->sort()->values(),
                            'offered' => $guest->offered_at !== null,
                        ]),
                    ]),
                'joined' => $user->channelVisits()
                    ->with('channel.user:id,name')
                    ->oldest('id')
                    ->get()
                    ->map(fn (ChannelGuest $visit): array => [
                        ...$this->channel($visit->channel), 'owner' => $visit->channel->user->name, 'offered' => $visit->offered_at !== null,
                    ]),
                'ended' => $user->endedChannels()
                    ->with('owner:id,name')
                    ->oldest('id')
                    ->get()
                    ->map(fn (EndedChannel $ended): array => ['id' => $ended->id, 'name' => $ended->name, 'owner' => $ended->owner?->name]),
                'most' => Channels::MOST,
            ],
        ]);
    }

    /**
     * @return array{id: int, name: string|null, url: string|null, works: bool}
     */
    private function channel(DiscordChannel $channel): array
    {
        return ['id' => $channel->id, 'name' => $channel->name, 'url' => $channel->url(), 'works' => $channel->failure === null];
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
        $log->record(AuditAction::AccountDeleted, $user->id, actorId: $user->id);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home')->with('status', 'account.deleted');
    }
}
