<?php

namespace App\Support\Printing;

use App\Support\Imports\Sheet;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Download Excel" on a report's printable view (PrintablePdf::printView):
 * the report's own page, read back into a workbook - its title lines one a
 * row, its tables cell for cell, merged where the page spans columns or
 * rows. A report printed a page a sheet (.page) gets a worksheet a page.
 */
class HtmlTableExcel
{
    private const BLOCKS = ['div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'span', 'strong', 'b', 'li'];

    public static function download(string $html, string $fileName): StreamedResponse
    {
        $sheets = self::read($html);

        // The school's uploaded print header over each sheet, centred (Sheet::report()).
        return Sheet::downloadReport($fileName, fn (string $file, int $top) => self::write($file, $sheets, $top));
    }

    /**
     * The worksheets: rows of [text, bold] cells, and the merges.
     *
     * @return list<array{rows: list<list<array{0: string, 1: bool}>>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, width: int, boxed: array<int, true>}>
     */
    public static function read(string $html): array
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);
        $pages = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " page ")]');
        $roots = $pages !== false && $pages->length > 0 ? iterator_to_array($pages) : [$dom->getElementsByTagName('body')->item(0) ?? $dom];

        $sheets = [];
        foreach ($roots as $root) {
            $sheet = ['rows' => [], 'merges' => [], 'width' => 1, 'boxed' => []];
            self::walk($root, $sheet);
            if ($sheet['rows'] !== []) {
                $sheets[] = $sheet;
            }
        }

        return $sheets !== [] ? $sheets : [['rows' => [], 'merges' => [], 'width' => 1, 'boxed' => []]];
    }

    /** @param array{rows: list<list<array{0: string, 1: bool}>>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, width: int, boxed: array<int, true>} $sheet */
    private static function walk(DOMNode $node, array &$sheet): void
    {
        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'head', 'img', 'svg'], true)) {
                continue;
            }
            // The page's letterhead: the Excel file has the school's own picture instead.
            if (preg_match('/(print-header-image|letterhead)/', $child->getAttribute('class')) === 1) {
                continue;
            }
            if ($tag === 'table') {
                self::table($child, $sheet);

                continue;
            }
            if (in_array($tag, self::BLOCKS, true) && $child->getElementsByTagName('table')->length === 0
                && ! self::hasBlock($child)) {
                $text = self::text($child);
                if ($text !== '') {
                    $sheet['rows'][] = [[$text, true]];
                }

                continue;
            }
            self::walk($child, $sheet);
        }
    }

    private static function hasBlock(DOMElement $el): bool
    {
        foreach ($el->getElementsByTagName('*') as $inner) {
            if (in_array(strtolower($inner->tagName), ['div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array{rows: list<list<array{0: string, 1: bool}>>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, width: int, boxed: array<int, true>} $sheet */
    private static function table(DOMElement $table, array &$sheet): void
    {
        $top = count($sheet['rows']);
        $grid = [];

        $r = 0;
        foreach (self::rowsOf($table) as $tr) {
            $c = 0;
            foreach ($tr->childNodes as $cell) {
                if (! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                while (isset($grid[$r][$c])) {
                    $c++;
                }
                $span = max(1, (int) $cell->getAttribute('colspan'));
                $down = max(1, (int) $cell->getAttribute('rowspan'));
                for ($i = 0; $i < $down; $i++) {
                    for ($j = 0; $j < $span; $j++) {
                        $grid[$r + $i][$c + $j] = ['', false];
                    }
                }
                $grid[$r][$c] = [self::text($cell), strtolower($cell->tagName) === 'th'];
                if ($span > 1 || $down > 1) {
                    $sheet['merges'][] = [$c, $top + $r + 1, $c + $span - 1, $top + $r + $down];
                }
                $c += $span;
            }
            $r++;
        }

        if ($grid === []) {
            return;
        }
        ksort($grid);
        foreach ($grid as $cells) {
            $sheet['boxed'][count($sheet['rows'])] = true;
            $width = max(array_keys($cells)) + 1;
            $row = [];
            for ($i = 0; $i < $width; $i++) {
                $row[] = $cells[$i] ?? ['', false];
            }
            $sheet['width'] = max($sheet['width'], $width);
            $sheet['rows'][] = $row;
        }
        // A blank row between one table and what follows.
        $sheet['rows'][] = [];
    }

    /** @return list<DOMElement> the table's own rows, not a nested table's */
    private static function rowsOf(DOMElement $table): array
    {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $tr) {
                    if ($tr instanceof DOMElement && strtolower($tr->tagName) === 'tr') {
                        $rows[] = $tr;
                    }
                }
            }
        }

        return $rows;
    }

    private static function text(DOMNode $node): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $node->textContent)));
    }

    /** @param list<array{rows: list<list<array{0: string, 1: bool}>>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, width: int, boxed: array<int, true>}> $sheets */
    private static function write(string $target, array $sheets, int $top = 0): void
    {
        $options = new Options;
        foreach ($sheets as $s => $sheet) {
            foreach ($sheet['merges'] as [$c1, $r1, $c2, $r2]) {
                $options->mergeCells($c1, $r1 + $top, $c2, $r2 + $top, $s);
            }
        }

        $writer = new Writer($options);
        $writer->openToFile($target);
        $bold = (new Style)->setFontBold();

        foreach ($sheets as $s => $sheet) {
            if ($s > 0) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $writer->getCurrentSheet()->setName(count($sheets) > 1 ? 'Page '.($s + 1) : 'Report');
            for ($i = 0; $i < $top; $i++) {
                $writer->addRow(new Row([]));
            }

            // Table cells boxed; the title lines above them not.
            foreach ($sheet['rows'] as $r => $row) {
                $writer->addRow(new Row(array_map(
                    fn (array $cell) => Cell::fromValue(self::value($cell[0]), $cell[1] ? $bold : null),
                    $row,
                ), isset($sheet['boxed'][$r]) ? Sheet::border() : null));
            }
        }

        $writer->close();
    }

    /** A plain number stays a number, so the sheet can add it up. */
    private static function value(string $text): string|int|float
    {
        if (preg_match('/^-?\d{1,15}$/', $text) === 1 && ($text === '0' || ! str_starts_with(ltrim($text, '-'), '0'))) {
            return (int) $text;
        }
        if (preg_match('/^-?\d{1,12}\.\d{1,4}$/', $text) === 1) {
            return (float) $text;
        }

        return $text;
    }
}
