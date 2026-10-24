<?php

namespace App\Console\Commands;

use App\I18n\TranslationScanner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:translations:scan')]
#[Description('Collect every English UI string for the translation editor (run on deploy)')]
class ScanTranslations extends Command
{
    public function handle(TranslationScanner $scanner): int
    {
        $result = $scanner->scan();

        $this->components->info("{$result['keys']} strings ({$result['new']} new); {$result['imported']} translations shipped with Laravel/Filament imported.");

        return self::SUCCESS;
    }
}
