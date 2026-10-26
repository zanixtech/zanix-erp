<?php

namespace App\Inventory;

use App\Metadata\DataTranslations;
use App\Models\DocType;
use App\Models\Language;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\DB;
use Mpdf\Mpdf;

/**
 * Barcode labels (spec §4.6, §6.2): item name in any language, item code and
 * barcode, on thermal roll labels or an A4 sheet. Price labels follow when
 * items have prices (Selling).
 */
class Labels
{
    public const SIZES = ['roll-50x25' => '50 × 25 mm (roll)', 'roll-38x25' => '38 × 25 mm (roll)', 'a4-3x8' => 'A4 sheet, 3 × 8 (70 × 37 mm)'];

    /** Most labels in one PDF, so a typo can't make a million pages. */
    public const MAX = 2000;

    /** @param  list<array{0: int, 1: int}>  $lines  [item id, how many labels] */
    public function pdf(array $lines, string $size, string $locale): string
    {
        $labels = [];
        foreach ($lines as [$itemId, $count]) {
            $label = $this->label($itemId, $locale);
            for ($i = 0; $i < $count && count($labels) < self::MAX; $i++) {
                $labels[] = $label;
            }
        }

        $rtl = Language::directionOf($locale) === 'rtl';
        $sheet = $size === 'a4-3x8';
        [$width, $height] = match ($size) {
            'roll-38x25' => [38, 25],
            default => [50, 25],
        };

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'tempDir' => storage_path('app/mpdf'), 'autoScriptToLang' => true, 'autoLangToFont' => true, 'default_font' => 'dejavusans',
            'format' => $sheet ? 'A4' : [$height, $width], 'orientation' => $sheet ? 'P' : 'L',
            'margin_left' => $sheet ? 0 : 1.5, 'margin_right' => $sheet ? 0 : 1.5, 'margin_top' => $sheet ? 0 : 1.5, 'margin_bottom' => 0, 'margin_header' => 0, 'margin_footer' => 0,
        ]);
        $mpdf->SetDirectionality($rtl ? 'rtl' : 'ltr');
        $mpdf->SetTitle(__('Labels'));
        $mpdf->WriteHTML(view('labels.labels', ['labels' => $labels, 'sheet' => $sheet, 'width' => $width, 'height' => $height, 'rtl' => $rtl])->render());

        return $mpdf->Output('', 'S');
    }

    /** @return array{name: string, code: string, barcode: string, type: string} */
    private function label(int $itemId, string $locale): array
    {
        $item = DocType::named('item')->newDocumentQuery()->findOrFail($itemId);
        $barcode = DB::table('item_barcodes')->where(['parent_type' => 'item', 'parent_id' => $itemId])->orderBy('idx')->first();
        $code = $barcode?->barcode ?? $item->name;

        return [
            'name' => (string) app(DataTranslations::class)->value(DocType::named('item'), $item, 'item_name', $locale),
            'code' => $item->name,
            'barcode' => $code,
            'type' => self::isEan13($code) ? 'EAN13' : 'C128B',
        ];
    }

    /** A 13-digit code with a correct check digit. */
    public static function isEan13(string $code): bool
    {
        if (! preg_match('/^\d{13}$/', $code)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $code[$i] * ($i % 2 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) $code[12];
    }

    /** The questions the Print labels buttons ask. */
    public static function form(bool $withQuantity): array
    {
        return array_values(array_filter([
            $withQuantity ? TextInput::make('count')->label(__('How many labels'))->integer()->minValue(1)->maxValue(self::MAX)->default(1)->required() : null,
            Select::make('size')->label(__('Label size'))->options(array_map(fn ($l) => __($l), self::SIZES))->default('roll-50x25')->required()->selectablePlaceholder(false),
            Select::make('lang')->label(__('Print language'))->options(fn () => Language::enabled()->pluck('native_name', 'code')->all())->default(app()->getLocale())->required()->selectablePlaceholder(false),
        ]));
    }

    /** @param  list<array{0: int, 1: int}>  $lines */
    public static function url(array $lines, array $data): string
    {
        return route('zanix.labels', ['items' => implode(',', array_map(fn ($l) => $l[0].':'.$l[1], $lines)),
            'size' => $data['size'] ?? 'roll-50x25', 'lang' => $data['lang'] ?? app()->getLocale()]);
    }
}
