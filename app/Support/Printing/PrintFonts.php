<?php

namespace App\Support\Printing;

use Dompdf\Dompdf;

/**
 * The ERP's two fonts for its PDFs (owner, 2026-12-04: "max 2 font", the
 * same standard Google fonts on screen and in print): Noto Sans for reading,
 * Poppins for headings. The files are in public/fonts, so a print never
 * depends on the server's own fonts; both have the rupee sign.
 *
 * dompdf knows two weights, normal and bold: Poppins' bold is its SemiBold,
 * the weight the screens use for headings.
 */
class PrintFonts
{
    /** The folder with the two fonts and their list (installed-fonts.json). */
    public static function dir(): string
    {
        return public_path('fonts');
    }

    /**
     * The two fonts on a dompdf, embedded as subsets (only the letters used).
     * dompdf reads its own font list from the folder given, so nothing is
     * written to storage/ (a live host's update leaves storage alone); the
     * bundled DejaVu fonts stay known as before.
     */
    public static function register(Dompdf $dompdf): Dompdf
    {
        $options = $dompdf->getOptions();
        $options->setIsFontSubsettingEnabled(true);
        $options->setFontDir(self::dir());
        $options->setFontCache(self::dir());

        $metrics = $dompdf->getFontMetrics();
        $metrics->setOptions($options);
        $metrics->loadFontFamilies();

        return $dompdf;
    }
}
