<?php

namespace App\Reports\Pos;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Facades\DB;

/** Till sales a manager should look at (spec §6.4), e.g. sold offline after the stock was gone. */
class PosReviewReport extends AccountingReport
{
    public static function key(): string
    {
        return 'pos-review';
    }

    public function label(): string
    {
        return __('Till Sales to Review');
    }

    public function description(): string
    {
        return __('Till sales flagged for a manager, for example sold offline after the stock was gone. Open one and click Mark reviewed.');
    }

    public function docType(): string
    {
        return 'sales_invoice';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), Toggle::make('reviewed')->label(__('Show reviewed too'))->live()];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id'], 'reviewed' => false];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $rows = DB::table('sales_invoices as i')->leftJoin('pos_shifts as s', 's.id', '=', 'i.pos_shift_id')
            ->where(['i.company_id' => $company->id, 'i.docstatus' => 1])->whereNotNull('i.pos_review')
            ->when(empty($filters['reviewed']), fn ($q) => $q->whereNull('i.pos_reviewed_at'))
            ->orderBy('i.pos_sold_at')->get(['i.id', 'i.name', 'i.pos_sold_at', 'i.grand_total', 'i.pos_offline', 'i.pos_review', 'i.pos_reviewed_by', 's.cashier']);

        return new ReportResult(
            columns: [
                ['key' => 'invoice', 'label' => __('Sale')],
                ['key' => 'sold_at', 'label' => __('Sold')],
                ['key' => 'cashier', 'label' => __('Cashier')],
                ['key' => 'total', 'label' => __('Total'), 'type' => 'currency'],
                ['key' => 'review', 'label' => __('Why')],
                ['key' => 'reviewed_by', 'label' => __('Reviewed By')],
            ],
            rows: $rows->map(fn ($r) => ['invoice' => $r->name.($r->pos_offline ? ' ('.__('offline').')' : ''), '_url' => EditDocument::getUrl(['doctype' => 'sales_invoice', 'id' => $r->id]),
                'sold_at' => substr((string) $r->pos_sold_at, 0, 16), 'cashier' => $r->cashier, 'total' => (string) $r->grand_total, 'review' => $r->pos_review, 'reviewed_by' => $r->pos_reviewed_by])->all(),
            decimals: self::decimals($company),
            subtitle: $company->name,
        );
    }
}
