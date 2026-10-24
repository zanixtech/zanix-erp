<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** A language of the product (spec §4.3). Adding one needs no code. */
#[Fillable(['code', 'name', 'native_name', 'direction', 'is_enabled', 'sort'])]
class Language extends Model
{
    use CentralConnection;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $casts = ['is_enabled' => 'boolean', 'sort' => 'integer'];

    /** @var array<string, Collection<int, Language>> */
    private static array $memo = [];

    /** @return Collection<int, Language> enabled languages, in order (memoized per request) */
    public static function enabled(): Collection
    {
        return self::$memo['enabled'] ??= static::query()->where('is_enabled', true)->orderBy('sort')->orderBy('name')->get();
    }

    public static function isEnabled(?string $code): bool
    {
        return $code !== null && static::enabled()->contains('code', $code);
    }

    public static function directionOf(string $code): string
    {
        try {
            return static::enabled()->firstWhere('code', $code)?->direction ?? 'ltr';
        } catch (\Throwable) {
            return 'ltr'; // before migrations ran
        }
    }

    public static function isRtl(?string $code = null): bool
    {
        return static::directionOf($code ?? app()->getLocale()) === 'rtl';
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::flush());
        static::deleted(fn () => static::flush());
    }

    public static function flush(): void
    {
        self::$memo = [];
    }
}
