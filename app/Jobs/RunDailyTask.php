<?php

namespace App\Jobs;

use App\Models\FeePaymentImportRun;
use App\Models\ScheduledRun;
use App\Support\Context\SchoolContext;
use App\Support\Queue\WebQueueRunner;
use App\Support\Schedule\DailyTask;
use App\Support\Schedule\DailyTasks;
use App\Support\Schedule\DailyTaskStep;
use App\Support\Schedule\WebScheduleRunner;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Today's run of one daily task, worked off the queue. WebScheduleRunner (or
 * cron's Schedule entry) claimed the scheduled_runs row before queueing it.
 *
 * Runs as the system, not as whoever's page started it: the request's user is
 * set aside and the school's default session is used - what the task would
 * see under cron. Otherwise an accountant looking at last year would have
 * tonight's fees billed against last year.
 *
 * A failure is written on the row (and to laravel.log), not thrown: the
 * queue would only run it again, and the Daily tasks table is where somebody
 * will look. Once the task is over, anything waiting on it (fees:accrue on
 * fees:assign) is queued at once rather than at the next page.
 *
 * A long task (fees:accrue) runs in steps: each job does a few seconds and
 * queues the next with its cursor, so no job outlives the host's 30-second
 * cut or the queue's retry_after (owner, 2026-11-26). A fee task waits while
 * an old fees import is going on and tries again WAIT_MINUTES later.
 */
class RunDailyTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Fees for a whole school can take a while; cron's worker would stop it at 60s otherwise. */
    public int $timeout = 900;

    /** How long a fee task waits before looking again at an import going on. */
    public const WAIT_MINUTES = 2;

    /**
     * Where the step before left off; null for the first.
     *
     * A plain property with its own default, not a promoted one: a job
     * queued before 1.33.17 has no cursor in its payload, and unserializing
     * never runs the constructor, so a promoted default would leave it
     * uninitialized (live, 2026-11-26).
     *
     * @var array<string, mixed>|null
     */
    public ?array $cursor = null;

    /** @param  array<string, mixed>|null  $cursor */
    public function __construct(public string $task, public string $ranOn, ?array $cursor = null)
    {
        $this->cursor = $cursor;
    }

    public function handle(DailyTasks $tasks, SchoolContext $context, WebScheduleRunner $runner): void
    {
        $run = ScheduledRun::query()->where('name', $this->task)->where('ran_on', $this->ranOn)->first();

        // Never claimed, or already over: nothing to do (a duplicate job).
        if ($run === null || $run->isFinished()) {
            return;
        }

        $definition = $tasks->find($this->task);

        if ($definition === null) {
            $this->finish($run, ScheduledRun::FAILED, 'This task is no longer on the list of daily tasks.');

            return;
        }

        // Both write the same students' fee rows: the import first.
        if ($definition->waitsForFeeImport && FeePaymentImportRun::anyGoingOn()) {
            $run->forceFill(['message' => __('Waiting for the fee import to finish.')])->save();
            $this->again($definition, $this->cursor, now()->addMinutes(self::WAIT_MINUTES));

            return;
        }

        if ($run->started_at === null) {
            $run->forceFill(['started_at' => now()])->save();
        }

        // Inside a web request there is a time limit; give the task room.
        if (function_exists('set_time_limit') && (int) ini_get('max_execution_time') > 0) {
            @set_time_limit($this->timeout);
        }

        $guard = Auth::guard();
        $user = $guard->user();

        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }

        $context->forget();
        $session = $context->defaultSession();

        if ($session !== null) {
            $context->useSession($session);
        }

        $more = null;

        try {
            $result = ($definition->run)($this->cursor);

            // Stopped from Settings -> School details while this step ran:
            // the stop stands, and no next step is queued.
            if ($run->refresh()->isFinished()) {
                // Nothing to write.
            } elseif ($result instanceof DailyTaskStep) {
                $more = $result;
                $run->forceFill(['message' => $result->note === null ? null : Str::limit($result->note, 990)])->save();
            } else {
                $this->finish($run, ScheduledRun::DONE, $result);
            }
        } catch (Throwable $e) {
            report($e);
            $this->finish($run, ScheduledRun::FAILED, $e->getMessage());
        } finally {
            $context->forget();

            if ($user !== null) {
                $guard->setUser($user);
            }
        }

        // The next step, once this one has let go of everything.
        if ($more !== null) {
            $this->again($definition, $more->cursor);

            return;
        }

        // fees:accrue waits on fees:assign: queue it now, not at the next page.
        $runner->dispatchDue();
    }

    /** This task once more, from $cursor, now or at $at. */
    private function again(DailyTask $definition, ?array $cursor, ?DateTimeInterface $at = null): void
    {
        $connection = WebQueueRunner::connection() ?? (string) config('queue.default');

        // A sync queue cannot wait: it would run this again at once, for ever.
        // The row stays queued and says it is waiting.
        if ($at !== null && config("queue.connections.{$connection}.driver") === 'sync') {
            return;
        }

        $job = static::dispatch($this->task, $this->ranOn, $cursor)
            ->onQueue($definition->queue)
            ->onConnection($connection);

        if ($at !== null) {
            $job->delay($at);
        }
    }

    private function finish(ScheduledRun $run, string $status, ?string $message): void
    {
        $run->forceFill([
            'status' => $status,
            'finished_at' => now(),
            'message' => $message === null ? null : Str::limit($message, 990),
        ])->save();
    }
}
