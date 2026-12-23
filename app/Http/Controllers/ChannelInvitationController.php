<?php

namespace App\Http\Controllers;

use App\Models\DiscordChannel;
use App\Models\User;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\ChoiceOutcome;
use App\Services\Discord\Invitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where the link leads that a player sent to others: they can have their own new kills posted in the same channel in
 * Discord. Anybody with the link can read the page, joining takes an account.
 */
class ChannelInvitationController extends Controller
{
    public function __construct(private readonly Invitations $invitations) {}

    public function show(Request $request, string $code): Response
    {
        $channel = $this->invitations->find($code);

        return Inertia::render('JoinChannel', [
            'invitation' => $channel === null ? null : [
                'url' => route('join', $code, absolute: false),
                'channel' => $channel->name,
                'owner' => $channel->user->name,
            ],
            'state' => $this->state($request->user(), $channel),
            'hasApp' => $request->user()?->tokens()->exists() ?? false,
            'signInWorks' => ChannelPicker::isSetUp(),
        ])->toResponse($request)->setStatusCode($channel === null ? 404 : 200);
    }

    /**
     * Signs somebody in and brings them back, with one press of a button.
     */
    public function signIn(Request $request, string $code): RedirectResponse
    {
        if ($request->user() !== null) {
            return to_route('join', $code);
        }

        $request->session()->put('url.intended', route('join', $code));

        return to_route('sign-in.discord');
    }

    public function store(Request $request, string $code): RedirectResponse
    {
        $channel = $this->invitations->find($code);

        // The page says what is in the way, for each of the reasons there can be.
        if ($channel === null || $this->state($request->user(), $channel) !== 'open'
            || $this->invitations->join($request->user(), $channel) !== ChoiceOutcome::Joined) {
            return to_route('join', $code);
        }

        // Without the app no kill would ever come: then its page is the next step.
        return $request->user()->tokens()->exists()
            ? to_route('account')->with('status', 'discord.joined')
            : to_route('app')->with('status', 'discord.joined_no_app');
    }

    /**
     * @return 'gone'|'own'|'open'|'already'|'too_many'|'full'
     */
    private function state(?User $user, ?DiscordChannel $channel): string
    {
        return match (true) {
            $channel === null => 'gone',
            $user === null => 'open',
            $channel->user_id === $user->id => 'own',
            default => $this->invitations->obstacle($user, $channel)->value ?? 'open',
        };
    }
}
