<?php

namespace App\Accounting\Controllers;

use App\Accounting\ChartOfAccounts;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Partner;
use Illuminate\Validation\ValidationException;

/**
 * Partners (spec §6.1): each has a share of the yearly result and their own
 * capital and withdrawal accounts. Left empty, the accounts are created
 * under the chart's capital and withdrawal groups.
 */
class PartnerController extends DocumentController
{
    private const GROUPS = [
        'capital_account_id' => ['partner_capital_group', ':name - Capital'],
        'withdrawal_account_id' => ['partner_withdrawals_group', ':name - Withdrawals'],
    ];

    public function afterSave(Document $document, bool $created): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $missing = [];

        foreach (self::GROUPS as $field => [$role, $label]) {
            if (blank($document->{$field})) {
                $missing[$field] = $this->createAccount($company, ChartOfAccounts::role($company, $role), __($label, ['name' => trim($document->partner_name)]));
            }
        }

        if ($missing) {
            Partner::query()->whereKey($document->getKey())->update($missing);
        }
    }

    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];
        $share = (string) $data['share_percent'];
        $errors = [];

        if (bccomp($share, '0', 9) <= 0 || bccomp($share, '100', 9) > 0) {
            $errors['share_percent'] = __('A share is more than 0% and at most 100%.');
        }

        $company = Company::query()->findOrFail($companyId);
        foreach (['capital_account_id' => __('capital'), 'withdrawal_account_id' => __('withdrawal')] as $field => $kind) {
            $account = filled($data[$field] ?? null) ? Account::query()->find($data[$field]) : null;
            if (! $account && ChartOfAccounts::role($company, self::GROUPS[$field][0])) {
                continue; // created after saving
            } elseif (! $account) {
                $errors[$field] = __('Choose the partner\'s :kind account: an equity account that is not a group. This chart has no group to create it in.', ['kind' => $kind]);
            } elseif ($account->company_id !== $companyId || $account->is_group || $account->root_type !== 'Equity') {
                $errors[$field] = __('The :kind account must be an equity account of this company that is not a group.', ['kind' => $kind]);
            } elseif ($other = Partner::query()->where('company_id', $companyId)->where(fn ($q) => $q->where('capital_account_id', $account->id)->orWhere('withdrawal_account_id', $account->id))
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->first()) {
                $errors[$field] = __(':account is already used by partner :partner. Each partner has their own accounts.', ['account' => $account->label(), 'partner' => $other->partner_name]);
            }
        }

        if (! isset($errors['share_percent']) && ($data['is_enabled'] ?? true)) {
            $others = Partner::query()->where(['company_id' => $companyId, 'is_enabled' => true])
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->get();
            $total = $others->reduce(fn (string $sum, Partner $p) => bcadd($sum, (string) $p->share_percent, 9), $share);
            if (bccomp($total, '100', 9) > 0) {
                $errors['share_percent'] = __('With this share the partners would have :total%. The shares must add up to 100%; the other partners already have :others%.', [
                    'total' => self::percent($total), 'others' => self::percent(bcsub($total, $share, 9)),
                ]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public static function percent(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private function createAccount(Company $company, Account $group, string $name): int
    {
        $existing = Account::query()->where(['company_id' => $company->id, 'parent_account_id' => $group->id, 'account_name' => $name])->value('id');

        return $existing ?? app(DocumentService::class)->create(DocType::named('account'), [
            'account_name' => $name,
            'account_number' => $this->nextNumber($company, $group),
            'parent_account_id' => $group->id,
            'root_type' => $group->root_type,
            'account_type' => 'Equity',
            'company_id' => $company->id,
        ])->getKey();
    }

    /** The next free number under a group: after its last child, or one level down (3100 → 3110, 2611 → 26111). */
    private function nextNumber(Company $company, Account $group): ?string
    {
        if (! ctype_digit((string) $group->account_number)) {
            return null;
        }

        $taken = Account::query()->where('company_id', $company->id)->pluck('account_number')->filter()->flip();
        $last = Account::query()->where(['company_id' => $company->id, 'parent_account_id' => $group->id])->pluck('account_number')
            ->filter(fn ($n) => ctype_digit((string) $n) && str_starts_with($n, rtrim($group->account_number, '0')))
            ->sortBy(fn ($n) => [strlen($n), $n])->last();

        if ($last) {
            $next = bcadd($last, '1');
        } else {
            $stem = rtrim($group->account_number, '0');
            $next = strlen($stem) < strlen($group->account_number)
                ? str_pad($stem.'1', strlen($group->account_number), '0')
                : $group->account_number.'1';
        }

        while ($taken->has($next)) {
            $next = bcadd($next, '1');
        }

        return $next;
    }
}
