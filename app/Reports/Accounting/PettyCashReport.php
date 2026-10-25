<?php

namespace App\Reports\Accounting;

use App\Accounting\Controllers\PettyCashBoxController;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/** Each petty cash box (spec §6.1): what it holds, what was spent this month, and how much tops it up to its float. */
class PettyCashReport extends AccountingReport
{
    public static function key(): string
    {
        return 'petty-cash';
    }

    public function label(): string
    {
        return __('Petty Cash');
    }

    public function description(): string
    {
        return __('What each petty cash box holds, what was spent this month, and what tops it up to its float.');
    }

    public function docType(): string
    {
        return 'petty_cash_box';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user)];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id']];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('petty_cash_box'));
        $boxes = DB::table('petty_cash_boxes')->where(['company_id' => $company->id, 'is_enabled' => true])
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))->orderBy('box_name')->get();

        $rows = $boxes->map(function ($box) {
            $balance = PettyCashBoxController::balance((int) $box->account_id);
            $spent = bcadd((string) DB::table('petty_cash_vouchers')->where(['petty_cash_box_id' => $box->id, 'docstatus' => 1])
                ->where('posting_date', '>=', now()->startOfMonth()->toDateString())->sum('total'), '0', 3);
            $short = filled($box->float_amount) ? bcsub((string) $box->float_amount, $balance, 3) : null;

            return ['box' => $box->box_name, '_url' => EditDocument::getUrl(['doctype' => 'petty_cash_box', 'id' => $box->id]), 'custodian' => $box->custodian,
                'float' => $box->float_amount !== null ? (string) $box->float_amount : null, 'balance' => $balance, 'spent' => $spent,
                'top_up' => $short !== null && bccomp($short, '0', 3) > 0 ? $short : null];
        })->all();

        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) ($r[$key] ?? '0'), 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'box', 'label' => __('Box')],
                ['key' => 'custodian', 'label' => __('Custodian')],
                ['key' => 'float', 'label' => __('Float'), 'type' => 'currency'],
                ['key' => 'balance', 'label' => __('In the Box'), 'type' => 'currency'],
                ['key' => 'spent', 'label' => __('Spent This Month'), 'type' => 'currency'],
                ['key' => 'top_up', 'label' => __('To Top Up'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['box' => __('Total'), 'balance' => $sum('balance'), 'spent' => $sum('spent'), 'top_up' => $sum('top_up')],
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.__('As of :date', ['date' => now()->toDateString()]),
        );
    }
}
