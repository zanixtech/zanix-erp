<?php

namespace App\Enums;

/** Owner portal roles (spec §8.7). */
enum OwnerRole: string
{
    case Owner = 'owner';
    case Support = 'support';
    case Finance = 'finance';
}
