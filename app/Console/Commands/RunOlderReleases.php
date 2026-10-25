<?php

namespace App\Console\Commands;

use App\Updates\Releases;
use App\Updates\UpdateLauncher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

#[Signature('zanix:release:run-older')]
#[Description('Every minute: each older release still used by tenants runs its own scheduled tasks and queued jobs (spec §4.8)')]
class RunOlderReleases extends Command
{
    public function handle(Releases $releases): int
    {
        foreach (array_diff($releases->inUse(), [$releases->ownDirectory()]) as $directory) {
            if (! $releases->exists($directory)) {
                continue;
            }
            $artisan = escapeshellarg($releases->root().'/releases/'.$directory.'/artisan');
            $php = escapeshellarg(UpdateLauncher::php());
            Process::fromShellCommandline("nohup {$php} {$artisan} schedule:run > /dev/null 2>&1 &")->run();
            Process::fromShellCommandline("nohup {$php} {$artisan} queue:work --queue=".escapeshellarg(Releases::queue($directory)).' --stop-when-empty --max-time=55 > /dev/null 2>&1 &')->run();
        }

        return self::SUCCESS;
    }
}
