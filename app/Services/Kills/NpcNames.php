<?php

namespace App\Services\Kills;

/**
 * Tells the game's own characters and guns from players by their names. The board is player versus player
 * only, so a kill credited to one of these is not recorded.
 */
final class NpcNames
{
    private const PATTERNS = [
        '/^(none|unknown)$/i',
        '/^(PU|AI|NPC)_/',
        '/^AIModule/',
        '/_NPC_/',
        '/-Human-/',
        '/^Citizen-\d+$/i',
        // Spawned things carry their entity number: "Some_Thing_1234567".
        '/_\d{6,}$/',
        '/Turret/i',
        '/PDC/',
        '/^(NineTails|XenoThreat|Crusader|ArcCorp|Hurston)_/i',
    ];

    public static function matches(string $name): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }
}
