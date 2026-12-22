<?php

namespace App\Reports;

use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Reports\Accounting\AssetRegisterReport;
use App\Reports\Accounting\BalanceSheetReport;
use App\Reports\Accounting\BankReconciliationReport;
use App\Reports\Accounting\BudgetVarianceReport;
use App\Reports\Accounting\GeneralLedgerReport;
use App\Reports\Accounting\IncomeStatementReport;
use App\Reports\Accounting\IraqiStatementsReport;
use App\Reports\Accounting\PettyCashReport;
use App\Reports\Accounting\TrialBalanceReport;
use App\Reports\Crm\CrmReport;
use App\Reports\Pos\PosReviewReport;
use App\Reports\Pos\PosShiftsReport;
use App\Reports\Selling\AccountsPayableReport;
use App\Reports\Selling\AccountsReceivableReport;
use App\Reports\Selling\CustomerLedgerSummaryReport;
use App\Reports\Selling\CustomerStatementReport;
use App\Reports\Selling\FreeItemsReport;
use App\Reports\Selling\LatePayersReport;
use App\Reports\Selling\LinkedPartyBalanceReport;
use App\Reports\Selling\LoyaltyReport;
use App\Reports\Selling\ReferralReport;
use App\Reports\Selling\SalesAndDiscountsReport;
use App\Reports\Selling\SalesByTerritoryReport;
use App\Reports\Selling\SalesCommissionReport;
use App\Reports\Selling\VanSalesReport;
use App\Reports\Stock\BatchBalanceReport;
use App\Reports\Stock\GoodsInTransitReport;
use App\Reports\Stock\StockBalanceReport;
use App\Reports\Stock\StockLedgerReport;

/** The fixed reports, in menu order. */
final class ReportRegistry
{
    /** @var list<class-string<Report>> */
    private const REPORTS = [
        GeneralLedgerReport::class,
        TrialBalanceReport::class,
        BalanceSheetReport::class,
        IncomeStatementReport::class,
        IraqiStatementsReport::class,
        BudgetVarianceReport::class,
        BankReconciliationReport::class,
        PettyCashReport::class,
        AssetRegisterReport::class,
        AccountsReceivableReport::class,
        AccountsPayableReport::class,
        CustomerLedgerSummaryReport::class,
        CustomerStatementReport::class,
        SalesAndDiscountsReport::class,
        FreeItemsReport::class,
        LinkedPartyBalanceReport::class,
        ReferralReport::class,
        LatePayersReport::class,
        VanSalesReport::class,
        SalesByTerritoryReport::class,
        SalesCommissionReport::class,
        LoyaltyReport::class,
        PosShiftsReport::class,
        PosReviewReport::class,
        CrmReport::class,
        StockBalanceReport::class,
        StockLedgerReport::class,
        GoodsInTransitReport::class,
        BatchBalanceReport::class,
    ];

    /** @return array<string, Report> key => report */
    public static function all(): array
    {
        return collect(self::REPORTS)->mapWithKeys(fn (string $class) => [$class::key() => app($class)])->all();
    }

    public static function find(string $key): ?Report
    {
        return self::all()[$key] ?? null;
    }

    public static function canOpen(?User $user, Report $report): bool
    {
        $docType = DocType::query()->where('name', $report->docType())->first();

        return $user instanceof User && $docType && app(Permissions::class)->can($user, $docType, PermissionType::Read);
    }
}
