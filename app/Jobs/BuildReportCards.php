<?php

namespace App\Jobs;

use App\Models\ReportFile;
use App\Models\ResultSetup;
use App\Services\ReportCardTemplateService;
use App\Services\ReportFileService;
use App\Services\ResultService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * A class's report cards, built on the `reports` queue (M12-07).
 *
 * Forty pages of PDF is not a web request's work. The school asks for it on
 * Results, this builds it, and the file waits behind a signed link.
 *
 * It reads the stored results, so a card built now says what the result said
 * when it was made - whatever has changed since.
 */
class BuildReportCards implements ShouldQueue
{
    use Queueable;

    /** A big class takes a while; this is a print job, not a page load. */
    public int $timeout = 600;

    /** One attempt: a half-built PDF is worse than a row that says why. */
    public int $tries = 1;

    public function __construct(public int $reportFileId) {}

    public function handle(ResultService $results, ReportFileService $files): void
    {
        // scope-exempt: the queue has no school in context; the row has one.
        $file = ReportFile::query()->withoutGlobalScopes()->find($this->reportFileId);

        if (! $file || ! $file->isWaiting()) {
            return;
        }

        $files->starting($file);

        $setup = ResultSetup::query()->withoutGlobalScopes()->find($file->params['setup'] ?? 0);
        $classId = (int) ($file->params['class'] ?? 0);
        $sectionId = ((int) ($file->params['section'] ?? 0)) ?: null;

        if (! $setup || ! $classId) {
            $files->failed($file, __('That result or class is gone.'));

            return;
        }

        $cards = $results->reportCards($setup, $classId, $sectionId);

        if ($cards === []) {
            $files->failed($file, __('Nobody in that class has a result.'));

            return;
        }

        // In the result's own design (M12-06).
        $pdf = app(ReportCardTemplateService::class)->pdf($cards);

        $files->store($file, $pdf->output(), count($cards));
    }

    /** The row carries the reason, so nobody has to read a log to find it. */
    public function failed(?Throwable $e): void
    {
        // scope-exempt: a failed job runs outside the school context.
        $file = ReportFile::query()->withoutGlobalScopes()->find($this->reportFileId);

        if ($file) {
            app(ReportFileService::class)->failed($file, $e?->getMessage() ?? __('The file could not be built.'));
        }
    }

    /** @return array<int, string> */
    public function tags(): array
    {
        return ['report-cards', 'file:'.$this->reportFileId];
    }
}
