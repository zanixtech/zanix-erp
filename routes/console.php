<?php

use App\Updates\Releases;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('zanix:accounting:remind-closing')->dailyAt('08:00');
Schedule::command('zanix:auto-repeat')->dailyAt('06:00');
Schedule::command('zanix:accounting:remind-cheques')->dailyAt('08:00');
Schedule::command('zanix:assets:depreciate')->dailyAt('02:00');
Schedule::command('zanix:selling:remind-instalments')->dailyAt('09:00');
Schedule::command('zanix:crm:remind-follow-ups')->dailyAt('08:30');
// Central tasks run in the current release only; older releases still used by tenants run their tenants' tasks (spec §4.8).
$current = fn () => app(Releases::class)->isCurrent();
Schedule::command('zanix:billing:daily')->dailyAt('01:30')->when($current);
Schedule::command('zanix:updates:apply-mandatory')->hourly()->when($current)->withoutOverlapping();
Schedule::command('zanix:updates:run-requested')->everyMinute()->when(fn () => app(Releases::class)->enabled() && app(Releases::class)->isCurrent())->withoutOverlapping()->runInBackground();
Schedule::command('zanix:release:run-older')->everyMinute()->when(fn () => app(Releases::class)->enabled() && app(Releases::class)->isCurrent());
