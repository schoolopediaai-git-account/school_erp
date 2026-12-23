<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeStructure;
use App\Models\Student;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Console\Command;

/**
 * Put everybody on the roll onto the price list they match, and bill them.
 *
 * `fees:check` finds the students nobody is going to charge; this is what
 * fixes it. The two cases it exists for are both ordinary:
 *
 *   - **a class was priced late.** Somebody adds the missing structure, and
 *     twenty children who were invisible all term need catching up.
 *   - **admissions after the billing run.** M08-23 will do this on the
 *     `StudentAdmitted` event; until then a school runs this nightly.
 *
 * Idempotent, because both of those happen more than once: a student who
 * already has an assignment is left alone, and `raiseDemands` will not bill
 * the same instalment twice.
 */
class AssignFees extends Command
{
    protected $signature = 'fees:assign
        {--session= : An academic session id, otherwise the school default}
        {--on= : Bill as at this date, for back-dating a catch-up}
        {--dry : Say what would happen and change nothing}';

    protected $description = 'Assign and bill every enrolled student who is not on a price list yet';

    public function handle(FeeLedgerService $ledger, SchoolContext $context): int
    {
        $session = $this->option('session')
            ? AcademicSession::find($this->option('session'))
            : $context->session() ?? AcademicSession::where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No academic session to bill against.');

            return self::FAILURE;
        }

        $context->useSession($session);
        app(ActivityContext::class)->on('fees:assign');

        // Today, not the session start: a price list corrected mid-term is
        // effective from the day it was corrected (ADR-011), and asking about
        // April would resolve against a version that did not cover them yet.
        // `--on` back-dates a catch-up where the school wants that.
        $on = $this->option('on') ?: now()->toDateString();
        $dry = (bool) $this->option('dry');

        // Already billed for the year: on a class price list, or given fees
        // head by head on "Assign to students". A child who has only a setup
        // add-on (the bus) is still waiting for tuition; one given heads by
        // hand must not also be put on a class list and billed twice.
        $assigned = FeeAssignment::where('academic_session_id', $session->id)->active()
            ->whereHas('version.structure', fn ($q) => $q
                ->where('is_addon', false)
                ->orWhere('origin', FeeStructure::ORIGIN_HEAD))
            ->pluck('student_id');

        $waiting = Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->whereNotIn('student_id', $assigned)
            ->pluck('student_id');

        if ($waiting->isEmpty()) {
            $this->components->info('Everybody on the roll is already on a price list.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            '%d student(s) to %s.',
            $waiting->count(),
            $dry ? 'check' : 'assign and bill',
        ));

        $billed = 0;
        $unpriced = [];
        $refused = [];
        $total = 0.0;

        $this->withProgressBar($waiting, function (int $id) use ($ledger, $session, $on, $dry, &$billed, &$unpriced, &$refused, &$total) {
            $student = Student::find($id);

            if ($student === null) {
                return;
            }

            try {
                if ($dry) {
                    // Resolve only: this says whether they *would* be billed.
                    $enrollment = $student->enrollments()->where('academic_session_id', $session->id)->first();
                    $version = app(FeeStructureService::class)
                        ->versionFor(
                            $enrollment?->school_class_id,
                            $student->category_id,
                            $on,
                            $session->id,
                            $enrollment?->stream_id,
                        );

                    $version === null
                        ? $unpriced[] = $student->fullName().' ('.$student->admission_no.')'
                        : $billed++;

                    return;
                }

                // The same path the Fee setup screen takes: assigned and billed
                // in one transaction, or neither.
                $raised = $ledger->assignAndBill($student, $on, $session->id);

                if ($raised === null) {
                    $unpriced[] = $student->fullName().' ('.$student->admission_no.')';

                    return;
                }

                $billed++;
                $total += (float) $raised->sum('gross_amount');
            } catch (\Throwable $e) {
                $refused[] = $student->fullName().' — '.$e->getMessage();
            }
        });

        $this->newLine(2);

        $this->components->twoColumnDetail(
            $dry ? 'Would be billed' : 'Billed',
            (string) $billed.($dry ? '' : ' · '.Money::rupees($total)),
        );

        $this->listOut('Match no price list', $unpriced, 'Add a structure scoped to their class, then run this again.');
        $this->listOut('Refused', $refused, 'Each one names its own reason.');

        return self::SUCCESS;
    }

    private function listOut(string $title, array $items, string $why): void
    {
        if ($items === []) {
            return;
        }

        $this->components->twoColumnDetail("<fg=yellow>{$title}</>", '<fg=yellow>'.count($items).'</>');

        foreach (array_slice($items, 0, 15) as $item) {
            $this->line('    · '.$item);
        }

        if (count($items) > 15) {
            $this->line('    · … and '.(count($items) - 15).' more');
        }

        $this->line('    <fg=gray>'.$why.'</>');
    }
}
