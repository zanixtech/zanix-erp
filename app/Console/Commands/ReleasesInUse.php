<?php

namespace App\Console\Commands;

use App\Updates\Releases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:release:in-use')]
#[Description('Print the release folders some tenant still runs, one per line (the deploy keeps them)')]
class ReleasesInUse extends Command
{
    public function handle(Releases $releases): int
    {
        foreach ($releases->inUse() as $directory) {
            $this->line($directory);
        }

        return self::SUCCESS;
    }
}
