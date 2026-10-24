<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Document;
use App\Models\GlEntry;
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
