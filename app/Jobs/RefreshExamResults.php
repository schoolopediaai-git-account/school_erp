<?php

namespace App\Jobs;

use App\Services\ExamReportService;
use App\Services\ReportFileService;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * The nightly rebuild of the exam read model (M12-08, PROJECT_PLAN 8.5), on
 * the `reports` queue: long timeout, low priority, nobody waiting on it.
 *
 * Making a result already refreshes its figures; this is the safety net that
 * puts them right if anything ever wrote results some other way (R-18).
 */
class RefreshExamResults implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(ReportFileService::QUEUE)->onConnection(WebQueueRunner::connection());
    }

    public function handle(ExamReportService $reports): void
    {
        $done = $reports->rebuild();

        Log::info('rpt_exam_results rebuilt', $done);
    }
}
