<?php

namespace App\Desktop;

use App\Documents\DocumentUrls;
use App\Models\DocType;
use App\Models\User;
use App\Navigation\Screen;
use App\Navigation\Screens;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Str;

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
     * @return array<string, array{module: string, label: string, icon: string, links: list<array{key: string, label: string, url: string, group: ?string, front: bool}>}>
     */
    public function modules(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }

        return $this->modules = collect(Screens::byModule($this->user))
            ->filter(fn (array $screens, string $module) => isset(SidebarLayout::MODULES[$module]))
            ->map(fn (array $screens, string $module) => [
                'module' => $module,
                'label' => SidebarLayout::label($module),
                'icon' => SidebarLayout::icon($module),
                'links' => array_map(fn (Screen $screen) => ['key' => self::key($screen->url), 'label' => $screen->label, 'url' => $screen->url,
                    'group' => SidebarLayout::groupLabel($screen->group), 'front' => in_array(Str::after($screen->key, 'doctype:'), SidebarLayout::FRONT[$module] ?? [], true)], $screens),
            ])
            ->all();
    }

    /** @return array<string, array{key: string, label: string, url: string, module: string, app: string, icon: string}> every link the user may open */
    public function shortcutOptions(): array
    {
        return collect($this->modules())->flatMap(fn (array $module) => collect($module['links'])
            ->mapWithKeys(fn (array $link) => [$link['key'] => ['key' => $link['key'], 'label' => $link['label'], 'url' => $link['url'], 'module' => $module['label'], 'app' => $module['module'], 'icon' => $module['icon']]]))
            ->all();
    }

    /** @return array<string, array{key: string, label: string, url: string, module: string, app: string, icon: string}> "New …" for every document type the user may create */
    public function actionOptions(): array
    {
        $permissions = app(Permissions::class);

        return DocType::query()->where('is_child', false)->orderBy('id')->get()
            ->filter(fn (DocType $docType) => $permissions->can($this->user, $docType, PermissionType::Create))
            ->mapWithKeys(fn (DocType $docType) => ['new:'.$docType->name => [
                'key' => 'new:'.$docType->name,
                'label' => __('New :doctype', ['doctype' => $docType->displayLabel()]),
                'url' => DocumentUrls::create($docType->name),
                'module' => SidebarLayout::label(SidebarLayout::moduleOf($docType)),
                'app' => SidebarLayout::moduleOf($docType),
                'icon' => SidebarLayout::icon(SidebarLayout::moduleOf($docType)),
            ]])
            ->sortBy(fn (array $action, string $key) => SidebarLayout::itemSort(substr($key, 4)))
            ->all();
    }

    /** @return list<array{key: string, label: string, url: string, module: string, app: string, icon: string}> the user's quick actions, those still allowed */
    public function actions(): array
    {
        return $this->pick($this->user->desktop['actions'] ?? null, self::DEFAULT_ACTIONS, $this->actionOptions(), 4);
    }

    /** @return list<array{key: string, label: string, url: string, module: string, app: string, icon: string}> the user's shortcuts, those still allowed */
    public function shortcuts(): array
    {
        return $this->pick($this->user->desktop['shortcuts'] ?? null, self::DEFAULT_SHORTCUTS, $this->shortcutOptions(), 6);
    }

    /**
     * A link's place, e.g. "/d/sales_invoice" for /next/d/sales_invoice: the same for every company, so it can be kept.
     * Keys date from before the screens moved under /next, so saved choices still match.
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
