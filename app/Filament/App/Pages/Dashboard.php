<?php

namespace App\Filament\App\Pages;

use App\Filament\MovedToReact;
use App\Models\User;
use App\Setup\SetupWizard;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The home page (spec §4.13): widgets for what the user's roles may see, in the
 * order they choose, without the ones they hid. A new customer's administrator
 * is sent to the setup wizard first (spec §5.1).
 */
class Dashboard extends BaseDashboard
{
    use MovedToReact;

    /** The home page is /next itself. */
    protected static function reactPath(): string
    {
        return '';
    }

    public function mount(): void
    {
        if (auth()->user()?->is_admin && SetupWizard::pending()) {
            $this->redirect(SetupPage::getUrl());
        }
    }

    /** @return list<class-string<Widget>> the user's widgets, in their order, hidden ones left out */
    public function getWidgets(): array
    {
        $layout = $this->user()->dashboard ?? [];

        return $this->arranged($layout)->reject(fn (string $class) => in_array(self::key($class), $layout['hidden'] ?? [], true))->values()->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('arrange')->label(__('Arrange'))->icon('heroicon-o-adjustments-horizontal')->color('gray')
                ->modalHeading(__('Arrange your dashboard'))->modalSubmitActionLabel(__('Save'))
                ->modalDescription(__('Drag to change the order; switch off what you don\'t want to see. Only you see this arrangement.'))
                ->fillForm(fn () => ['widgets' => $this->arranged($this->user()->dashboard ?? [])
                    ->filter(fn (string $class) => $class::canView())
                    ->map(fn (string $class) => ['key' => self::key($class), 'show' => ! in_array(self::key($class), $this->user()->dashboard['hidden'] ?? [], true)])
                    ->values()->all()])
                ->schema([
                    Repeater::make('widgets')->hiddenLabel()->addable(false)->deletable(false)->reorderable()->reorderableWithDragAndDrop()
                        ->itemLabel(fn (array $state) => self::label($this->widgetClasses()[$state['key'] ?? ''] ?? ''))
                        ->schema([Hidden::make('key'), Toggle::make('show')->label(__('Show on my dashboard'))]),
                ])
                ->action(function (array $data) {
                    $rows = collect($data['widgets'] ?? [])->filter(fn ($row) => isset($this->widgetClasses()[$row['key'] ?? '']));
                    $this->user()->forceFill(['dashboard' => [
                        'order' => $rows->pluck('key')->values()->all(),
                        'hidden' => $rows->reject(fn ($row) => $row['show'] ?? true)->pluck('key')->values()->all(),
                    ]])->save();
                    Notification::make()->success()->title(__('Dashboard saved.'))->send();
                    $this->redirect(static::getUrl(), navigate: true);
                })
                ->extraModalFooterActions([
                    Action::make('reset')->label(__('Back to the standard layout'))->color('gray')->cancelParentActions()
                        ->action(function () {
                            $this->user()->forceFill(['dashboard' => null])->save();
                            $this->redirect(static::getUrl(), navigate: true);
                        }),
                ]),
        ];
    }

    /**
     * Every panel widget, in the user's order; ones they haven't placed (e.g. new in an update) keep the standard order after them.
     *
     * @param  array{order?: list<string>, hidden?: list<string>}  $layout
     * @return Collection<int, class-string<Widget>>
     */
    private function arranged(array $layout)
    {
        $position = array_flip($layout['order'] ?? []);

        return collect(array_values($this->widgetClasses()))
            ->map(fn (string $class, int $i) => [$class, $position[self::key($class)] ?? count($position) + $i])
            ->sortBy(fn (array $w) => $w[1])->map(fn (array $w) => $w[0])->values();
    }

    /** @return array<string, class-string<Widget>> key => class, in the panel's standard order */
    private function widgetClasses(): array
    {
        return collect(Filament::getWidgets())
            ->map(fn (string|WidgetConfiguration $w) => $w instanceof WidgetConfiguration ? $w->widget : $w)
            ->mapWithKeys(fn (string $class) => [self::key($class) => $class])->all();
    }

    private static function key(string $class): string
    {
        return Str::snake(Str::beforeLast(class_basename($class), 'Widget'));
    }

    private static function label(string $class): string
    {
        return $class !== '' && method_exists($class, 'dashboardLabel') ? $class::dashboardLabel() : Str::headline(Str::beforeLast(class_basename($class), 'Widget'));
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
