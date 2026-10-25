<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * A deployed release (spec §4.8, §8.5), in the landlord database. Tenants run
 * the release whose version is in their app_version; they see a newer one
 * once it is published.
 *
 * @property int $id
 * @property string $version
 * @property ?string $directory the folder under releases/ that holds its code
 * @property ?string $notes Markdown
 * @property bool $is_mandatory
 * @property ?Carbon $deadline_at
 * @property ?Carbon $published_at
 */
#[Fillable(['version', 'directory', 'github_url', 'notes', 'is_mandatory', 'deadline_at', 'published_at', 'published_by'])]
class Release extends Model
{
    use CentralConnection;

    protected function casts(): array
    {
        return ['is_mandatory' => 'boolean', 'deadline_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }

    public static function forVersion(?string $version): ?self
    {
        return $version ? static::query()->where('version', $version)->first() : null;
    }

    public function tenantCount(): int
    {
        return Tenant::query()->where('app_version', $this->version)->count();
    }
}
