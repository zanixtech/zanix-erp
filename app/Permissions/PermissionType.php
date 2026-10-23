<?php

namespace App\Permissions;

use App\Models\DocType;

/** What a role may do with one doc type (spec §4.11, §4.12). */
enum PermissionType: string
{
    case Read = 'read';
    case Create = 'create';
    case Write = 'write';
    case Delete = 'delete';
    case Submit = 'submit';
    case Cancel = 'cancel';
    case Backdate = 'backdate';

    public function column(): string
    {
        return 'can_'.$this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Read => __('See'),
            self::Create => __('Create'),
            self::Write => __('Change'),
            self::Delete => __('Delete'),
            self::Submit => __('Submit'),
            self::Cancel => __('Cancel'),
            self::Backdate => __('Use past dates'),
        };
    }

    /** Only the permissions that mean something for this doc type. */
    public static function for(DocType $docType): array
    {
        return array_values(array_filter(self::cases(), fn (self $p) => match ($p) {
            self::Submit, self::Cancel => $docType->is_submittable,
            self::Backdate => $docType->date_field !== null,
            default => true,
        }));
    }
}
