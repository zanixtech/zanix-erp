<?php

namespace App\Support;

/**
 * Code 128 (set B) as inline SVG, for barcodes printed from the browser, such
 * as the sale number on a POS receipt (spec §6.4). Set B covers printable
 * ASCII, which document numbers use.
 */
final class Code128
{
    /** Bar and space widths of each symbol value 0–106 (103–105 start A/B/C, 106 stop). */
    private const PATTERNS = ['212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132', '221231', '213212', '223112',
        '312131', '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321', '232121', '111323', '131123', '131321',
        '112313', '132113', '132311', '211313', '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121',
        '211331', '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111', '314111', '221411',
        '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114', '122411', '142112', '142211',
        '241211', '221114', '413111', '241112', '134111', '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112',
        '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141', '114131',
        '311141', '411131', '211412', '211214', '211232', '2331112'];

    /** @return list<int> symbol values: start B, the text, checksum, stop */
    public static function values(string $text): array
    {
        $values = [104];
        foreach (str_split($text) as $char) {
            $code = ord($char);
            if ($code < 32 || $code > 127) {
                throw new \InvalidArgumentException("Code 128 set B can't encode \"{$char}\".");
            }
            $values[] = $code - 32;
        }
        $sum = $values[0];
        foreach (array_slice($values, 1) as $i => $value) {
            $sum += $value * ($i + 1);
        }

        return [...$values, $sum % 103, 106];
    }

    public static function svg(string $text, int $height = 48, float $module = 1.6): string
    {
        $x = 10; // quiet zone, in modules
        $bars = '';
        foreach (self::values($text) as $value) {
            foreach (str_split(self::PATTERNS[$value]) as $i => $width) {
                if ($i % 2 === 0) {
                    $bars .= '<rect x="'.$x.'" y="0" width="'.$width.'" height="'.$height.'"/>';
                }
                $x += (int) $width;
            }
        }
        $total = $x + 10;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' '.$height.'" width="'.($total * $module).'" height="'.$height.'" shape-rendering="crispEdges" role="img" aria-label="'.e($text).'"><g fill="#000">'.$bars.'</g></svg>';
    }
}
