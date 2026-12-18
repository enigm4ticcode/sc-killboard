<?php

namespace App\Enums;

/**
 * Whether a kill counts in the rankings and totals. Every kill is listed, whatever its standing.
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
}
