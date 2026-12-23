<?php

namespace App\Support\Queue;

use App\Jobs\RunDailyTask;
use App\Models\FeePaymentImportRun;
use App\Models\ScheduledRun;
use App\Services\FeePaymentImportRunService;
use App\Support\Schedule\DailyTasks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Restart and Stop on Settings -> School details -> Background work
 * (owner, 2026-11-26: "is ko restart karne ka vi option dena hai, sath main
 * stop karne ka vi").
 *
 * Restart puts failed jobs back on the queue, frees jobs a cut-off request
 * left reserved (their attempt count back to nothing, or the next worker
 * would only fail them as "attempted too many times"), queues again today's
 * daily tasks that failed, were stopped or lost their job, and starts the
 * work at once.
 *
 * Stop empties the queue the web runner works, marks every fee payments
 * import going on as stopped (it can be carried on later from its page,
 * nothing doubled) and today's unfinished daily tasks as stopped. A step
 * already running in another request finishes that one step and then finds
 * its run stopped.
 */
class BackgroundWork
{
    public function __construct(private DailyTasks $tasks, private SelfTick $tick) {}

    /** @return array{retried: int, freed: int, tasks: int} */
    public function restart(): array
    {
        $jobs = $this->jobsTable();

        $retried = 0;

        try {
            $retried = DB::table((string) config('queue.failed.table', 'failed_jobs'))->count();

            if ($retried > 0) {
                Artisan::call('queue:retry', ['id' => ['all']]);
            }
        } catch (Throwable $e) {
            report($e);
            $retried = 0;
        }

        $freed = DB::table($jobs)
            ->whereIn('queue', WebQueueRunner::QUEUES)
            ->whereNotNull('reserved_at')
            ->where('reserved_at', '<=', now()->getTimestamp() - (int) config('queue.connections.database.retry_after', 90))
            ->update(['reserved_at' => null, 'attempts' => 0]);

        $tasks = $this->requeueTodaysTasks();

        // A visit that never arrived must not hold the next one back.
        Cache::forget(SelfTick::PENDING);
        // Pressed by hand: one visit even with Background work off.
        $this->tick->kick(force: true);

        return ['retried' => $retried, 'freed' => $freed, 'tasks' => $tasks];
    }

    /** @return array{jobs: int, imports: int, tasks: int} */
    public function stop(?string $by = null): array
    {
        $reason = $by === null ? __('Stopped.') : __('Stopped by :name.', ['name' => $by]);

        // First the records, so a step running elsewhere finds them stopped
        // and queues nothing after itself.
        $imports = 0;
        $runs = app(FeePaymentImportRunService::class);

        FeePaymentImportRun::query()->withoutGlobalScopes()->where('status', FeePaymentImportRun::WAITING)->get()
            ->each(function (FeePaymentImportRun $run) use ($runs, &$imports) {
                $runs->stop($run);
                $imports++;
            });

        $tasks = ScheduledRun::query()
            ->where('ran_on', $this->today())
            ->where('status', ScheduledRun::QUEUED)
            ->update(['status' => ScheduledRun::FAILED, 'finished_at' => now(), 'message' => $reason, 'updated_at' => now()]);

        $jobs = DB::table($this->jobsTable())->whereIn('queue', WebQueueRunner::QUEUES)->delete();

        return ['jobs' => $jobs, 'imports' => $imports, 'tasks' => $tasks];
    }

    /**
     * Today's daily tasks that failed, were stopped, or still say queued
     * with no job left on the queue: queued once more, from the start.
     */
    private function requeueTodaysTasks(): int
    {
        $today = $this->today();
        $count = 0;

        foreach (ScheduledRun::query()->where('ran_on', $today)->get() as $run) {
            $task = $this->tasks->find($run->name);

            if ($task === null || $run->status === ScheduledRun::DONE) {
                continue;
            }

            if ($run->status === ScheduledRun::QUEUED && $this->hasJob($run->name)) {
                continue;
            }

            $run->forceFill(['status' => ScheduledRun::QUEUED, 'started_at' => null, 'finished_at' => null, 'message' => null])->save();
            RunDailyTask::dispatch($run->name, $today)->onQueue($task->queue)->onConnection(WebQueueRunner::connection());
            $count++;
        }

        return $count;
    }

    private function hasJob(string $task): bool
    {
        return DB::table($this->jobsTable())
            ->where('payload', 'like', '%RunDailyTask%')
            ->where('payload', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $task).'%')
            ->exists();
    }

    private function today(): string
    {
        return CarbonImmutable::now(DailyTasks::TIMEZONE)->toDateString();
    }

    private function jobsTable(): string
    {
        return (string) config('queue.connections.database.table', 'jobs');
    }
}
