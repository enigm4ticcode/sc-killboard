<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Requests\VerifyPilotRequest;
use App\Jobs\RefreshPlayerProfile;
use App\Models\Player;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Board;
use App\Services\Kills\Bans;
use App\Services\Kills\Pilots;
use App\Services\Rsi\CitizenPage;
use App\Services\Rsi\Pace;
use App\Services\Rsi\RsiUnreachable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Proves that a pilot belongs to an account: the person puts a code into the bio of their RSI profile, which
 * only the owner of that profile can do. It also settles whose pilot it is when two accounts claim one.
 */
class VerifyPilotController extends Controller
{
    private const PROFILE_URL = 'https://robertsspaceindustries.com/account/profile';

    public function show(Request $request): Response
    {
        $user = $request->user();

        if ($user->rsi_code === null) {
            $user->update(['rsi_code' => self::newCode()]);
        }

        return Inertia::render('VerifyPilot', [
            'pilot' => $this->pilotToVerify($request),
            'code' => "[sc-killboard:{$user->rsi_code}]",
            'profileUrl' => self::PROFILE_URL,
            'verified' => $user->players()->whereNotNull('verified_at')->orderBy('name_key')->pluck('name'),
        ]);
    }

    public function store(VerifyPilotRequest $request, CitizenPage $rsi, Pace $pace, Pilots $pilots, Board $board, Bans $bans, AuditLog $log): RedirectResponse
    {
        $user = $request->user();
        $name = $request->validated('pilot');
        $back = to_route('verify', ['pilot' => $name]);

        // Nobody asks RSI for a profile during a break. That is known, and no news for the log.
        if ($pace->pausedFor(Pace::PROFILES) > 0) {
            return $back->with('error', 'verify.unreachable');
        }

        // The look at the profile is one of the things asked of RSI in this minute, like those in the background.
        if (! $pace->countPerson()) {
            return $back->with('error', 'verify.busy');
        }

        try {
            $profile = $rsi->find($name);
        } catch (RsiUnreachable $exception) {
            report($exception);

            return $back->with('error', 'verify.unreachable');
        }

        if ($profile === null) {
            return $back->with('error', 'verify.not_found');
        }

        if (! $this->hasCode($user, $profile->bio)) {
            return $back->with('error', 'verify.code_missing');
        }

        // Only now: whoever has not shown the profile to be theirs hears about the code and nothing else.
        $known = $pilots->find($profile->name);

        if ($known !== null && $bans->holds($known, $user)) {
            return $back->with('error', 'verify.banned');
        }

        $bannedAccount = $known === null || $known->user_id === $user->id ? null : $bans->accountBehind($known);

        $player = DB::transaction(function () use ($user, $pilots, $profile): ?Player {
            // RSI can take seconds to answer, and a ban may have begun in between.
            if ($user->lockAndRefresh()->isBanned()) {
                return null;
            }

            $user->update(['rsi_code' => self::newCode()]);

            return $pilots->award($user, $profile->name);
        });

        if ($player === null) {
            return to_route('account')->with('error', 'banned');
        }

        // A pilot taken from another account loses the ships that account's app put their name on, and the owner
        // usually opens the pilot's page next. Told only now: a page read before everything is stored would be the
        // old one again. When the other account is banned, the pilot's kills are no longer hidden with it.
        $bannedAccount === null ? $board->refresh(pilots: [$player->id]) : $board->refreshKillsOf([$player->id]);
        $log->record(AuditAction::PilotVerified, $user->id, ['pilot' => $player->id]);

        if ($bannedAccount !== null) {
            $log->record(AuditAction::PilotFromBanned, $user->id, ['banned' => $bannedAccount]);
        }

        RefreshPlayerProfile::dispatch($player);

        return to_route('account')->with('status', 'verify.done');
    }

    /**
     * The pilot named in the link, else the first one of this account that is not verified yet.
     */
    private function pilotToVerify(Request $request): ?string
    {
        $name = $request->query('pilot');

        if (is_string($name) && preg_match(Player::NAME_PATTERN, $name) === 1) {
            return $name;
        }

        return $request->user()->players()->whereNull('verified_at')->oldest('id')->value('name');
    }

    private function hasCode(User $user, string $bio): bool
    {
        if ($user->rsi_code === null) {
            return false;
        }

        preg_match_all('/\[sc-killboard:\s*([A-Za-z0-9]+)\s*\]/i', $bio, $matches);

        foreach ($matches[1] as $code) {
            if (hash_equals($user->rsi_code, Str::upper($code))) {
                return true;
            }
        }

        return false;
    }

    private static function newCode(): string
    {
        return Str::upper(Str::random(10));
    }
}
