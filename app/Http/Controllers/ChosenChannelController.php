<?php

namespace App\Http\Controllers;

use App\Enums\AdminRole;
use App\Enums\ChannelPurpose;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\ChoiceOutcome;
use App\Services\Discord\ChosenChannel;
use App\Support\AdminText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Discord sends somebody back who was to choose a channel: a player for their kills, or an admin for the log.
 */
class ChosenChannelController extends Controller
{
    public function __construct(private readonly ChannelPicker $picker, private readonly ChosenChannel $chosen) {}

    public function __invoke(Request $request): RedirectResponse
    {
        return $this->picker->take($request) === ChannelPurpose::Log ? $this->forTheLog($request) : $this->forKills($request);
    }

    private function forKills(Request $request): RedirectResponse
    {
        $outcome = $this->chosen->connect($request, $request->user(), ChannelPurpose::Kills);

        return to_route('account')->with($outcome->isTrouble() ? 'error' : 'status', "discord.{$outcome->value}");
    }

    private function forTheLog(Request $request): RedirectResponse
    {
        abort_unless($request->user()->admin_role === AdminRole::Full, 404);

        return match ($this->chosen->connect($request, null, ChannelPurpose::Log)) {
            ChoiceOutcome::Added => to_route('admin.discord')->with('notice', AdminText::say('discord.log_saved')),
            ChoiceOutcome::Cancelled => to_route('admin.discord')->with('notice', AdminText::say('discord.cancelled')),
            default => to_route('admin.discord')->with('problem', AdminText::say('discord.failed')),
        };
    }
}
