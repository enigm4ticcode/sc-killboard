<?php

namespace App\Enums;

/**
 * Where somebody agreed to the terms of use.
 */
enum AgreedIn: string
{
    case Site = 'site';
    case App = 'app';
}
