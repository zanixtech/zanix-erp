<?php

namespace App\Http\Controllers\Next;

use App\Accounting\ChartTree;
use App\Documents\DocumentUrls;
use App\Models\Company;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The chart of accounts as a tree or as folders (spec §5.3), with balances rolled up to every group. */
final class ChartOfAccountsController
{
    public function __invoke(Request $request, Permissions $permissions): Response
    {
        /** @var User $user */
        $user = $request->user();
        $accounts = DocType::named('account');
        try {
            $permissions->authorize($user, $accounts, PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }

        $allowed = $permissions->allowedIds($user, DocType::named('company'));
        $companies = Company::query()->when($allowed !== null, fn ($q) => $q->whereKey($allowed))->orderBy('name')->pluck('name', 'id');
        $chosen = (int) $request->query('company');
        $company = Company::query()->with('defaultCurrency')
            ->find($companies->has($chosen) ? $chosen : $user->currentCompany()?->id);

        return Inertia::render('Accounting/ChartOfAccounts', [
            'companies' => $companies->map(fn (string $name, int $id) => ['value' => (string) $id, 'label' => $name])->values()->all(),
            'company' => $company ? (string) $company->id : null,
            'nodes' => $company ? app(ChartTree::class)->nodes($company) : [],
            'currency' => $company?->defaultCurrency?->code,
            'canCreate' => $permissions->can($user, $accounts, PermissionType::Create),
            'listUrl' => '/next/d/account',
            'newUrl' => $company ? DocumentUrls::create('account', ['company_id' => $company->id]) : null,
            'rootLabels' => ['Asset' => __('Asset'), 'Liability' => __('Liability'), 'Equity' => __('Equity'), 'Income' => __('Income'), 'Expense' => __('Expense')],
        ]);
    }
}
