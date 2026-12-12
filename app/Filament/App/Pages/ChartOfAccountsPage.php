<?php

namespace App\Filament\App\Pages;

use App\Accounting\ChartTree;
use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\Documents\ListDocuments;
use App\Filament\MovedToReact;
use App\Models\Company;
use App\Models\DocType;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * The chart of accounts in two views (requested by Aga): a tree, and tiles
 * like folders on a desktop. Both show balances and open or add accounts.
 */
class ChartOfAccountsPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.chart-of-accounts';

    protected static ?string $slug = 'accounting/chart-of-accounts';

    #[Url]
    public ?int $company = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(Permissions::class)->can($user, DocType::named('account'), PermissionType::Read);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'accounting.chart';
    }

    public static function getNavigationSort(): ?int
    {
        return SidebarLayout::itemSort('chart_of_accounts');
    }

    public static function getNavigationGroup(): ?string
    {
        return DocType::moduleLabel('accounting');
    }

    public static function getNavigationLabel(): string
    {
        return __('Chart of Accounts');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Chart of Accounts');
    }

    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('company'));

        if (! $this->company || ($allowed !== null && ! in_array($this->company, $allowed, true))) {
            $this->company = $user->currentCompany()?->id;
        }
    }

    /** @return array<int, string> */
    public function companies(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('company'));

        return Company::query()->when($allowed !== null, fn ($q) => $q->whereKey($allowed))->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Everything the views need, as one payload. */
    public function payload(): array
    {
        $company = Company::query()->with('defaultCurrency')->find($this->company);
        $canCreate = app(Permissions::class)->can(auth()->user(), DocType::named('account'), PermissionType::Create);

        return [
            'nodes' => $company ? app(ChartTree::class)->nodes($company) : [],
            'currency' => $company?->defaultCurrency?->code,
            'canCreate' => $canCreate,
            'openUrl' => EditDocument::getUrl(['doctype' => 'account', 'id' => '__ID__']),
            'newUrl' => CreateDocument::getUrl(['doctype' => 'account']).'?company_id='.$this->company,
            'labels' => [
                'Asset' => __('Asset'), 'Liability' => __('Liability'), 'Equity' => __('Equity'), 'Income' => __('Income'), 'Expense' => __('Expense'),
                'chart' => __('Chart of Accounts'), 'empty' => __('This group is empty.'), 'noResults' => __('No account matches your search.'),
                'disabled' => __('Disabled'), 'open' => __('Open'), 'addSub' => __('Add sub-account'),
            ],
        ];
    }

    public function listUrl(): string
    {
        return ListDocuments::getUrl(['doctype' => 'account']);
    }
}
