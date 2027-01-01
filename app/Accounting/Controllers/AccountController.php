<?php

namespace App\Accounting\Controllers;

use App\Accounting\AccountUse;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Models\GlEntry;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Chart of accounts rules (spec §6.1: easy to edit or design). */
class AccountController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];

        if (filled($data['account_number'] ?? null) && Account::query()->where(['company_id' => $companyId, 'account_number' => $data['account_number']])
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->exists()) {
            throw ValidationException::withMessages(['account_number' => __('Account number :number is already used in this company. Choose another number.', ['number' => $data['account_number']])]);
        }

        if (filled($data['parent_account_id'] ?? null)) {
            $parent = Account::query()->find($data['parent_account_id']);
            match (true) {
                ! $parent || $parent->company_id !== $companyId => throw ValidationException::withMessages(['parent_account_id' => __('The parent account must belong to the same company.')]),
                ! $parent->is_group => throw ValidationException::withMessages(['parent_account_id' => __(':account isn\'t a group, so it can\'t hold other accounts. Choose a group account, or tick "Is Group" on it first.', ['account' => $parent->label()])]),
                ! self::compatible($parent->root_type, $data['root_type']) => throw ValidationException::withMessages(['root_type' => __('The root type must be the same as the parent account\'s (:type).', ['type' => __($parent->root_type)])]),
                $existing && $this->isDescendant((int) $data['parent_account_id'], (int) $existing->getKey()) => throw ValidationException::withMessages(['parent_account_id' => __('An account can\'t be placed inside itself or one of its own sub-accounts.')]),
                default => null,
            };
        } elseif (! $existing) {
            throw ValidationException::withMessages(['parent_account_id' => __('Choose the group this account belongs to, for example Current Assets or Expenses.')]);
        }

        if ($existing && $existing->getAttribute('is_group') && ! ($data['is_group'] ?? false)
            && Account::query()->where('parent_account_id', $existing->getKey())->exists()) {
            throw ValidationException::withMessages(['is_group' => __('This group still holds accounts, so it must stay a group. Move those accounts first.')]);
        }

        if ($existing && ! $existing->getAttribute('is_group') && ($data['is_group'] ?? false)
            && GlEntry::query()->where('account_id', $existing->getKey())->exists()) {
            throw ValidationException::withMessages(['is_group' => __('This account already has entries, so it can\'t become a group. Create a new group and move it inside instead.')]);
        }

        $existing && $this->checkMeaning($data, $existing, $companyId);
    }

    /** What posted amounts mean never changes: the type (which report they are on) and the currency stay once there are entries. */
    private function checkMeaning(array $data, Document $existing, int $companyId): void
    {
        if ($data['root_type'] !== $existing->getAttribute('root_type') && GlEntry::query()->whereIn('account_id', self::withDescendants((int) $existing->getKey()))->exists()) {
            throw ValidationException::withMessages(['root_type' => __('This account (or one inside it) already has entries, so its type must stay :type: changing it would change past reports. Create a new account of the other type and move the balance with a journal entry.', [
                'type' => __($existing->getAttribute('root_type'))])]);
        }

        $default = (int) Company::query()->whereKey($companyId)->value('default_currency_id');
        $before = (int) ($existing->getAttribute('account_currency_id') ?: $default);
        $after = (int) (($data['account_currency_id'] ?? null) ?: $default);
        if ($before === $after) {
            return;
        }
        if (GlEntry::query()->where('account_id', $existing->getKey())->exists()) {
            throw ValidationException::withMessages(['account_currency_id' => __('This account already has entries, so its currency can\'t change: the amounts in it would mean something else. Create a new account in the other currency.')]);
        }
        if ($after !== $default && ($use = AccountUse::inCompanyCurrency((int) $existing->getKey()))) {
            throw ValidationException::withMessages(['account_currency_id' => __('This account is the :use, which is kept in the company\'s currency. Leave the currency empty, or choose another account there first.', ['use' => $use])]);
        }
    }

    /** An account a company or payment method still uses as a default isn't deleted from under it. */
    public function beforeDelete(Document $document, ?User $user): void
    {
        if ($use = AccountUse::asDefault((int) $document->getKey())) {
            throw ValidationException::withMessages(['id' => __(':account is the :use. Choose another account there first, then delete this one.', ['account' => $document->title(), 'use' => $use])]);
        }
    }

    /** @return list<int> the account and everything under it */
    private static function withDescendants(int $accountId): array
    {
        $all = $level = [$accountId];
        for ($guard = 0; $level && $guard < 50; $guard++) {
            $level = Account::query()->whereIn('parent_account_id', $level)->whereNotIn('id', $all)->pluck('id')->all();
            $all = [...$all, ...$level];
        }

        return $all;
    }

    /**
     * Same root type, or liabilities and equity together: the Iraqi unified chart keeps both
     * under "2 الالتزامات وحقوق الملكية" (the credit side of the balance sheet).
     */
    public static function compatible(string $parent, string $child): bool
    {
        return $parent === $child || (in_array($parent, ['Liability', 'Equity'], true) && in_array($child, ['Liability', 'Equity'], true));
    }

    private function isDescendant(int $candidateId, int $accountId): bool
    {
        for ($id = $candidateId, $guard = 0; $id && $guard < 50; $guard++) {
            if ($id === $accountId) {
                return true;
            }
            $id = (int) Account::query()->whereKey($id)->value('parent_account_id');
        }

        return false;
    }
}
