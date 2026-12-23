<?php

namespace App\Listeners\Fees;

use App\Events\FeeDemandsRaised;
use App\Events\StudentRteChanged;
use App\Models\Student;
use App\Services\RteService;

/**
 * Keeps an RTE student's covered fees on the government's claim as their
 * bills and their RTE flag change (design §5.10). "The easy way" the owner
 * asked for: once heads are ticked covered, nobody does anything by hand.
 *
 *   - a bill raised (FeeDemandsRaised) -> the student's session is synced, so
 *     a covered line never sits on the parent's dues for a moment
 *   - marked RTE or taken off it (StudentRteChanged) -> every open session
 *
 * Synchronous and inside the caller's transaction: both events are
 * dispatched there. RteService posts only the gap, so hearing an event twice
 * moves nothing the second time. A refusal (a month locked in accounts) is
 * not caught - the bill or the save it came from is refused with it.
 *
 * Found by Laravel's event discovery (the handle* methods).
 */
class ApplyRte
{
    public function __construct(private readonly RteService $rte) {}

    public function handleFeeDemandsRaised(FeeDemandsRaised $event): void
    {
        $student = Student::query()->find($event->studentId);

        // A new bill of a student who is not RTE holds nothing to move.
        if ($student?->is_rte) {
            $this->rte->sync($student, $event->academicSessionId);
        }
    }

    public function handleStudentRteChanged(StudentRteChanged $event): void
    {
        $student = Student::query()->find($event->studentId);

        if ($student !== null) {
            $this->rte->syncOpenSessions($student);
        }
    }
}
