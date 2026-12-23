<?php

namespace App\Http\Controllers;

use App\Enums\AgreedIn;
use App\Http\Requests\AgreementRequest;
use App\Services\SignIn;
use App\Services\Terms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Do you agree?" Two kinds of people get here: somebody new who comes from Discord, who has no account until they
 * agree, and somebody with an account who has not agreed to the terms that apply now (AsksForAgreement).
 */
class AgreementController extends Controller
{
    public function show(Request $request, SignIn $signIn): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user === null && $signIn->waiting($request) === null) {
            return to_route('sign-in');
        }

        if ($user !== null && Terms::areAgreedBy($user)) {
            return $signIn->onwards($user);
        }

        return Inertia::render('Agree', [
            'version' => Terms::version(),
            // What the page says first: to a new person, about terms that changed, or to an account from before there were any.
            'state' => match (true) {
                $user === null => 'new',
                $user->terms_version !== null => 'changed',
                default => 'asked',
            },
            'hasGuests' => $user !== null && $user->discordChannels()->has('guests')->exists(),
        ]);
    }

    public function store(AgreementRequest $request, SignIn $signIn): RedirectResponse
    {
        // The terms changed while the page was open: what they agreed to is not what applies.
        if ($request->validated('version') !== Terms::version()) {
            return to_route('agree');
        }

        $user = $request->user();

        if ($user === null) {
            $profile = $signIn->waiting($request);

            if ($profile === null) {
                return to_route('sign-in')->with('error', 'session_expired');
            }

            $user = $signIn->enter($request, $profile);
        }

        Terms::agree($user, AgreedIn::Site);

        return $signIn->onwards($user);
    }

    /**
     * They do not agree. Somebody new leaves nothing behind. An account stays as it is, and can be deleted on the same
     * page instead.
     */
    public function destroy(Request $request, SignIn $signIn): RedirectResponse
    {
        $signIn->leave($request);

        return to_route('home')->with('status', 'agree.declined');
    }
}
