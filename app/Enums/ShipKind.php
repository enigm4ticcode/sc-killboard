<?php

namespace App\Enums;

enum ShipKind: string
{
    case Ship = 'ship';
    case Gravlev = 'gravlev';
    case Ground = 'ground';
    case Suit = 'suit';
}
