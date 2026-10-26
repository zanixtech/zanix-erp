<?php

namespace App\Filament\App\Widgets;

use App\Dashboard\HomeFigures;
use Filament\Widgets\Widget;

/** What is waiting for this user: overdue invoices, bills and cheques due, follow-ups, drafts (spec §4.13). */
class ToDoWidget extends Widget
{
    protected string $view = 'filament.app.widgets.to-do';

    protected static ?int $sort = -1;

    public static function dashboardLabel(): string
    {
        return __('To do');
    }

    /** @return list<array{key: string, label: string, url: string}> */
    public function todos(): array
    {
        return HomeFigures::forCurrentUser()?->todos() ?? [];
    }
}
