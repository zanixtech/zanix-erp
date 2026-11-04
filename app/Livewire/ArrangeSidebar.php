<?php

namespace App\Livewire;

use App\Models\User;
use App\Navigation\SidebarLayout;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Navigation\NavigationGroup;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "Arrange sidebar" (spec §4.13): drag the modules into your own order. The button sits at the
 * foot of the sidebar and sends an event; this component lives at page level, so the window opens
 * centred rather than inside the sidebar.
 */
class ArrangeSidebar extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public const EVENT = 'zx-arrange-sidebar';

    #[On(self::EVENT)]
    public function open(): void
    {
        $this->mountAction('arrange');
    }

    public function arrangeAction(): Action
    {
        return Action::make('arrange')
            ->modalHeading(__('Arrange your sidebar'))
            ->modalDescription(__('Drag the modules into the order you use them, most used at the top. Only your own sidebar changes.'))
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('Save'))
            ->fillForm(fn () => ['modules' => array_map(fn (string $key) => ['key' => $key], $this->shown())])
            ->schema([
                Repeater::make('modules')->hiddenLabel()->addable(false)->deletable(false)->reorderable()->reorderableWithDragAndDrop()
                    ->collapsed()->collapsible(false)
                    ->itemLabel(fn (array $state) => new HtmlString(\Filament\Support\generate_icon_html(SidebarLayout::icon($key = (string) ($state['key'] ?? '')))?->toHtml()
                        .'<span>'.e(SidebarLayout::label($key)).'</span>'))
                    ->schema([Hidden::make('key')]),
            ])
            ->action(function (array $data) {
                $keys = array_values(array_intersect(array_column($data['modules'] ?? [], 'key'), array_keys(SidebarLayout::MODULES)));
                $this->user()->forceFill(['sidebar' => ['order' => $keys]])->save();
                $this->js('window.location.reload()');
            })
            ->extraModalFooterActions([
                Action::make('reset')->label(__('Back to the standard order'))->color('gray')->cancelParentActions()
                    ->action(function () {
                        $this->user()->forceFill(['sidebar' => null])->save();
                        $this->js('window.location.reload()');
                    }),
            ]);
    }

    /** @return list<string> the modules this user's sidebar shows, in their current order */
    private function shown(): array
    {
        $present = collect(Filament::getNavigation())->map(fn (NavigationGroup $group) => (string) $group->getLabel())->filter()->all();

        return array_values(array_filter(SidebarLayout::order($this->user()), fn (string $key) => in_array(SidebarLayout::label($key), $present, true)));
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    public function render(): View
    {
        return view('livewire.arrange-sidebar');
    }
}
