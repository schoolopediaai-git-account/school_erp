<?php

namespace App\Console\Commands;

use App\Models\FeeAssignment;
use App\Models\Student;
use App\Services\FeeLedgerService;
use App\Support\Fees\Money;
use Illuminate\Console\Command;

/**
 * Bring bills in line with admission dates corrected before the student form
 * did it on save - a class imported with the import day as everyone's
 * admission date, then fixed by hand.
 *
 * Safe to run again: a student whose bills already match is left alone, and a
 * line that has taken money is never touched (it is listed instead).
 */
class RebillAdmissions extends Command
{
    protected $signature = 'fees:rebill-admissions
        {student?* : Student ids, otherwise everyone with an active fee assignment}';

    protected $description = 'Bill students again by their admission date - add months now owed, take off unpaid ones no longer owed';

    public function handle(FeeLedgerService $ledger): int
    {
        $ids = $this->argument('student') ?: FeeAssignment::query()
            ->where('status', FeeAssignment::ACTIVE)
            ->distinct()
            ->pluck('student_id')
            ->all();

        $changed = 0;

        foreach (Student::query()->whereIn('id', $ids)->orderBy('id')->get() as $student) {
            $result = $ledger->rebillForAdmissionChange($student, 'Billed again by the admission date on record');

            if ($result['added_lines'] + $result['removed_lines'] === 0 && $result['kept_paid'] === []) {
                continue;
            }

            $changed++;
            $this->line(sprintf(
                '%s (%s, admitted %s): %s added, %s taken off%s',
                $student->fullName(),
                $student->admission_no,
                $student->admission_date?->format('d/m/Y') ?? '-',
                Money::rupees($result['added']),
                Money::rupees($result['removed']),
                $result['kept_paid'] === [] ? '' : '; paid and kept: '.implode(', ', $result['kept_paid']),
            ));
        }

        $this->info($changed === 0 ? 'Every bill already matches its admission date.' : "{$changed} students billed again.");

        return self::SUCCESS;
    }
}
