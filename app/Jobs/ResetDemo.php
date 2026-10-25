<?php

namespace App\Jobs;

use App\Demo\DemoReset;
use App\Models\OwnerUser;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Resets the shared demo in the background and tells whoever asked. */
class ResetDemo implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public int $ownerId) {}

    public function handle(): void
    {
        $owner = OwnerUser::query()->find($this->ownerId);
        try {
            $tenant = app(DemoReset::class)->run();
            Cache::forever('zanix.demo.reset_at', now()->toIso8601String());
            $owner && Notification::make()->success()->title(__('The demo was reset'))->body($tenant->url('demo'))->sendToDatabase($owner);
        } catch (Throwable $e) {
            report($e);
            $owner && Notification::make()->danger()->title(__('The demo couldn\'t be reset'))->body($e->getMessage())->sendToDatabase($owner);
        } finally {
            Cache::forget('zanix.demo.resetting');
        }
    }
}
