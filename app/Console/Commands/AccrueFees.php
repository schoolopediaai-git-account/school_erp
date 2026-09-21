<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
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
 */
class AccrueFees extends Command
{
    protected $signature = 'fees:accrue
        {--on= : The day to accrue up to, for back-dating a demo or a catch-up}
        {--session= : An academic session id, otherwise the school default}';

    protected $description = 'Post fee concessions and late fees that have fallen due';

    public function handle(FeeCalculationService $calculator, SchoolContext $context): int
    {
        $on = $this->option('on') ?: now()->toDateString();

        $session = $this->option('session')
            ? AcademicSession::find($this->option('session'))
            : $context->session() ?? AcademicSession::where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No academic session to accrue against.');

            return self::FAILURE;
        }

        // So every entry this run posts says where it came from.
        app(ActivityContext::class)->on('fees:accrue');

        $studentIds = FeeDemand::query()
            ->where('academic_session_id', $session->id)
            ->where('status', FeeDemand::OPEN)
            ->distinct()
            ->pluck('student_id');

        if ($studentIds->isEmpty()) {
            $this->components->info('Nothing is outstanding — nothing to accrue.');

            return self::SUCCESS;
        }

        $concession = 0.0;
        $fine = 0.0;
        $touched = 0;

        $this->withProgressBar($studentIds, function ($id) use ($calculator, $session, $on, &$concession, &$fine, &$touched) {
            $student = Student::find($id);

            if ($student === null) {
                return;
            }

            $posted = $calculator->refresh($student, $on, $session->id);

            if ($posted['concession'] > 0 || $posted['fine'] > 0) {
                $touched++;
            }

            $concession += $posted['concession'];
            $fine += $posted['fine'];
        });

        $this->newLine(2);
        $this->components->info(sprintf(
            '%s: posted %s in concessions and %s in late fees, across %d students.',
            $session->name,
            Money::rupees($concession),
            Money::rupees($fine),
            $touched,
        ));

        return self::SUCCESS;
    }
}
