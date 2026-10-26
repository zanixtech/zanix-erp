<?php

namespace App\Console\Commands;

use App\Models\Release;
use App\Updates\Releases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:release:register {--notes-file= : Markdown release notes (from the GitHub release)} {--url= : The GitHub release page}')]
#[Description('Record this code\'s version and folder as a release, unpublished (spec §4.8, §8.5). Run by the deploy.')]
class RegisterRelease extends Command
{
    public function handle(Releases $releases): int
    {
        $release = Release::query()->firstOrNew(['version' => config('zanix.version')]);
        $notes = ($file = $this->option('notes-file')) && is_file($file) ? trim((string) file_get_contents($file)) : null;
        $release->fill(array_filter([
            'directory' => $releases->enabled() ? $releases->ownDirectory() : null,
            'github_url' => $this->option('url'),
            'notes' => $release->notes ?: $notes, // the team's edits win over a redeploy
        ], fn ($v) => $v !== null && $v !== ''))->save();

        $this->components->info("Release {$release->version} registered".($release->published_at ? ' (already published)' : ' (not published yet)').'.');

        return self::SUCCESS;
    }
}
