<?php

namespace App\Console\Commands;

use App\Models\Player;
use App\Services\Kills\Moderation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;

/**
 * For people who ask to be taken off the board, as the page "Legal and privacy" promises.
 */
#[Signature('pilots:remove {name : The name in the game} {--force : Do not ask}')]
#[Description('Take the name of a pilot off the board for good')]
class RemovePilot extends Command
{
    public function handle(Moderation $moderation): int
    {
        $player = Player::findByName($this->argument('name'));

        if ($player === null) {
            $this->components->error('There is no pilot with this name.');

            return self::FAILURE;
        }

        $name = $player->name;

        if (! $this->option('force') && ! confirm("Take {$name} off the board? The name is not kept, so this cannot be undone.", default: false)) {
            return self::FAILURE;
        }

        $moderation->anonymize($player);
        $this->components->info("{$name} is off the board. Rankings follow within ten minutes.");

        return self::SUCCESS;
    }
}
