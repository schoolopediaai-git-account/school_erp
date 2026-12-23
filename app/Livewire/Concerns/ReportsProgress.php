<?php

namespace App\Livewire\Concerns;

use App\Support\Progress\ProgressStream;
use App\Support\Progress\ProgressTracker;
use Closure;

/**
 * A real progress bar for a slow action, synced with the server's work, step
 * by step (owner, 2026-11-12). The page's <x-busy-overlay> shows it: the
 * steps (done ones ticked, the running one bold), "Step 2 of 4", "120 of 450
 * rows" and one bar for the whole action.
 *
 * Inside the action:
 *
 *     $this->progressSteps([
 *         __('Reading the file'),
 *         ['label' => __('Checking the rows'), 'unit' => __('rows'), 'weight' => 3],
 *     ]);                                               // step 1 is running
 *     $rows = $service->read($path, $this->progressReporter(1));
 *     $this->progress(2);                                // step 2 starts
 *     $service->check($rows, $this->progressReporter(2));
 *     $this->progressDone();
 *
 * Services stay Livewire-free: they take `?callable $onProgress = null` and
 * call `$onProgress($done, $total)` (total null when not known yet) - or
 * `$onProgress($done, $total, 'phase')` from a method with several phases,
 * which progressReporter(['dues' => 2, 'match' => 3]) maps to steps. Null
 * does nothing, so artisan commands and tests are unchanged.
 *
 * Messages are throttled (ProgressTracker) and sent down the running request
 * by ProgressStream. Where the host holds the stream back, the cover keeps
 * its plain spinner - it never breaks.
 */
trait ReportsProgress
{
    private ?ProgressTracker $progressTracker = null;

    /**
     * The steps of the running action; step 1 starts now.
     *
     * @param  list<string|array{label: string, unit?: ?string, weight?: int|float}>  $steps
     */
    protected function progressSteps(array $steps): void
    {
        $this->progressTracker()->steps($steps);
    }

    /** Step $step (1-based) is running, $done of its $total done. */
    protected function progress(int $step, ?int $done = null, ?int $total = null, ?string $note = null): void
    {
        $this->progressTracker()->move($step, $done, $total, $note);
    }

    /** The work is over: every step ticked, the bar full. */
    protected function progressDone(): void
    {
        $this->progressTracker()->finish();
    }

    /**
     * A plain callable for a service: fn (int $done, ?int $total = null, ?string $phase = null).
     * Give it the step it reports for, or phase => step for a service
     * method with several phases (a phase not in the map is ignored).
     *
     * @param  int|array<string, int>  $step
     * @return Closure(int, ?int=, ?string=): void
     */
    protected function progressReporter(int|array $step): Closure
    {
        return function (int $done, ?int $total = null, ?string $phase = null) use ($step): void {
            $at = is_int($step) ? $step : ($phase !== null ? ($step[$phase] ?? null) : null);

            if ($at !== null) {
                $this->progress($at, $done, $total);
            }
        };
    }

    private function progressTracker(): ProgressTracker
    {
        if ($this->progressTracker === null) {
            $stream = app(ProgressStream::class);
            $this->progressTracker = new ProgressTracker(fn (array $message) => $stream->send($this, $message));
        }

        return $this->progressTracker;
    }
}
