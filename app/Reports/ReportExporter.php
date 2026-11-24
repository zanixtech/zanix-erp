<?php

namespace App\Reports;

use App\Models\Language;
use App\Printing\Money;
use Mpdf\Mpdf;

/** CSV (exact amounts, opens in Excel with Arabic and Kurdish intact) and PDF (amounts as shown, RTL aware). */
final class ReportExporter
{
    public function csv(ReportResult $result): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8
        fputcsv($out, array_column($result->columns, 'label'));
        foreach ([...$result->rows, ...($result->totals ? [$result->totals] : [])] as $row) {
            fputcsv($out, array_map(fn (array $c) => ($c === $result->columns[0] ? str_repeat('  ', (int) ($row['_indent'] ?? 0)) : '').($row[$c['key']] ?? ''), $result->columns));
        }
        rewind($out);

        return stream_get_contents($out);
    }

    public function pdf(Report $report, ReportResult $result, string $locale): string
    {
        $html = view('reports.pdf', ['report' => $report, 'result' => $result, 'cell' => fn (array $row, array $c) => self::cell($row, $c, $result)])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => $report->orientation(),
            'tempDir' => storage_path('app/mpdf'), 'autoScriptToLang' => true, 'autoLangToFont' => true, 'default_font' => 'dejavusans',
            'margin_top' => 10, 'margin_bottom' => 10, 'margin_left' => 10, 'margin_right' => 10,
        ]);
        $mpdf->SetDirectionality(Language::directionOf($locale));
        $mpdf->SetTitle($report->label());
        $mpdf->setFooter('{PAGENO} / {nbpg}');
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** A cell as shown: amounts with the currency's decimals and any real decimals beyond them, never rounded. */
    public static function cell(array $row, array $column, ReportResult $result): string
    {
        $value = $row[$column['key']] ?? null;
        if ($value === null || $value === '') {
            return '';
        }

        return ($column['type'] ?? 'text') === 'currency' ? Money::exact((string) $value, $result->decimals) : (string) $value;
    }
}
