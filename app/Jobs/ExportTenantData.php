<?php

namespace App\Jobs;

use App\Exports\DataExport;
use App\Models\Tenant;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Prepares a customer's full data export in the background and tells the person who asked when it's ready. */
class ExportTenantData implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public function __construct(public string $tenantId, public int $userId) {}

    public function handle(): void
    {
        Tenant::query()->findOrFail($this->tenantId)->run(function () {
            $file = app(DataExport::class)->make();
            $user = User::query()->find($this->userId);
            $user && Notice::success(__('Your data export is ready'))
                ->body(__('One ZIP with all your records and files. It can be downloaded for :days days.', ['days' => DataExport::KEEP_DAYS]))
                ->link(__('Download'), route('zanix.export.download', ['subdomain' => tenant()->subdomain(), 'file' => basename($file)]))
                ->sendToDatabase($user);
        });
    }
}
