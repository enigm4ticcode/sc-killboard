<?php

namespace App\Enums;

/**
 * Whether a kill counts in the rankings and totals. Every kill is listed, whatever its standing, with one exception:
 * AtControls, which is on the board nowhere.
 */
enum KillStanding: string
{
    /** The app of the killer and the app of the victim have not both sent it yet. */
    case Unconfirmed = 'unconfirmed';

    /** The killer's app and the victim's app both sent it, from two accounts, and nothing about it is doubtful. */
    case Counted = 'counted';

    /** Confirmed, but the killer destroyed more ships around that time than anybody plausibly does. */
    case TooMany = 'too_many';

    /** Confirmed, but the killer destroyed ships of this victim too often within a day. */
    case SameVictim = 'same_victim';

    /**
     * No kill: the app of the pilot the game credits says that this pilot had let go of the ship's controls only a
     * moment before, so they blew it up or crashed it themselves, like a ship credited to its own owner. It is kept
     * all the same, and not listed, counted or shown anywhere, because the apps of the owner and of bystanders report
     * the same explosion and know nothing of this. It has this standing for as long as the stored reports say so
     * (App\Services\Kills\KillMerger): when the report that said it is outweighed or removed, it is a kill again.
     */
    case AtControls = 'at_controls';
}
