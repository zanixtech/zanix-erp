<?php

namespace App\Metadata;

/** Where a field default comes from. The user's own default wins (spec §4.2). */
enum DefaultScope: string
{
    case User = 'user';
    case Role = 'role';
    case Company = 'company';

    /** @return list<self> highest priority first */
    public static function precedence(): array
    {
        return [self::User, self::Role, self::Company];
    }
}
