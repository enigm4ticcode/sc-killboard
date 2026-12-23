<?php

namespace App\Console\Commands;

use App\Models\Player;
use App\Services\Kills\Bans;
use App\Services\Kills\Moderation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * For a pilot or a game number that the wrong account has and its owner cannot get back on the "verify" page.
 */
#[Signature('pilots:release {name : The name in the game}')]
#[Description('Take a pilot and their game number away from the account that has them')]
class ReleasePilot extends Command
{
    public function handle(Moderation $moderation, Bans $bans): int
    {
        $player = Player::findByName($this->argument('name'));

        if ($player === null) {
            $this->components->error('There is no pilot with this name.');

            return self::FAILURE;
        }

        $banned = $bans->accountBehind($player);
        $moderation->release($player);
        $this->components->info("{$player->name} belongs to nobody now. The next app that reports as this pilot gets them.");

        if ($banned !== null) {
            $this->components->warn("The ban of account {$banned} hides none of this pilot's kills any more. If the account had made some up, delete them on its page: /admin/accounts/{$banned}");
        }

        return self::SUCCESS;
    }
}
