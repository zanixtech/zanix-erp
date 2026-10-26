<?php

namespace App\Jobs;

use App\Exports\DataExport;
use App\Filament\App\Pages\DataExportPage;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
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
            $user && Notification::make()->success()->title(__('Your data export is ready'))
                ->body(__('One ZIP with all your records and files. It can be downloaded for :days days.', ['days' => DataExport::KEEP_DAYS]))
                ->actions([Action::make('download')->label(__('Download'))->button()->url(DataExportPage::downloadUrl(basename($file)))])
                ->sendToDatabase($user);
        });
    }
}
