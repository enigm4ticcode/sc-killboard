<?php

namespace App\Enums;

/**
 * What the pilot whose app sent a report had to do with the destroyed ship.
 */
enum ReporterRole: string
{
    case Killer = 'killer';
    case Victim = 'victim';
    case Witness = 'witness';
}
