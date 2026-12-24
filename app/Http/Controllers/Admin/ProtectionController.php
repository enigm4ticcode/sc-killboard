<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BanLength;
use App\Enums\HoldDelay;
use App\Models\User;
use App\Services\Kills\Protections;
use App\Support\AdminText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Streamers, whose kills and losses appear later. They ask for it and show who they are; a full admin switches it on.
 */
class ProtectionController extends AdminController
{
    /**
     * Protects an account, or changes the delay and the end for one that is.
     */
    public function store(Request $request, string $account, Protections $protections): RedirectResponse
    {
        $user = self::find($account);
        $delay = is_string($request->input('delay')) ? $request->enum('delay', HoldDelay::class) : null;
        $length = is_string($request->input('length')) ? $request->enum('length', BanLength::class) : null;

        if ($delay === null || $length === null || $length === BanLength::Forever) {
            return back()->with('problem', AdminText::say('problem.no_protection'));
        }

        $protections->put($user, $delay, $length);

        return back()->with('notice', AdminText::say('notice.protected', ['name' => $user->name]).' '.AdminText::say('notice.pages_follow'));
    }

    public function destroy(string $account, Protections $protections): RedirectResponse
    {
        $user = self::find($account);
        $protections->end($user);

        return back()->with('notice', AdminText::say('notice.unprotected', ['name' => $user->name]).' '.AdminText::say('notice.pages_follow'));
    }

    private static function find(string $account): User
    {
        // More digits than an id can have would be an error in the database instead of "not found".
        abort_if(preg_match('/^\d{1,18}$/D', $account) !== 1, 404);

        return User::query()->whereNull('closed_at')->findOrFail((int) $account);
    }
}
