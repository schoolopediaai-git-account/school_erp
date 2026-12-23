<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Roll numbers, handed out again from 1 for one section.
 *
 * A student who takes a TC mid-session leaves a hole in the roll call; this
 * closes it. The section's students still on the roll are put in name order -
 * first name, then surname (Tanmay Bose before Tanmay Das) - and numbered
 * 1, 2, 3 in that order. Whoever has left keeps the number they left with:
 * it is on their TC and their old mark sheets.
 */
final class RollNumberService
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * The section's enrolments on the roll, in the order they would be numbered.
     *
     * @return Collection<int, Enrollment>
     */
    public function inNameOrder(int $classId, ?int $sectionId): Collection
    {
        return Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId() ?? 0)
            ->where('school_class_id', $classId)
            ->where('section_id', $sectionId)
            ->where('status', 'ACTIVE')
            // A removed student (soft-deleted) is not on the roll either.
            ->whereHas('student', fn ($q) => $q->where('status', 'ACTIVE'))
            ->with('student')
            ->get()
            ->sort(fn (Enrollment $a, Enrollment $b) => strnatcasecmp(trim($a->student->first_name), trim($b->student->first_name))
                ?: strnatcasecmp(trim((string) $a->student->last_name), trim((string) $b->student->last_name))
                ?: strnatcasecmp(trim((string) $a->student->middle_name), trim((string) $b->student->middle_name))
                // Two children of the same name: the earlier admission first.
                ?: strnatcasecmp((string) $a->student->admission_no, (string) $b->student->admission_no))
            ->values();
    }

    /**
     * Number the section 1..n in name order. Returns how many were numbered.
     */
    public function renumber(int $classId, ?int $sectionId): int
    {
        $session = $this->context->session();

        if (! $session) {
            throw new DomainRefusal(__('There is no current session to number.'));
        }

        if ($session->isClosed()) {
            throw new DomainRefusal(__('The :session session is closed. Its roll numbers and houses no longer change.', ['session' => $session->name]));
        }

        $enrollments = $this->inNameOrder($classId, $sectionId);

        DB::transaction(function () use ($enrollments) {
            foreach ($enrollments as $i => $enrollment) {
                // Through the model, so the activity log records each change;
                // an unchanged number writes nothing.
                $enrollment->update(['roll_no' => (string) ($i + 1)]);
            }
        });

        return $enrollments->count();
    }
}
