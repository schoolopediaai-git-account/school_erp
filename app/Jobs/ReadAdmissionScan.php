<?php

namespace App\Jobs;

use App\Models\AdmissionApplication;
use App\Services\ScanExtractionService;
use App\Support\Admissions\Reading\ScanReadFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads a scanned paper admission form (ScanExtractionService::read), on the
 * default queue - the web runner works it on a host with no worker.
 *
 * A read that fails for a passing reason (the AI service busy, rate-limited,
 * unreachable) is tried again later, up to three times; anything else, or
 * the last try, leaves the application marked FAILED with the reason and a
 * "Try again" button. The scan itself is never touched. On the sync driver
 * (local development) there is no "later", so a failure is recorded at once.
 *
 * Idempotent: a job for an application that is no longer waiting on a read
 * does nothing.
 */
class ReadAdmissionScan implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** A four-page scan and a long answer: well over a normal request. */
    public int $timeout = 300;

    /** @var list<int> seconds before the second and third tries */
    public array $backoff = [60, 300];

    public function __construct(public int $applicationId) {}

    public function handle(ScanExtractionService $scans): void
    {
        // scope-exempt: the queue has no school in context; the row has one.
        $application = AdmissionApplication::query()->withoutGlobalScopes()->find($this->applicationId);

        if (! $application
            || $application->status !== AdmissionApplication::NEEDS_REVIEW
            || ! in_array($application->scan_status, [AdmissionApplication::SCAN_QUEUED, AdmissionApplication::SCAN_READING], true)) {
            return;
        }

        try {
            $scans->read($application);
        } catch (ScanReadFailed $e) {
            $canRetry = $e->retryable
                && $this->attempts() < $this->tries
                && $this->job !== null
                && $this->job->getConnectionName() !== 'sync';

            if ($canRetry) {
                $scans->markRetrying($application, $e->getMessage());
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);

                return;
            }

            $scans->markFailed($application, $e->getMessage());
        }
    }

    /** Anything unexpected: the row carries the reason, the scan stays. */
    public function failed(?Throwable $e): void
    {
        // scope-exempt: a failed job runs outside the school context.
        $application = AdmissionApplication::query()->withoutGlobalScopes()->find($this->applicationId);

        if ($application && $application->scan_status !== AdmissionApplication::SCAN_DONE) {
            app(ScanExtractionService::class)->markFailed($application, __('Reading the scan failed. Try again.'));
        }
    }
}
