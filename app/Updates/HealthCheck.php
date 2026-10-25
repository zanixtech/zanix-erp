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
            $response = Http::timeout(30)->withoutRedirecting()->get($tenant->url('login'));
            if (! $response->successful()) {
                throw new RuntimeException('The sign-in page answered '.$response->status().' after the update.');
            }
        }
    }
}
