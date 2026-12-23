<?php

use App\Services\EnquiryService;
use App\Services\ExamReportService;
use App\Services\Library\LibraryOverdueService;
use App\Services\ReportFileService;
use App\Services\StudentImportService;
use App\Support\Schedule\DailyTasks;
use App\Support\Schedule\WebScheduleRunner;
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
| waiting, and stops well inside the minute. Where there is no cron at all,
| the web requests do the same (App\Support\Queue\WebQueueRunner).
*/
Schedule::command('queue:work --queue='.StudentImportService::QUEUE.','.ReportFileService::QUEUE.',default --stop-when-empty --max-time=50 --tries=1')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// The same rebuild by hand: after a deploy, or when a number looks wrong.
Artisan::command('exams:rebuild-summary', function (ExamReportService $reports) {
    $done = $reports->rebuild();
    $this->info("Exam summary rebuilt: {$done['setups']} results, {$done['rows']} rows.");
})->purpose('Rebuild rpt_exam_results from the stored results');

/*
| The library's morning check (LIBRARY_PLAN.md §8, L-15): each librarian gets
| one summary of their library's books at or past its alert days, linking to
| Late books. Nothing when none is that late; run twice, it sends once.
*/
Artisan::command('library:overdue-check', function (LibraryOverdueService $overdue) {
    $sent = $overdue->notifyLibrarians();
    $this->info($sent === 0 ? 'No librarian needed telling today.' : "Told {$sent} librarian(s) about late books.");
})->purpose('Tell each librarian how many books of their library are past the alert days');

/*
| Admission enquiries' morning reminder (front-desk-module.md §4.6, M23-26):
| each member of staff with follow ups due today, or left from before, gets
| one bell notification. Run twice, it sends once.
*/
Artisan::command('enquiries:remind', function (EnquiryService $enquiries) {
    $sent = $enquiries->remindAssigned();
    $this->info($sent === 0 ? 'No follow up reminders to send today.' : "Reminded {$sent} member(s) of staff about follow ups.");
})->purpose('Tell each member of staff how many enquiry follow ups are due today');

/*
| The daily tasks - fees:assign then fees:accrue, the exam summary, report
| file clean-up, the morning reminders - are listed once, in
| App\Support\Schedule\DailyTasks (add a new one there, not here). On a host
| with cron each gets its Schedule entry below; on the live host, which has
| none, any web or API request starts them (WebScheduleRunner). Either way the
| entry only claims today's row in scheduled_runs and queues the task, so the
| two never run it twice, and the queue:work entry above does the work.
*/
foreach (app(DailyTasks::class)->all() as $task) {
    Schedule::call(fn () => app(WebScheduleRunner::class)->dispatchIfDue($task))
        ->dailyAt($task->time)
        ->timezone(DailyTasks::TIMEZONE)
        ->name('daily-task:'.$task->name)
        ->withoutOverlapping();
}
