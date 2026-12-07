<?php

namespace App\Desktop;

use App\Filament\App\Pages\Documents\CreateDocument;
use App\Models\DocType;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;

/**
 * What the Desktop can show for one user (spec §4.13): the sidebar's modules and
 * their links (so permissions and the plan already apply), and "New …" actions
 * for the documents they may create. Each user's choice is kept in users.desktop.
 */
class DesktopLinks
{
    /** Quick actions a new Desktop starts with, the first ones the user may use. */
    public const DEFAULT_ACTIONS = ['new:sales_invoice', 'new:quotation', 'new:payment_entry', 'new:customer', 'new:item', 'new:purchase_invoice'];

    /** Shortcuts a new Desktop starts with, the first ones the user may open. */
    public const DEFAULT_SHORTCUTS = ['/pos', '/d/sales_invoice', '/d/customer', '/d/item', '/d/payment_entry', '/reports/accounts-receivable', '/reports/stock-balance', '/accounting/chart-of-accounts'];

    public const MAX_ACTIONS = 8;

    /** @var array<string, array{module: string, label: string, links: list<array{key: string, label: string, url: string}>}>|null */
    private ?array $modules = null;

    public function __construct(private readonly User $user) {}

    /**
     * The sidebar's modules, in the user's order, each with its links.
     *
     * @return array<string, array{module: string, label: string, icon: string, links: list<array{key: string, label: string, url: string}>}>
     */
    public function modules(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }
        $byLabel = collect(Filament::getNavigation())
            ->filter(fn (NavigationGroup $group) => filled($group->getLabel()))
            ->mapWithKeys(fn (NavigationGroup $group) => [(string) $group->getLabel() => $group->getItems()]);

        return $this->modules = collect(SidebarLayout::order($this->user))
            ->filter(fn (string $module) => $byLabel->has(SidebarLayout::label($module)))
            ->mapWithKeys(fn (string $module) => [$module => [
                'module' => $module,
                'label' => SidebarLayout::label($module),
                'icon' => SidebarLayout::icon($module),
                'links' => collect($byLabel[SidebarLayout::label($module)])->map(fn (NavigationItem $item) => [
                    'key' => self::key($item->getUrl()), 'label' => (string) $item->getLabel(), 'url' => (string) $item->getUrl(),
                ])->values()->all(),
            ]])
            ->all();
    }

    /** @return array<string, array{key: string, label: string, url: string, module: string, icon: string}> every link the user may open */
    public function shortcutOptions(): array
    {
        return collect($this->modules())->flatMap(fn (array $module) => collect($module['links'])
            ->mapWithKeys(fn (array $link) => [$link['key'] => $link + ['module' => $module['label'], 'icon' => $module['icon']]]))
            ->all();
    }

    /** @return array<string, array{key: string, label: string, url: string, module: string, icon: string}> "New …" for every document type the user may create */
    public function actionOptions(): array
    {
        $permissions = app(Permissions::class);

        return DocType::query()->where('is_child', false)->orderBy('id')->get()
            ->filter(fn (DocType $docType) => $permissions->can($this->user, $docType, PermissionType::Create))
            ->mapWithKeys(fn (DocType $docType) => ['new:'.$docType->name => [
                'key' => 'new:'.$docType->name,
                'label' => __('New :doctype', ['doctype' => $docType->displayLabel()]),
                'url' => CreateDocument::getUrl(['doctype' => $docType->name]),
                'module' => DocType::moduleLabel($docType->module),
                'icon' => SidebarLayout::icon($docType->module),
            ]])
            ->sortBy(fn (array $action, string $key) => SidebarLayout::itemSort(substr($key, 4)))
            ->all();
    }

    /** @return list<array{key: string, label: string, url: string, module: string, icon: string}> the user's quick actions, those still allowed */
    public function actions(): array
    {
        return $this->pick($this->user->desktop['actions'] ?? null, self::DEFAULT_ACTIONS, $this->actionOptions(), 4);
    }

    /** @return list<array{key: string, label: string, url: string, module: string, icon: string}> the user's shortcuts, those still allowed */
    public function shortcuts(): array
    {
        return $this->pick($this->user->desktop['shortcuts'] ?? null, self::DEFAULT_SHORTCUTS, $this->shortcutOptions(), 6);
    }

    /**
     * A link's place in the panel, e.g. "/d/sales_invoice": the same for every company, so it can be kept.
     * Screens that moved to React (/next/...) keep the key they had, so saved choices still match.
     */
    public static function key(?string $url): string
    {
        $path = '/'.ltrim((string) parse_url((string) $url, PHP_URL_PATH), '/');

        return str_starts_with($path, '/next/') ? substr($path, 5) : $path;
    }

    /**
     * @param  list<string>|null  $chosen  null: the user hasn't chosen yet
     * @param  array<string, array<string, string>>  $options
     * @return list<array<string, string>>
     */
    private function pick(?array $chosen, array $defaults, array $options, int $defaultCount): array
    {
        $keys = $chosen ?? array_slice(array_values(array_filter($defaults, fn (string $key) => isset($options[$key]))), 0, $defaultCount);

        return array_values(array_filter(array_map(fn (string $key) => $options[$key] ?? null, $keys)));
    }
}
