<?php

namespace App\Livewire\Reports\Concerns;

use App\Support\Imports\Sheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A report on screen, as an Excel workbook the office can open. It was a CSV
 * until 2026-11-21. A CSV cannot carry a picture, and the school's print header
 * (Settings → School details) goes at the top of every report export
 * (Sheet::download(letterhead: true)). The builders still hand over
 * "x.csv" names; the file goes out as "x.xlsx".
 */
trait DownloadsCsv
{
    /** @param  array{0: string, 1: list<string>, 2: list<list<mixed>>}  $csv  file name, heading, lines */
    protected function csv(array $csv): StreamedResponse
    {
        [$file, $head, $lines] = $csv;
        $file = preg_replace('/\.csv$/i', '', $file).'.xlsx';

        return Sheet::download($file, __('Attendance'), $head, $lines, letterhead: true);
    }
}
