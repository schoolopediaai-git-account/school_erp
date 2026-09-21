<?php

namespace App\Livewire\Reports\Concerns;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** A report on screen, as a CSV the office can open in a spreadsheet. */
trait DownloadsCsv
{
    /** @param  array{0: string, 1: list<string>, 2: list<list<mixed>>}  $csv  file name, heading, lines */
    protected function csv(array $csv): StreamedResponse
    {
        [$file, $head, $lines] = $csv;

        return response()->streamDownload(function () use ($head, $lines) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $head);

            foreach ($lines as $line) {
                fputcsv($out, $line);
            }

            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
