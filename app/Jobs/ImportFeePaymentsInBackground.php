<?php

namespace App\Jobs;

use App\Models\FeePaymentImportRun;
use App\Services\FeePaymentImportRunService;
use App\Services\Imports\SheetImporter;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Str;
use Throwable;

/**
 * A big fee payments sheet on the `imports` queue: one step per run - the
 * students made ready a few at a time (earlier imports deleted, previous year
 * dues, transport fees), then the rows, STEP_ROWS at a time - queued again
 * while there is more (FeePaymentImportRunService).
 *
 * Short runs are the point: the school's host has no worker and no cron, so
 * the queue is worked from web requests (WebQueueRunner) and the /queue/tick
 * link, and a web request is stopped at 30 seconds. A part is one database
 * transaction, so a run cut off part way leaves nothing and is done again.
 */
class ImportFeePaymentsInBackground implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * One job of a run waits on the queue at a time (unique until it starts):
     * a job asked for again - a busy run's retry, Carry on - while one is
     * already waiting is not queued twice.
     */
    public int $uniqueFor = 600;

    /** One attempt per run; being queued again, not a retry, carries it on. */
    public int $tries = 1;

    /**
     * Failed steps in a row (none getting through between them) before the
     * run stops: each one either goes one receipt at a time or leaves one
     * receipt out, so this many means something bigger than a row is wrong.
     */
    private const MAX_STUMBLES = 20;

    public function __construct(public int $runId, public int $resumes = 0) {}

    public function handle(FeePaymentImportRunService $runs): void
    {
        $run = $this->run();

        if ($run === null || ! $run->isWaiting()) {
            return;
        }

        if ($runs->step($run)) {
            static::dispatch($this->runId)->onQueue(SheetImporter::QUEUE)->onConnection(WebQueueRunner::connection());

            return;
        }

        // The run's lock was taken: by another job (it carries the run on,
        // and this one finds the lock free or the run done when it comes
        // back), or by one the host cut off (owner, 2026-11-25: the run stood
        // still with no job left to move it). Asked again in a minute.
        if ($runs->wasBusy() && $run->refresh()->isWaiting()) {
            static::dispatch($this->runId, $this->resumes)->onQueue(SheetImporter::QUEUE)->onConnection(WebQueueRunner::connection())->delay(now()->addMinute());
        }
    }

    /**
     * A step that did not finish - the host cut it off (it comes back as
     * "attempted too many times") or an error stopped it. The step was one
     * transaction, so nothing of it stayed. The run goes on (owner,
     * 2026-11-25: "skip karke age barjayga and not import list main usko add
     * kardega with reason"): first one receipt (one student) at a time from
     * there; the one that fails again is left out with why, and the import
     * carries on after it (FeePaymentImportRunService::stumbled()). Only a
     * run that keeps failing with no step getting through stops, and the page
     * says why.
     */
    public function failed(?Throwable $e): void
    {
        $run = $this->run();

        if ($run === null || ! $run->isWaiting()) {
            return;
        }

        $runs = app(FeePaymentImportRunService::class);
        $reason = $e instanceof MaxAttemptsExceededException || $e === null
            ? __('The server stopped while this row was being imported (it took too long). It was not imported: import it again on its own.')
            : __('The ERP could not import this row: :error', ['error' => Str::limit($e->getMessage(), 300)]);

        if ($this->resumes < self::MAX_STUMBLES && $runs->stumbled($run, $reason)) {
            static::dispatch($this->runId, $this->resumes + 1)->onQueue(SheetImporter::QUEUE)->onConnection(WebQueueRunner::connection());

            return;
        }

        $runs->fail($run, $e?->getMessage() ?: __('The import stopped before the end of the sheet.'));
    }

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    /** @return array<int, string> */
    public function tags(): array
    {
        return ['fee-payment-import', 'fee-payment-import:'.$this->runId];
    }

    private function run(): ?FeePaymentImportRun
    {
        // scope-exempt: the queue has no school in context; the row has one.
        return FeePaymentImportRun::query()->withoutGlobalScopes()->find($this->runId);
    }
}
