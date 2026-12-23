<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Services\FeeAccrualService;
use Illuminate\Console\Command;

/**
 * Post the concessions and late fees that have come due (M08-07).
 *
 * Meant to run nightly. It posts the **difference** between what the rules say
 * and what the ledger already holds, so running it twice in a day moves
 * nothing the second time, and missing a night simply means the next run
 * catches up.
 *
 * The dues and defaulter lists read posted entries, which is why this exists:
 * recomputing every fine on every page load would make those screens
 * unopenable in the week they matter most.
 *
 * The work itself is FeeAccrualService, which the daily task runs a few
 * seconds at a time; this command runs it to the end in one go.
 */
class AccrueFees extends Command
{
    protected $signature = 'fees:accrue
        {--on= : The day to accrue up to, for back-dating a demo or a catch-up}
        {--session= : An academic session id, otherwise the school default}';

    protected $description = 'Post fee concessions and late fees that have fallen due';

    public function handle(FeeAccrualService $accrual): int
    {
        $on = $this->option('on') ?: now()->toDateString();
        $sessionId = $this->option('session') ? (int) $this->option('session') : null;

        if ($sessionId !== null && ! AcademicSession::query()->whereKey($sessionId)->exists()) {
            $this->components->error('No academic session to accrue against.');

            return self::FAILURE;
        }

        $cursor = $accrual->start($on, $sessionId);

        if ($cursor['sessions'] === []) {
            $this->components->info('Nothing is outstanding — nothing to accrue.');

            return self::SUCCESS;
        }

        $cursor = $accrual->step($cursor);

        foreach ($accrual->summary($cursor) as $line) {
            $this->components->info($line);
        }

        return self::SUCCESS;
    }
}
