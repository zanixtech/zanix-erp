<?php

namespace App\Filament\App\Pages\Documents;

use App\Filament\App\Documents\DocumentTable;
use App\Filament\App\Pages\CustomizeForm;
use App\Filament\MovedToReact;
use App\Models\DocType;
use App\Models\Document;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Actions\Action;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

/** The list of any doc type, e.g. /d/company (spec §4.2: one generic page). */
class ListDocuments extends Page implements HasTable
{
    use InteractsWithDocType, MovedToReact {
        InteractsWithDocType::routes insteadof MovedToReact;
    }
    use InteractsWithTable;

    protected static ?string $slug = 'd/{doctype}';

    public function mount(string $doctype): void
    {
        $this->doctype = $doctype;
        $this->authorizeAccess(PermissionType::Read);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'documents.list';
    }

    public function getTitle(): string|Htmlable
    {
        return $this->docType()->displayLabel();
    }

    public function table(Table $table): Table
    {
        return DocumentTable::configure($table, $this->docType(), $this->user())
            ->recordUrl(fn (Document $record) => EditDocument::getUrl(['doctype' => $this->doctype, 'id' => $record->getKey()]));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('customize')
                ->label(__('Customize form'))
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('gray')
                ->visible(fn () => $this->user()->is_admin)
                ->url(fn () => CustomizeForm::getUrl(['doctype' => $this->doctype])),
            Action::make('create')
                ->label(__('New :doctype', ['doctype' => $this->docType()->displayLabel()]))
                ->icon('heroicon-o-plus')
                ->keyBindings(['mod+shift+n'])
                ->visible(fn () => $this->can(PermissionType::Create))
                ->url(fn () => CreateDocument::getUrl(['doctype' => $this->doctype])),
        ];
    }

    /** One navigation entry per doc type, grouped by module. */
    public static function getNavigationItems(): array
    {
        if (! tenancy()->initialized) {
            return [];
        }

        $user = auth()->user();

        return DocType::query()->where('is_child', false)->where('name', '!=', 'account')->orderBy('module')->orderBy('id')->get()
            ->filter(fn (DocType $docType) => $user && app(Permissions::class)->can($user, $docType, PermissionType::Read))
            ->map(fn (DocType $docType) => NavigationItem::make($docType->displayLabel())
                ->group(DocType::moduleLabel($docType->module))
                ->sort(SidebarLayout::itemSort($docType->name))
                ->url(static::getUrl(['doctype' => $docType->name]))
                ->isActiveWhen(fn () => request()->route('doctype') === $docType->name))
            ->values()->all();
    }
}
