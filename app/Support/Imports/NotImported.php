<?php

namespace App\Support\Imports;

use App\Support\Content\Words;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The "rows not imported" workbook every sheet import gives back (owner,
 * 2026-11-13): the same columns as the import's own sheet, in the same order
 * and with the same headings, holding each left-out row as the school typed
 * it - then one last column, "Why not imported", with the reason.
 *
 * The sheet carries the import's own sheet name, so the school fixes the rows
 * in this file and uploads it on the same page: every importer ignores the
 * "Why not imported" column (isReasonHeading()).
 *
 * Files a page keeps for its download button live on the private disk under
 * not-imported/, named by a random id only; they are swept after two days.
 */
final class NotImported
{
    /** The last column's heading, in plain English (shown through __()). */
    #[Words]
    public const HEADING = 'Why not imported';

    private const DIR = 'not-imported';

    private const DISK = 'local';

    /** How long a kept file stays, in seconds. */
    private const KEEP = 2 * 24 * 3600;

    /**
     * A row's reason: "Row 12: first problem; second problem". The row is
     * the line on the school's own sheet; null leaves it off.
     *
     * @param  string|list<string>  $reasons
     */
    public static function reason(?int $row, string|array $reasons): string
    {
        $parts = [];

        foreach ((array) $reasons as $reason) {
            foreach (preg_split('/\R/u', (string) $reason) ?: [] as $part) {
                $part = trim($part);

                if ($part !== '' && ! in_array($part, $parts, true)) {
                    $parts[] = $part;
                }
            }
        }

        // "A is wrong; B is wrong." - one full stop, at the end.
        $last = count($parts) - 1;
        $text = implode('; ', array_map(fn (string $part, int $i) => $i < $last ? (string) preg_replace('/\.$/u', '', $part) : $part, $parts, array_keys($parts)));

        return $row === null ? $text : __('Row :row: :reason', ['row' => $row, 'reason' => $text]);
    }

    /** Whether a heading is the "Why not imported" column - in English or in the school's wording. */
    public static function isReasonHeading(mixed $heading): bool
    {
        $text = Sheet::text($heading);

        if ($text === null) {
            return false;
        }

        $normal = Sheet::normal((string) preg_replace('/\s*\*+$/u', '', $text));

        return $normal === Sheet::normal(self::HEADING) || $normal === Sheet::normal(__(self::HEADING));
    }

    /**
     * Write the workbook: $headings as they were on the school's sheet (an
     * old "Why not imported" column dropped), each row's cells under them,
     * and the reason last.
     *
     * @param  list<string>  $headings  the sheet's own heading row
     * @param  iterable<array{0: list<mixed>, 1: string}>  $rows  [cells as typed, reason]
     */
    public static function write(string $target, string $sheetName, array $headings, iterable $rows): void
    {
        // A file that is itself a "not imported" file: its old reasons go.
        $keep = [];

        foreach (array_values($headings) as $position => $heading) {
            if (! self::isReasonHeading($heading)) {
                $keep[] = $position;
            }
        }

        $headings = array_values($headings);
        $own = array_map(fn (int $p) => (string) $headings[$p], $keep);

        $out = (function () use ($rows, $keep) {
            foreach ($rows as [$cells, $reason]) {
                $cells = array_values((array) $cells);

                yield [...array_map(fn (int $p) => self::cell($cells[$p] ?? null), $keep), $reason];
            }
        })();

        Sheet::writeBook($target, [[
            'name' => self::sheetName($sheetName),
            'headings' => [...$own, __(self::HEADING)],
            'rows' => $out,
            'widths' => [count($own) + 1 => 70],
        ]]);
    }

    /**
     * Write the workbook into the private disk for a page's download button.
     * Returns the file's id, for download().
     *
     * @param  list<string>  $headings
     * @param  iterable<array{0: list<mixed>, 1: string}>  $rows
     */
    public static function keep(string $sheetName, array $headings, iterable $rows): string
    {
        $disk = Storage::disk(self::DISK);
        $disk->makeDirectory(self::DIR);
        self::sweep();

        $id = Str::ulid()->toString();
        self::write($disk->path(self::DIR.'/'.$id.'.xlsx'), $sheetName, $headings, $rows);

        return $id;
    }

    /**
     * The workbook streamed straight to the browser, named
     * "<base>-not-imported-<date>.xlsx".
     *
     * @param  list<string>  $headings
     * @param  iterable<array{0: list<mixed>, 1: string}>  $rows
     */
    public static function stream(string $base, string $sheetName, array $headings, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(
            fn () => self::write('php://output', $sheetName, $headings, $rows),
            self::fileName($base),
            ['Content-Type' => Sheet::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }

    /** Whether a kept file is still there. */
    public static function exists(?string $id): bool
    {
        return $id !== null && preg_match('/^[0-9A-Za-z]{26}$/', $id) === 1
            && Storage::disk(self::DISK)->exists(self::DIR.'/'.$id.'.xlsx');
    }

    /**
     * A kept file as a download named "<base>-not-imported-<date>.xlsx", or
     * null when it is gone (swept, or never made).
     */
    public static function download(?string $id, string $base): ?BinaryFileResponse
    {
        if (! self::exists($id)) {
            return null;
        }

        return response()->download(
            Storage::disk(self::DISK)->path(self::DIR.'/'.$id.'.xlsx'),
            self::fileName($base),
            ['Content-Type' => Sheet::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }

    /** "students-not-imported-2026-11-13.xlsx" */
    public static function fileName(string $base): string
    {
        return (Str::slug($base) ?: 'sheet').'-not-imported-'.now()->format('Y-m-d').'.xlsx';
    }

    /**
     * A cell as it goes back on the sheet: as typed. Text that is a plain
     * number (2500, 12.5) goes back as a number, as Excel had it, so a
     * column of amounts still adds up; one with a leading zero, a space or
     * more digits than Excel keeps stays text.
     */
    private static function cell(mixed $value): string|int|float|null
    {
        if ($value === null || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        $text = (string) Sheet::text($value);

        if ($text === '') {
            return null;
        }

        if (preg_match('/^-?(0|[1-9]\d{0,14})$/', $text) === 1) {
            return (int) $text;
        }

        if (preg_match('/^-?(0|[1-9]\d{0,12})\.\d{1,2}$/', $text) === 1 && ! str_ends_with($text, '0')) {
            return (float) $text;
        }

        return $text;
    }

    /** Excel's limits on a sheet's name: 31 characters, none of []:*?/\ */
    private static function sheetName(string $name): string
    {
        $name = trim((string) preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $name));

        return mb_substr($name !== '' ? $name : 'Sheet1', 0, 31);
    }

    /** Kept files older than two days go. */
    private static function sweep(): void
    {
        $disk = Storage::disk(self::DISK);
        $before = time() - self::KEEP;

        foreach ($disk->files(self::DIR) as $file) {
            try {
                if ($disk->lastModified($file) < $before) {
                    $disk->delete($file);
                }
            } catch (\Throwable) {
                // A file another request just swept.
            }
        }
    }
}
