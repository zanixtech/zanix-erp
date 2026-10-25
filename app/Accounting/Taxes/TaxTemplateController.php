<?php

namespace App\Accounting\Taxes;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;

/** Sales and purchase tax templates (spec §6.1); one default per kind and company. */
class TaxTemplateController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        TaxAccounts::check($data['taxes'] ?? [], 'taxes', (int) $data['company_id']);
    }

    public function afterSave(Document $document, bool $created): void
    {
        if ($document->is_default) {
            DB::table('tax_templates')->where(['company_id' => $document->company_id, 'tax_type' => $document->tax_type])
                ->where('id', '<>', $document->getKey())->update(['is_default' => false]);
        }
    }
}
