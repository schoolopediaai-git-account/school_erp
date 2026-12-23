<?php

namespace App\Support\Barcode;

/**
 * Code 128, drawn with GD as a small PNG - no barcode package. Every
 * barcode scanner reads Code 128 as typed text, so a search box takes a
 * scan exactly as it takes typing. Used by the library's book-number
 * stickers and by the identity cards (the ID card barcode is the library
 * card: the admission number or the employee code).
 *
 * A text of digits only is written in set C (two digits a symbol - half the
 * width, which matters on a 54 mm card); an odd last digit switches to set B.
 * Anything else printable in ASCII is set B. Other characters cannot be a
 * Code 128 barcode and give null.
 */
final class Code128
{
    /** Code 128 bar and space widths, values 0-106 (106 is the stop). */
    public const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    public const CODE_B = 100;

    public const START_B = 104;

    public const START_C = 105;

    public const STOP = 106;

    /** Light modules either side - the quiet zone a scanner needs. */
    public const QUIET = 10;

    /**
     * The symbol values of a text: start, the data, the check value and the
     * stop. Null for a text Code 128 cannot hold.
     *
     * @return list<int>|null
     */
    public static function values(string $text): ?array
    {
        if ($text === '' || preg_match('/^[\x20-\x7E]+$/', $text) !== 1) {
            return null;
        }

        $data = preg_match('/^\d{2,}$/', $text) === 1 ? self::setC($text) : self::setB($text);
        $sum = $data[0];

        foreach (array_slice($data, 1) as $i => $value) {
            $sum += ($i + 1) * $value;
        }

        return [...$data, $sum % 103, self::STOP];
    }

    /**
     * The bars as module widths, bar first: "2112..." - what the PNG is
     * drawn from, and what a test can decode. No quiet zone.
     */
    public static function modules(string $text): ?string
    {
        $values = self::values($text);

        return $values === null ? null : implode('', array_map(fn (int $v) => self::PATTERNS[$v], $values));
    }

    /** Modules across the whole barcode, quiet zones included. */
    public static function width(string $text): ?int
    {
        $modules = self::modules($text);

        return $modules === null ? null : array_sum(array_map('intval', str_split($modules))) + 2 * self::QUIET;
    }

    /** The barcode as a data: URI PNG, quiet zones included; null when the text cannot be one. */
    public static function png(string $text, int $moduleWidth = 2, int $height = 40): ?string
    {
        $modules = self::modules($text);

        if ($modules === null || ! function_exists('imagecreate')) {
            return null;
        }

        $quiet = self::QUIET * $moduleWidth;
        $width = array_sum(array_map('intval', str_split($modules))) * $moduleWidth + 2 * $quiet;
        $image = imagecreate(max(1, $width), max(1, $height));

        if ($image === false) {
            return null;
        }

        $white = (int) imagecolorallocate($image, 255, 255, 255);
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        imagefill($image, 0, 0, $white);

        $x = $quiet;

        foreach (str_split($modules) as $i => $w) {
            $w = (int) $w * $moduleWidth;

            if ($i % 2 === 0) {
                imagefilledrectangle($image, $x, 0, $x + $w - 1, $height - 1, $black);
            }

            $x += $w;
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /** @return list<int> start B and the characters */
    private static function setB(string $text): array
    {
        return [self::START_B, ...array_map(fn (string $c) => ord($c) - 32, str_split($text))];
    }

    /** @return list<int> start C, the digit pairs, and an odd last digit in set B */
    private static function setC(string $digits): array
    {
        $values = [self::START_C];

        foreach (str_split(substr($digits, 0, intdiv(strlen($digits), 2) * 2), 2) as $pair) {
            $values[] = (int) $pair;
        }

        if (strlen($digits) % 2 === 1) {
            $values[] = self::CODE_B;
            $values[] = ord(substr($digits, -1)) - 32;
        }

        return $values;
    }
}
