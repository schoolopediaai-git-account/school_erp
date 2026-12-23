<?php

namespace App\Support\Printing;

use DOMElement;
use Dompdf\Dompdf;
use Dompdf\Options;
use Throwable;

/**
 * Each section of a report made bigger, smaller or bold on its own, from
 * its print view (owner, 2026-12-06: "txt size increase individual section
 * ke basis pe ... font bold ka vi option").
 *
 * A section is the nearest element marked data-pv-section="Name" (a report
 * names its own: Student details, Subjects ...). Text outside any marked
 * section falls in one of four kept for every report: Headings (h1-h6),
 * Table headings (th), Table text (td) and Other text. The bar's script
 * finds sections the same way, so the screen and the PDF agree.
 *
 * A look is [name => ['size' => change in pt, 'bold' => bool]].
 */
final class PrintLook
{
    public const HEADINGS = 'Headings';

    public const TABLE_HEADINGS = 'Table headings';

    public const TABLE_TEXT = 'Table text';

    public const OTHER = 'Other text';

    /** The most sections one look may change. */
    public const MAX_SECTIONS = 40;

    /** The smallest and largest change, in pt. */
    public const MIN_SIZE = -10.0;

    public const MAX_SIZE = 20.0;

    /**
     * A look from what the bar or a saved setting gives: names up to 60
     * characters, sizes rounded to half a point within MIN_SIZE..MAX_SIZE.
     * A section left as designed (no size change, not bold) is dropped.
     *
     * @return array<string, array{size: float, bold: bool}>
     */
    public static function clean(mixed $look): array
    {
        if (is_string($look)) {
            try {
                $look = json_decode($look, true, 4, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return [];
            }
        }
        if (! is_array($look)) {
            return [];
        }

        $clean = [];
        foreach ($look as $name => $one) {
            $name = trim((string) $name);
            if ($name === '' || mb_strlen($name) > 60 || ! is_array($one) || count($clean) >= self::MAX_SECTIONS) {
                continue;
            }
            $size = is_numeric($one['size'] ?? null) ? round((float) $one['size'] * 2) / 2 : 0.0;
            $size = max(self::MIN_SIZE, min(self::MAX_SIZE, $size));
            $bold = filter_var($one['bold'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($size != 0.0 || $bold) {
                $clean[$name] = ['size' => $size, 'bold' => $bold];
            }
        }

        return $clean;
    }

    /** The section $el belongs to: its nearest named one, else the kept one its tag puts it in. */
    public static function sectionOf(DOMElement $el): string
    {
        for ($at = $el; $at instanceof DOMElement; $at = $at->parentNode) {
            if ($at->hasAttribute('data-pv-section')) {
                return trim($at->getAttribute('data-pv-section'));
            }
        }
        for ($at = $el; $at instanceof DOMElement; $at = $at->parentNode) {
            $tag = strtolower($at->tagName);
            if ($tag === 'th') {
                return self::TABLE_HEADINGS;
            }
            if ($tag === 'td') {
                return self::TABLE_TEXT;
            }
            if (preg_match('/^h[1-6]$/', $tag) === 1) {
                return self::HEADINGS;
            }
        }

        return self::OTHER;
    }

    /**
     * $html with the look written on each element of a changed section: its
     * own size as dompdf works it out, plus the change, and bold. dompdf
     * reads the styles once (no layout) to know each element's size.
     *
     * @param  array<string, array{size: float, bold: bool}>  $look
     */
    public static function apply(string $html, array $look, Options $options): string
    {
        if ($look === []) {
            return $html;
        }

        $dompdf = new Dompdf(clone $options);
        $dompdf->loadHtml($html);
        // The styles only, as render() starts: processHtml() is dompdf's own (private) first step.
        (fn () => $this->processHtml())->call($dompdf);
        $dompdf->getCss()->apply_styles($dompdf->getTree());

        $sizes = [];
        foreach ($dompdf->getTree() as $frame) {
            $node = $frame->get_node();
            if ($node instanceof DOMElement && ! in_array(strtolower($node->tagName), ['html', 'head', 'style', 'script', 'title', 'meta', 'link'], true)) {
                $sizes[] = [$node, (float) $frame->get_style()->font_size];
            }
        }

        foreach ($sizes as [$node, $pt]) {
            $one = $look[self::sectionOf($node)] ?? null;
            if ($one === null) {
                continue;
            }
            $add = '';
            if ($one['size'] != 0.0) {
                $add .= 'font-size: '.round(max(3, $pt + $one['size']), 2).'pt !important;';
            }
            if ($one['bold']) {
                $add .= 'font-weight: bold !important;';
            }
            $style = rtrim(trim($node->getAttribute('style')), ';');
            $node->setAttribute('style', ($style !== '' ? $style.'; ' : '').$add);
        }

        // dompdf's own marks on the page, made while reading it: the real render makes them again.
        foreach ($dompdf->getDom()->getElementsByTagName('*') as $el) {
            $el->removeAttribute('frame_id');
            $el->removeAttribute('_html_style_attribute');
        }

        return (string) $dompdf->getDom()->saveHTML();
    }
}
