<?php

namespace Tests\Feature\Accounting;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use Tests\Feature\Metadata\MetadataTestCase;

abstract class AccountingTestCase extends MetadataTestCase
{
    protected function account(string $number): Account
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->sole();
    }

    /** @param list<array{0: string, 1: string, 2: string}> $lines account number, debit, credit */
    protected function journal(array $lines, array $extra = []): Document
    {
        return app(DocumentService::class)->create(DocType::named('journal_entry'), $extra + [
            'title' => 'Test entry',
            'accounts' => array_map(fn ($l) => [
                'account_id' => $this->account($l[0])->id,
                'debit_in_account_currency' => $l[1],
                'credit_in_account_currency' => $l[2],
            ], $lines),
        ], $this->admin);
    }
}
