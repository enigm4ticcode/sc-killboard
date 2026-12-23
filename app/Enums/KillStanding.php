<?php

namespace App\Enums;

/**
 * Which leaderboard a kill is on, if any. Every kill is listed and is in the totals, whatever its standing, with one
 * exception: AtControls, which is on the board nowhere. Whether a ban hides a kill is no matter of its standing
 * (App\Models\Kill::notHidden()).
 */
enum KillStanding: string
{
    /**
     * The app of the killer and the app of the victim have not both sent it yet. It is on the leaderboard of
     * unconfirmed kills, unless Kill::$suspicion says that it is one too many.
     */
    case Unconfirmed = 'unconfirmed';

    /** The killer's app and the victim's app both sent it, from two accounts, and nothing about it is doubtful. */
    case Counted = 'counted';

    /** Confirmed, but the killer destroyed more ships around that time than anybody plausibly does. */
    case TooMany = 'too_many';

    /** Confirmed, but the killer destroyed ships of this victim too often. */
    case SameVictim = 'same_victim';

    /**
     * No kill: the app of the pilot the game credits says that this pilot had let go of the ship's controls only a
     * moment before, so they blew it up or crashed it themselves, like a ship credited to its own owner. It is kept
     * all the same, and not listed, counted or shown anywhere, because the apps of the owner and of bystanders report
     * the same explosion and know nothing of this. It has this standing for as long as the stored reports say so
     * (App\Services\Kills\KillMerger): when the report that said it is outweighed or removed, it is a kill again.
     */
    case AtControls = 'at_controls';

    /**
     * Whether the killer's app and the victim's app have both sent a kill with this standing.
     */
    public function isConfirmed(): bool
    {
        return match ($this) {
            self::Counted, self::TooMany, self::SameVictim => true,
            self::Unconfirmed, self::AtControls => false,
        };
    }
}
