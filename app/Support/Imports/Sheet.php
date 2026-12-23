<?php

namespace App\Support\Imports;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options as WriterOptions;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An Excel sheet, both ways: written out (an export, a blank template, a
 * "Not imported" workbook) and read back a cell at a time.
 *
 * Shared by every register that exports and imports - students, staff - so a
 * date, a Yes/No, an amount or a mobile number reads the same everywhere, and
 * every workbook has the same bold, frozen header row.
 */
final class Sheet
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** What a required column's heading ends in - dropped again when the sheet is read back. */
    public const REQUIRED_MARK = ' *';

    /**
     * A workbook streamed to the browser: the header row, bold and frozen,
     * then the rows as they come - a register of thousands is never held in
     * memory. The headings at $required's positions are marked as required.
     *
     * $letterhead puts the school's print header above it (report()): for a
     * report someone reads or prints - never for a sheet that is filled in
     * and imported back.
     *
     * @param  list<string>  $headings
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<int>  $required  positions of the columns the admission form insists on
     */
    public static function download(string $fileName, string $sheetName, array $headings, iterable $rows = [], array $required = [], bool $letterhead = false): StreamedResponse
    {
        return response()->streamDownload(
            fn () => self::write('php://output', $sheetName, $headings, $rows, $required, $letterhead),
            $fileName,
            ['Content-Type' => self::MIME],
        );
    }

    /**
     * @param  list<string>  $headings
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<int>  $required  positions of the columns the admission form insists on
     */
    public static function write(string $target, string $sheetName, array $headings, iterable $rows = [], array $required = [], bool $letterhead = false): void
    {
        $writeTo = function (string $file, int $top) use ($sheetName, $headings, $rows, $required): void {
            $options = new WriterOptions;
            // Wide enough to read without dragging every column open.
            $options->setColumnWidthForRange(18, 1, max(count($headings), 1));

            $writer = new Writer($options);
            $writer->openToFile($file);
            // The header stays in view while scrolling down the register.
            $writer->getCurrentSheet()->setName($sheetName)->setSheetView((new SheetView)->setFreezeRow(2 + $top));
            self::leaveRoom($writer, $top);
            $writer->addRow(self::headingRow($headings, $required));

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row, self::border()));
            }

            $writer->close();
        };

        $letterhead ? self::report($target, $writeTo) : $writeTo($target, 0);
    }

    /**
     * A thin border on every side of a cell. Every table in every Excel file
     * the ERP gives out has it, heading and rows (owner, 2026-12-04); a
     * cell's own style (bold, colour) keeps it too, as a row's style.
     */
    public static function border(?Style $style = null): Style
    {
        $part = fn (string $side) => new BorderPart($side, '808080', Border::WIDTH_THIN, Border::STYLE_SOLID);

        return ($style ?? new Style)->setBorder(new Border($part(Border::LEFT), $part(Border::RIGHT), $part(Border::TOP), $part(Border::BOTTOM)));
    }

    /**
     * A table row with borders: $cells are values or ready cells; $style
     * (bold, say) goes on the values.
     *
     * @param  list<mixed>  $cells
     */
    public static function boxedRow(array $cells, ?Style $style = null): Row
    {
        return new Row(array_map(
            fn ($cell) => $cell instanceof Cell ? $cell : Cell::fromValue($cell, $style),
            array_values($cells),
        ), self::border());
    }

    /**
     * A workbook of several sheets, each with its own bold, frozen header
     * row. $widths sets a column wider than the usual 18 (position from 1).
     *
     * $required marks headings as required, as download() does (positions from 0).
     * $letterhead puts the school's print header above every sheet (report()).
     *
     * @param  list<array{name: string, headings: list<string>, rows: iterable<list<string|int|float|null>>, widths?: array<int, float>, required?: list<int>}>  $sheets
     */
    public static function writeBook(string $target, array $sheets, bool $letterhead = false): void
    {
        $writeTo = function (string $file, int $top) use ($sheets): void {
            $writer = new Writer(new WriterOptions);
            $writer->openToFile($file);

            foreach ($sheets as $index => $spec) {
                $sheet = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName($spec['name'])->setSheetView((new SheetView)->setFreezeRow(2 + $top));
                // One width per column - overlapping ranges make Excel "repair" the file.
                foreach (range(1, max(count($spec['headings']), 1)) as $column) {
                    $sheet->setColumnWidth($spec['widths'][$column] ?? 18, $column);
                }

                self::leaveRoom($writer, $top);
                $writer->addRow(self::headingRow($spec['headings'], $spec['required'] ?? []));

                foreach ($spec['rows'] as $row) {
                    $writer->addRow(Row::fromValues($row, self::border()));
                }
            }

            $writer->close();
        };

        $letterhead ? self::report($target, $writeTo) : $writeTo($target, 0);
    }

    /**
     * A report workbook with the school's print header (Settings → School
     * details) at the top of every sheet - the uploaded picture itself.
     *
     * $write writes the workbook to the file it is given. $top is how many
     * rows it must leave blank at the top of EVERY sheet before its own
     * first row (and how far its frozen rows move down): 0 when the school
     * has no print header - the workbook is then written straight to
     * $target, exactly as without this - else SheetLetterhead::ROWS, and
     * the picture is added over those rows once the workbook is written.
     *
     * For reports only: a template, a "rows not imported" workbook or a
     * register that is imported back must keep its heading on the first row.
     *
     * @param  \Closure(string $file, int $top): void  $write
     */
    public static function report(string $target, \Closure $write): void
    {
        $letterhead = SheetLetterhead::current();

        if ($letterhead === null) {
            $write($target, 0);

            return;
        }

        $file = (string) tempnam(sys_get_temp_dir(), 'rpt');

        try {
            $write($file, SheetLetterhead::ROWS);
            $letterhead->stamp($file);

            $in = fopen($file, 'rb');
            $out = fopen($target, 'wb');

            if ($in === false || $out === false) {
                throw new \RuntimeException('The Excel report could not be written.');
            }

            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        } finally {
            @unlink($file);
        }
    }

    /**
     * report() streamed to the browser as $fileName.
     *
     * @param  \Closure(string $file, int $top): void  $write
     */
    public static function downloadReport(string $fileName, \Closure $write): StreamedResponse
    {
        return response()->streamDownload(fn () => self::report('php://output', $write), $fileName, ['Content-Type' => self::MIME]);
    }

    /** $top blank rows - room for the letterhead (report()). */
    private static function leaveRoom(Writer $writer, int $top): void
    {
        for ($i = 0; $i < $top; $i++) {
            $writer->addRow(new Row([]));
        }
    }

    /**
     * The header row, bold. A required column's heading is red with a " *",
     * so whoever fills the sheet sees at a glance what a student cannot be
     * admitted without. The mark is only a hint: columnsOf() reads the heading
     * with or without it.
     *
     * @param  list<string>  $headings
     * @param  list<int>  $required
     */
    private static function headingRow(array $headings, array $required): Row
    {
        $plain = (new Style)->setFontBold();
        $marked = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('C62828');

        return new Row(array_map(
            fn (int $position, string $heading) => in_array($position, $required, true)
                ? Cell::fromValue($heading.self::REQUIRED_MARK, $marked)
                : Cell::fromValue($heading, $plain),
            array_keys($headings),
            $headings,
        ), self::border());
    }

    /**
     * Every row of the first sheet - or of the sheet named $sheetName, its
     * name compared case and spacing ignored - the heading row as 0. Empty
     * rows are kept so a row's number here is its line on the sheet less one.
     * A workbook without that sheet yields nothing.
     *
     * @return \Generator<int, list<mixed>>
     */
    public static function rows(string $file, ?string $sheetName = null): \Generator
    {
        if (str_ends_with(strtolower($file), '.csv')) {
            $options = new CsvOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new CsvReader($options);
        } else {
            $options = new XlsxOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new XlsxReader($options);
        }

        $reader->open($file);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if ($sheetName !== null && self::normal($sheet->getName()) !== self::normal($sheetName)) {
                    continue;
                }

                $number = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    yield $number++ => $row->toArray();
                }

                break;
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * Which export column each position on the sheet is, by its heading -
     * the school's wording or the plain English, case and spacing ignored.
     * The first of two columns with the same heading is the one read.
     *
     * @param  list<mixed>  $cells  the heading row
     * @param  list<string>  $labels  the export's headings in plain English
     * @param  list<string>  $translated  the same headings in the school's wording
     * @return array<int, string> position => English heading
     */
    public static function columnsOf(array $cells, array $labels, array $translated): array
    {
        $known = [];

        foreach ($labels as $i => $label) {
            $known[self::normal($label)] = $label;
            $known[self::normal($translated[$i] ?? $label)] ??= $label;
        }

        $columns = [];

        foreach ($cells as $position => $cell) {
            // A required column's heading carries a "*" (headingRow()).
            $heading = (string) preg_replace('/\s*\*+$/u', '', (string) self::text($cell));
            $label = $known[self::normal($heading)] ?? null;

            if ($label !== null && ! in_array($label, $columns, true)) {
                $columns[$position] = $label;
            }
        }

        return $columns;
    }

    /** @param list<mixed> $cells */
    public static function isBlankRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (self::text($cell) !== null) {
                return false;
            }
        }

        return true;
    }

    /** A cell as the text a person sees in it; null when blank. */
    public static function text(mixed $cell): ?string
    {
        if ($cell === null) {
            return null;
        }

        if ($cell instanceof DateTimeInterface) {
            return $cell->format('d/m/Y');
        }

        if (is_bool($cell)) {
            return $cell ? '1' : '0';
        }

        // A number Excel holds as a number - a mobile, a PIN, a roll number -
        // comes back as a float; 9804349062.0 is written 9804349062.
        if (is_float($cell)) {
            return floor($cell) === $cell && abs($cell) < 1e15 ? sprintf('%.0f', $cell) : (string) $cell;
        }

        if (! is_scalar($cell)) {
            return null;
        }

        $text = (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $cell);

        return $text === '' ? null : $text;
    }

    /** Lower case, single spaces: how headings and list values are compared. */
    public static function normal(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text)));
    }

    /**
     * A date as Y-m-d, or null when the cell is not one. Excel's own date
     * cells, its day numbers, and dd/mm/yyyy, dd-mm-yyyy or yyyy-mm-dd typed
     * as text.
     */
    public static function date(mixed $cell): ?string
    {
        if ($cell instanceof DateTimeInterface) {
            return $cell->format('Y-m-d');
        }

        // A date cell whose format was lost: Excel counts days from 30/12/1899.
        if ((is_int($cell) || is_float($cell)) && $cell >= 1 && $cell < 2958466) {
            return CarbonImmutable::create(1899, 12, 30)->addDays((int) $cell)->toDateString();
        }

        $text = (string) self::text($cell);

        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/', $text, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** Yes / No / Y / N / 1 / 0 / true / false - null for anything else. */
    public static function flag(mixed $cell): ?bool
    {
        if (is_bool($cell)) {
            return $cell;
        }

        $value = self::normal((string) self::text($cell));

        return match (true) {
            in_array($value, ['yes', 'y', '1', 'true', mb_strtolower(__('Yes'))], true) => true,
            in_array($value, ['no', 'n', '0', 'false', mb_strtolower(__('No'))], true) => false,
            default => null,
        };
    }

    /** An amount: ₹, commas and spaces allowed; null when it is not one. */
    public static function money(mixed $cell): ?string
    {
        if (is_int($cell) || is_float($cell)) {
            return $cell >= 0 && $cell < 1e10 ? number_format((float) $cell, 2, '.', '') : null;
        }

        $text = (string) preg_replace('/[₹,\s]|^rs\.?/iu', '', (string) self::text($cell));

        return is_numeric($text) && (float) $text >= 0 && (float) $text < 1e10 ? number_format((float) $text, 2, '.', '') : null;
    }

    /**
     * A number from $min to $max with at most $decimals places after the
     * point, as a string; null when the cell is not one.
     */
    public static function number(mixed $cell, float $min, float $max, int $decimals = 0): ?string
    {
        $text = is_int($cell) || is_float($cell)
            ? (string) $cell
            : (string) preg_replace('/[,\s]/u', '', (string) self::text($cell));

        if (! is_numeric($text) || (float) $text < $min || (float) $text > $max) {
            return null;
        }

        $rounded = round((float) $text, $decimals);

        // 2.25 years is not 2.3 - a value that does not fit is refused, not changed.
        if (abs($rounded - (float) $text) > 1e-9) {
            return null;
        }

        return number_format($rounded, $decimals, '.', '');
    }

    /**
     * A mobile as the forms store it - ten digits - when the cell has at
     * least ten (+91 98043 49062 is 9804349062). Anything shorter is kept as
     * typed.
     */
    public static function mobile(string $value): string
    {
        $digits = (string) preg_replace('/\D/', '', $value);

        return strlen($digits) >= 10 ? substr($digits, -10) : $value;
    }
}
