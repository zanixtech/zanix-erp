<?php

namespace App\Billing;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Full backups of a customer's database (spec §8.2: the final backup taken on
 * delete; §8.3: kept 90 days). pg_dump in PostgreSQL's own format, which
 * pg_restore brings back.
 */
class Backups
{
    public const KEEP_DAYS = 90;

    public function make(Tenant $tenant, string $reason, ?string $by = null): object
    {
        $config = config('database.connections.'.config('tenancy.database.central_connection'));
        $database = $tenant->database()->getName();
        $path = 'backups/'.$tenant->id.'-'.now()->format('Ymd-His').'.dump';
        $disk = Storage::disk('local');
        $disk->makeDirectory('backups');

        $process = new Process([config('zanix.pg_dump', 'pg_dump'), '--format=custom', '--no-owner', '--no-privileges',
            '--host='.$config['host'], '--port='.$config['port'], '--username='.$config['username'], '--file='.$disk->path($path), $database],
            null, ['PGPASSWORD' => (string) $config['password']], null, 600);
        $process->run();
        if (! $process->isSuccessful() || ! $disk->exists($path)) {
            throw new RuntimeException('Backup of '.$tenant->id.' failed: '.trim($process->getErrorOutput()));
        }

        $id = DB::connection(config('tenancy.database.central_connection'))->table('tenant_backups')->insertGetId([
            'tenant_id' => $tenant->id, 'tenant_name' => $tenant->name, 'subdomain' => $tenant->subdomain(), 'path' => $path, 'size' => $disk->size($path),
            'reason' => $reason, 'delete_after' => now()->addDays(self::KEEP_DAYS)->toDateString(), 'made_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::connection(config('tenancy.database.central_connection'))->table('tenant_backups')->find($id);
    }

    /** Backups past their 90 days are removed, file and record. */
    public function purge(): int
    {
        $central = DB::connection(config('tenancy.database.central_connection'));
        $old = $central->table('tenant_backups')->whereNotNull('delete_after')->where('delete_after', '<', now()->toDateString())->get();
        foreach ($old as $backup) {
            Storage::disk('local')->delete($backup->path);
            $central->table('tenant_backups')->where('id', $backup->id)->delete();
        }

        return $old->count();
    }
}
