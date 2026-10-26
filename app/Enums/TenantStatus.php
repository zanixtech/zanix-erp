<?php

namespace App\Enums;

enum TenantStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case ReadOnly = 'read_only';   // trial ended or renewal unpaid (spec §8.1, §8.3)
    case Suspended = 'suspended';  // locked by Zanix staff, reversible (spec §8.2)
    case Cancelled = 'cancelled';  // data kept 30 days, then deleted (spec §8.3)
}
