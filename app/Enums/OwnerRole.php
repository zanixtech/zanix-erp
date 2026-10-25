<?php

namespace App\Enums;

/**
 * Owner portal roles (spec §8.7): the owner does everything; support looks
 * after customers but never sees money; finance handles plans, payments and
 * revenue but doesn't suspend or delete customers.
 */
enum OwnerRole: string
{
    case Owner = 'owner';
    case Support = 'support';
    case Finance = 'finance';

    public function label(): string
    {
        return __(ucfirst($this->value));
    }

    /** Revenue, prices and payments. */
    public function seesMoney(): bool
    {
        return $this !== self::Support;
    }

    /** Create, suspend, resume, extend trials, change plans, cancel. */
    public function managesCustomers(): bool
    {
        return $this !== self::Finance;
    }

    /** Deleting customers, their backups, and the portal's own users. */
    public function isOwner(): bool
    {
        return $this === self::Owner;
    }

    public static function current(): ?self
    {
        return auth('owner')->user()?->role;
    }
}
