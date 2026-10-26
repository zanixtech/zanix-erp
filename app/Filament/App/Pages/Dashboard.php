<?php

namespace App\Filament\App\Pages;

use App\Setup\SetupWizard;
use Filament\Pages\Dashboard as BaseDashboard;

/** The home page. A new customer's administrator is sent to the setup wizard first (spec §5.1). */
class Dashboard extends BaseDashboard
{
    public function mount(): void
    {
        if (auth()->user()?->is_admin && SetupWizard::pending()) {
            $this->redirect(SetupPage::getUrl());
        }
    }
}
