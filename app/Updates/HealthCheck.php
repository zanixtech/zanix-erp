<?php

namespace App\Updates;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** After an update (spec §4.8): the tenant's database answers with the new schema, and its sign-in page loads. */
class HealthCheck
{
    /** Lets the check's own request past the tenant's "being updated" pause. */
    public const HEADER = 'X-Zanix-Health';

    /** The sign-in page itself, not /login: that only redirects here, and a redirect is not an answer. */
    public const SIGN_IN = 'next/login';

    public static function signature(Tenant $tenant): string
    {
        return hash_hmac('sha256', $tenant->id.'|health', (string) config('app.key'));
    }

    public function check(Tenant $tenant): void
    {
        $tenant->run(function () {
            DB::select('select 1');
            if (! User::query()->where('is_admin', true)->exists()) {
                throw new RuntimeException('The tenant has no administrator after the update.');
            }
            DB::table('doc_types')->count();
        });

        if (config('zanix.update_http_check') && app(Releases::class)->enabled()) {
            $response = Http::timeout(30)->withoutRedirecting()->withHeaders([self::HEADER => self::signature($tenant)])->get($tenant->url(self::SIGN_IN));
            if (! $response->successful()) {
                throw new RuntimeException('The sign-in page answered '.$response->status().' after the update.');
            }
        }
    }
}
