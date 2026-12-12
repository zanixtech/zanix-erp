<?php

namespace App\Filament\App\Pages;

use App\Desktop\DesktopLinks;
use App\Filament\MovedToReact;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The Desktop (spec §4.13): every module as a tile, with the user's own quick
 * actions ("New sales invoice") and shortcuts (lists, reports, the till) on top.
 * Separate from the dashboard (figures) and the home page.
 */
class DesktopPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.desktop';

    protected static ?string $slug = 'desktop';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?int $navigationSort = -1; // right after the dashboard

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'desktop';
    }

    public static function getNavigationLabel(): string
    {
        return __('Desktop');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Desktop');
    }

    public function links(): DesktopLinks
    {
        return new DesktopLinks($this->user());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('customize')->label(__('Customize'))->icon('heroicon-o-adjustments-horizontal')->color('gray')
                ->modalHeading(__('Customize your Desktop'))
                ->modalDescription(__('Choose your quick actions and shortcuts, and drag them into order. Only your own Desktop changes.'))
                ->modalSubmitActionLabel(__('Save'))
                ->fillForm(fn () => [
                    'actions' => array_column($this->links()->actions(), 'key'),
                    'shortcuts' => array_column($this->links()->shortcuts(), 'key'),
                ])
                ->schema(fn () => [
                    Section::make(__('Quick actions'))->description(__('Buttons at the top, for what you make most, e.g. a new sales invoice.'))->schema([
                        $this->list('actions', $this->links()->actionOptions(), __('Add a quick action'))->maxItems(DesktopLinks::MAX_ACTIONS),
                    ]),
                    Section::make(__('Shortcuts'))->description(__('Tiles for the lists, reports and screens you open most.'))->schema([
                        $this->list('shortcuts', $this->links()->shortcutOptions(), __('Add a shortcut')),
                    ]),
                ])
                ->action(function (array $data) {
                    $keep = fn (string $name, array $options) => array_values(array_unique(array_filter(
                        array_values($data[$name] ?? []), fn ($key) => is_string($key) && isset($options[$key]))));
                    $this->user()->forceFill(['desktop' => [
                        'actions' => array_slice($keep('actions', $this->links()->actionOptions()), 0, DesktopLinks::MAX_ACTIONS),
                        'shortcuts' => $keep('shortcuts', $this->links()->shortcutOptions()),
                    ]])->save();
                    Notification::make()->success()->title(__('Desktop saved.'))->send();
                })
                ->extraModalFooterActions([
                    Action::make('reset')->label(__('Back to the standard Desktop'))->color('gray')->cancelParentActions()
                        ->action(function () {
                            $this->user()->forceFill(['desktop' => null])->save();
                            Notification::make()->success()->title(__('Desktop reset.'))->send();
                        }),
                ]),
        ];
    }

    /** @param  array<string, array{label: string, module: string}>  $options */
    private function list(string $name, array $options, string $addLabel): Repeater
    {
        $choices = collect($options)->groupBy('module', preserveKeys: true)
            ->map(fn ($group) => $group->mapWithKeys(fn (array $o, string $key) => [$key => $o['label']])->all())->all();

        return Repeater::make($name)->hiddenLabel()->reorderable()->reorderableWithDragAndDrop()->addActionLabel($addLabel)->defaultItems(0)
            ->simple(Select::make('key')->hiddenLabel()->required()->searchable()->options($choices)->distinct());
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
