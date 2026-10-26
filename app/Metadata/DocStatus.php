<?php

namespace App\Metadata;

/** Lifecycle of a submittable document (spec §4.12), ERPNext's docstatus. */
enum DocStatus: int
{
    case Draft = 0;
    case Submitted = 1;
    case Cancelled = 2;

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Submitted => __('Submitted'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Submitted => 'success',
            self::Cancelled => 'danger',
        };
    }
}
