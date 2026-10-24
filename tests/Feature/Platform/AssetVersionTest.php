<?php

namespace Tests\Feature\Platform;

use Composer\InstalledVersions;
use Filament\Support\Facades\FilamentAsset;
use Tests\TestCase;

class AssetVersionTest extends TestCase
{
    public function test_zanix_styles_and_scripts_are_versioned_by_their_own_files(): void
    {
        $css = collect(FilamentAsset::getStyles(['app']))->first(fn ($asset) => $asset->getId() === 'zanix-filament');

        $this->assertNotNull($css);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $css->getVersion());
        $this->assertNotSame(InstalledVersions::getVersion('filament/support'), $css->getVersion(),
            'With Filament\'s version, browsers keep last week\'s copy after our CSS changes');
    }
}
