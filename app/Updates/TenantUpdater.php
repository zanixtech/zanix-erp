<?php

namespace App\Updates;

use App\Billing\Backups;
use App\Models\OwnerUser;
use App\Models\Release;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Notices\Notice;
use App\Support\ErrorReference;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Moves one tenant to a release (spec §4.8). Runs in the code of the release
 * being moved to: a full backup first, the tenant paused, its migrations and
 * metadata, then a health check. Anything failing restores the backup and
 * leaves the tenant on its old release. Other tenants are not touched.
 */
class TenantUpdater
{
    /** Not paused, nothing to move to. */
    private const DONE = ['updating_since' => null, 'update_target' => null, 'update_by' => null, 'update_step' => null, 'update_step_at' => null];

    public function __construct(private readonly Backups $backups, private readonly Releases $releases, private readonly HealthCheck $health) {}

    public function update(Tenant $tenant, Release $release, ?string $by = null): bool
    {
        $lock = Cache::lock('zanix-update-'.$tenant->id, 3600);
        if (! $lock->get()) {
            throw new RuntimeException(__(':customer is already being updated.', ['customer' => $tenant->name]));
        }

        $from = $tenant->app_version;
        $tenant->update(['updating_since' => now()->toIso8601String(), 'update_target' => $release->version, 'update_step' => UpdateProgress::BACKUP, 'update_step_at' => now()->toIso8601String()]);

        try {
            try {
                $backup = $this->backups->make($tenant, 'update', $by ? $by.' → '.$release->version : $release->version);
            } catch (Throwable $e) {
                $this->failed($tenant, $release, $e, restored: false);

                return false;
            }

            try {
                $this->migrate($tenant);
                $tenant->update(['app_version' => $release->version, 'app_version_at' => now()->toIso8601String()]);
                $this->releases->writeMap();
                UpdateProgress::at($tenant, UpdateProgress::CHECK);
                $this->health->check($tenant);
            } catch (Throwable $e) {
                try {
                    UpdateProgress::at($tenant, UpdateProgress::RESTORING);
                    $this->backups->restore($tenant, $backup);
                } catch (Throwable $restore) {
                    report($restore); // the tenant stays paused (without a target, so it isn't retried): the team restores it by hand
                    $this->failed($tenant, $release, $e, restored: false, from: $from);
                    $tenant->update(['app_version' => $from]);
                    $this->releases->writeMap();

                    return false;
                }
                $tenant->update(['app_version' => $from]);
                $this->releases->writeMap();
                $this->failed($tenant, $release, $e, restored: true);

                return false;
            }

            $tenant->update(self::DONE);
            $this->tell($tenant, Notice::success(__('Zanix was updated to :version.', ['version' => $release->version]))
                ->body(__('See what is new in the release notes.')));

            return true;
        } finally {
            $lock->release();
        }
    }

    private function migrate(Tenant $tenant): void
    {
        foreach ([['tenants:migrate', ['--tenants' => [$tenant->id], '--force' => true], UpdateProgress::DATA], ['zanix:metadata:sync', ['--tenant' => [$tenant->id]], UpdateProgress::SETUP],
            ['zanix:accounting:setup', ['--tenant' => [$tenant->id]], null]] as [$command, $options, $step]) {
            $step && UpdateProgress::at($tenant, $step);
            if (Artisan::call($command, $options) !== 0) {
                throw new RuntimeException($command.' failed: '.trim(Artisan::output()));
            }
        }
        $tenant->run(fn () => Setting::put(Setting::APP_VERSION, config('zanix.version')));
    }

    /** $restored false with $from: the restore failed too, so the tenant stays paused for the team. */
    private function failed(Tenant $tenant, Release $release, Throwable $e, bool $restored, ?string $from = null): void
    {
        $reference = ErrorReference::current();
        Log::error('Tenant update failed', ['reference' => $reference, 'tenant' => $tenant->id, 'release' => $release->version, 'restored' => $restored, 'exception' => $e]);
        $stuck = ! $restored && $from !== null;
        $tenant->update($stuck ? ['update_target' => null, 'update_by' => null] : self::DONE);

        $this->tell($tenant, Notice::danger(__('The update to :version did not finish.', ['version' => $release->version]))->persistent()
            ->body($stuck ? __('Zanix\'s team has been told and is restoring your data now. Reference: :ref.', ['ref' => $reference])
                : __('Nothing was changed: Zanix is working as before. The team has been told and will fix it before you try again. Reference: :ref.', ['ref' => $reference])));

        try {
            $note = Notice::danger(__('Update of :customer to :version failed', ['customer' => $tenant->name, 'version' => $release->version]))->persistent()
                ->body(($stuck ? __('Restoring the backup failed too: the customer is paused. Restore it by hand.') : __('The backup was restored; the customer is on the old release.')).' '.$reference.': '.mb_strimwidth($e->getMessage(), 0, 300, '…'));
            OwnerUser::query()->where('is_active', true)->get()->each(fn (OwnerUser $owner) => $note->sendToDatabase($owner));
        } catch (Throwable $notify) {
            report($notify);
        }
    }

    private function tell(Tenant $tenant, Notice $note): void
    {
        try {
            $tenant->run(fn () => User::query()->where(['is_admin' => true, 'is_active' => true])->get()->each(fn (User $user) => $note->sendToDatabase($user)));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
