<?php

use App\Jobs\RefreshExamResults;
use App\Services\ExamReportService;
use App\Services\ReportFileService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| The school's hosting has cron and nothing else - no supervisor, no daemon
| (docs/DEPLOY.md). So the one cron entry that runs `schedule:run` every
| minute is what drains the queues too: a worker that starts, empties what is
| waiting, and stops well inside the minute.
*/
Schedule::command('queue:work --queue='.ReportFileService::QUEUE.',default --stop-when-empty --max-time=50 --tries=1')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// The same rebuild by hand: after a deploy, or when a number looks wrong.
Artisan::command('exams:rebuild-summary', function (ExamReportService $reports) {
    $done = $reports->rebuild();
    $this->info("Exam summary rebuilt: {$done['setups']} results, {$done['rows']} rows.");
})->purpose('Rebuild rpt_exam_results from the stored results');

// The exam read model, rebuilt whole every night (PROJECT_PLAN 8.5). Making a
// result refreshes its own figures; this puts right anything that drifted.
Schedule::job(new RefreshExamResults)
    ->dailyAt('02:00')
    ->name('rebuild-rpt-exam-results')
    ->withoutOverlapping();

// A built report is kept for a week; making it again takes seconds.
Schedule::call(fn () => app(ReportFileService::class)->prune())
    ->dailyAt('01:30')
    ->name('prune-report-files')
    ->withoutOverlapping();

/*
| The fee module's two nightly passes, in the order they have to run: bill
| whoever the roll gained today, then post the day's fines and concession
| gaps against what is now billed. Both are idempotent, so a night the cron
| missed catches up on the next one instead of charging twice.
*/
Schedule::command('fees:assign')
    ->dailyAt('01:00')
    ->name('fees-assign')
    ->withoutOverlapping();

Schedule::command('fees:accrue')
    ->dailyAt('01:10')
    ->name('fees-accrue')
    ->withoutOverlapping();
