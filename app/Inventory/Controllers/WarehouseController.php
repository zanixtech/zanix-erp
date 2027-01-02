<?php

namespace App\Inventory\Controllers;

use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Inventory\InventoryDocTypes;
use App\Inventory\StockAccounts;
use App\Inventory\TreeRules;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Warehouses per company, in a tree; one or more "in transit" warehouses hold goods on the road (spec §6.2). */
class WarehouseController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];
        TreeRules::check('warehouses', 'parent_warehouse_id', $data, $existing?->getKey(), __('warehouse of the same company'), fn ($parent) => (int) $parent->company_id === $companyId);

        if (! empty($data['is_group']) && ! empty($data['is_transit'])) {
            throw ValidationException::withMessages(['is_transit' => __('An in-transit warehouse holds goods, so it can\'t be a group.')]);
        }
        if (! empty($data['is_damaged']) && (! empty($data['is_group']) || ! empty($data['is_transit']) || ! empty($data['is_van']))) {
            throw ValidationException::withMessages(['is_damaged' => __('A warehouse for damaged goods only keeps them apart, so it can\'t be a group, in transit or a sales van.')]);
        }

        if ($existing && DB::table('stock_ledger_entries')->where('warehouse_id', $existing->getKey())->exists()) {
            if (! empty($data['is_group'])) {
                throw ValidationException::withMessages(['is_group' => __('This warehouse has stock movements, so it can\'t become a group.')]);
            }
            if ((int) $data['company_id'] !== (int) $existing->company_id) {
                throw ValidationException::withMessages(['company_id' => __('This warehouse has stock movements, so it stays with its company.')]);
            }
        }

        $this->checkStockAccount($data, $existing, $companyId);

        if (! empty($data['is_van'])) {
            if (! empty($data['is_group']) || ! empty($data['is_transit'])) {
                throw ValidationException::withMessages(['is_van' => __('A sales van holds stock to sell, so it can\'t be a group or in transit.')]);
            }
            $method = DB::table('payment_methods')->find($data['van_payment_method_id'] ?? null);
            if (filled($data['van_payment_method_id'] ?? null) && (! $method || (int) $method->company_id !== $companyId)) {
                throw ValidationException::withMessages(['van_payment_method_id' => __('Choose a payment method of this company.')]);
            }
            $from = DB::table('warehouses')->find($data['load_from_warehouse_id'] ?? null);
            if (filled($data['load_from_warehouse_id'] ?? null) && (! $from || (int) $from->company_id !== $companyId || $from->is_group || ($existing && $from->id === $existing->getKey()))) {
                throw ValidationException::withMessages(['load_from_warehouse_id' => __('Choose another warehouse of this company (not a group) to load from.')]);
            }
        }

        $duplicate = DB::table('warehouses')->where('company_id', $companyId)->whereRaw('lower(warehouse_name) = ?', [mb_strtolower(trim((string) $data['warehouse_name']))])
            ->when($existing, fn ($q) => $q->where('id', '<>', $existing->getKey()))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['warehouse_name' => __('This company already has a warehouse called ":name". Use another name.', ['name' => trim((string) $data['warehouse_name'])])]);
        }
    }

    /**
     * A warehouse's own stock account belongs to its company and holds stock. Once stock has
     * moved in it (or in a warehouse under it that uses it), the account can't change: the
     * value already posted would stay on the old one.
     */
    private function checkStockAccount(array $data, ?Document $existing, int $companyId): void
    {
        $chosen = filled($data['account_id'] ?? null) ? (int) $data['account_id'] : null;
        if ($chosen !== null) {
            $account = Account::query()->find($chosen);
            if (! $account || (int) $account->company_id !== $companyId || $account->is_group || $account->account_type !== 'Stock') {
                throw ValidationException::withMessages(['account_id' => __('Choose a stock account of this company that is not a group (its account type is Stock).')]);
            }
        }
        if (! $existing || (int) ($existing->account_id ?? 0) === (int) ($chosen ?? 0)) {
            return;
        }

        $company = Company::query()->findOrFail($companyId);
        $before = StockAccounts::of($company, $existing->getKey());
        $after = $chosen ?? StockAccounts::of($company, $data['parent_warehouse_id'] ?? null ? (int) $data['parent_warehouse_id'] : null);
        if ($before === $after) {
            return;
        }
        // This warehouse and those under it that take its account.
        $affected = [$existing->getKey()];
        for ($level = $affected; $level;) {
            $level = DB::table('warehouses')->whereIn('parent_warehouse_id', $level)->whereNull('account_id')->pluck('id')->all();
            $affected = [...$affected, ...$level];
        }
        $moved = DB::table('stock_ledger_entries')->join('warehouses', 'warehouses.id', '=', 'stock_ledger_entries.warehouse_id')
            ->whereIn('stock_ledger_entries.warehouse_id', $affected)->where('stock_ledger_entries.is_cancelled', false)->value('warehouses.warehouse_name');
        if ($moved) {
            throw ValidationException::withMessages(['account_id' => __('Stock has already moved in :warehouse, and its value is posted to :account, so the stock account can\'t change now. Set it before the first stock movement, or make a new warehouse with this account and transfer the stock to it: the transfer moves the value.', [
                'warehouse' => $moved, 'account' => DB::table('accounts')->where('id', $before)->value('account_name') ?? __('the company\'s stock account'),
            ])]);
        }
    }

    public function actions(): array
    {
        $van = fn (Document $d) => $d->is_van && $d->is_enabled;
        $stock = fn (User $u) => app(Permissions::class)->can($u, DocType::named('stock_entry'), PermissionType::Create);

        return [
            new DocumentAction('loadVan', __('Load van'), 'heroicon-o-truck',
                fn (Document $d, User $u) => $van($d) && $stock($u),
                fn (Document $d) => DocumentUrls::create('stock_entry', ['stock_entry_type' => InventoryDocTypes::TRANSFER,
                    'company_id' => $d->company_id, 'from_warehouse_id' => $d->load_from_warehouse_id, 'to_warehouse_id' => $d->getKey()]),
                __('A stock transfer into the van opened in a new tab: add the items and submit it.')),
            new DocumentAction('unloadVan', __('Unload van'), 'heroicon-o-arrow-uturn-left',
                fn (Document $d, User $u) => $van($d) && $stock($u) && $d->load_from_warehouse_id,
                fn (Document $d, User $u) => $this->unload($d, $u),
                __('A draft transfer of everything left in the van back to its warehouse. Check the quantities, then submit it.')),
            new DocumentAction('handInCash', __('Hand in cash'), 'heroicon-o-banknotes',
                fn (Document $d, User $u) => $van($d) && $d->van_payment_method_id && app(Permissions::class)->can($u, DocType::named('journal_entry'), PermissionType::Create),
                fn (Document $d, User $u, array $data) => $this->handIn($d, $u, (int) $data['account_id'], (string) $data['amount']),
                __('A draft journal entry moves the cash to the account you chose. Submit it when the money is counted.'),
                form: fn (Document $d) => [
                    Input::select('account_id', __('Hand in to'), Account::query()->where(['company_id' => $d->company_id, 'is_group' => false])->whereIn('account_type', ['Cash', 'Bank'])
                        ->where('id', '!=', self::cashAccount($d))->orderBy('account_number')->get()->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all())
                        ->required()->searchable(),
                    Input::number('amount', __('Amount'))->required()->min(0.001)
                        ->default(fn () => bccomp($held = self::cashHeld($d), '0', 3) > 0 ? $held : null)->help(__('Filled with the cash the van holds.')),
                ]),
        ];
    }

    /** The van's cash account (its payment method's). */
    public static function cashAccount(object $van): ?int
    {
        return DB::table('payment_methods')->where('id', $van->van_payment_method_id)->value('account_id');
    }

    public static function cashHeld(object $van): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['account_id' => self::cashAccount($van), 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3);
    }

    private function unload(Document $van, User $user): Document
    {
        $items = DB::table('bins')->where('warehouse_id', $van->getKey())->where('actual_qty', '>', 0)->get(['item_id', 'actual_qty']);
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['is_van' => __('The van is empty: there is nothing to unload.')]);
        }

        return app(DocumentService::class)->create(DocType::named('stock_entry'), [
            'stock_entry_type' => InventoryDocTypes::TRANSFER, 'company_id' => $van->company_id, 'posting_date' => now()->toDateString(),
            'from_warehouse_id' => $van->getKey(), 'to_warehouse_id' => $van->load_from_warehouse_id,
            'items' => $items->map(fn ($b) => ['item_id' => $b->item_id, 'qty' => (string) $b->actual_qty, 's_warehouse_id' => $van->getKey(), 't_warehouse_id' => $van->load_from_warehouse_id])->all(),
        ], $user);
    }

    private function handIn(Document $van, User $user, int $accountId, string $amount): Document
    {
        return app(DocumentService::class)->create(DocType::named('journal_entry'), [
            'company_id' => $van->company_id, 'posting_date' => now()->toDateString(), 'entry_type' => 'Cash Entry',
            'title' => __('Cash handed in from :van', ['van' => $van->warehouse_name]),
            'accounts' => [
                ['account_id' => $accountId, 'debit_in_account_currency' => $amount, 'credit_in_account_currency' => '0'],
                ['account_id' => self::cashAccount($van), 'debit_in_account_currency' => '0', 'credit_in_account_currency' => $amount],
            ],
        ], $user);
    }
}
