<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Support\Access\TeachingScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Who a published result covers, class by class - the app's staff Results
 * screen, which must not need the Students permission (a Director holds
 * `exams.results` but not `students.view`; owner, 2026-12-13).
 *
 * Everything is read in the result's own session: its classes, the sections
 * those classes run that session (school_class_section per session), and the
 * students on roll then. For a result of the session picked in the top bar -
 * every result GET /results lists - that is the top-bar session.
 *
 * A teacher or class teacher is narrowed by TeachingScope to the sections
 * they are class teacher of; every other staff role sees all of them.
 */
final class ResultRosterService
{
    public function __construct(private readonly TeachingScope $scope) {}

    /**
     * The classes this published result covers, in school order, each with
     * its sections this person may open.
     *
     * @return list<array{id: int, name: string, sections: list<array{id: int, name: string}>}>
     */
    public function filters(ResultSetup $setup, ?User $user): array
    {
        $sessionId = (int) $setup->academic_session_id;

        return $setup->classes()
            ->ordered()
            ->get()
            ->map(function (SchoolClass $class) use ($user, $sessionId) {
                $sections = $class->sectionsIn($sessionId)->get()
                    ->filter(fn (Section $s) => (bool) $s->getAttribute('pivot')?->is_active)
                    ->filter(fn (Section $s) => $this->scope->allowsSection($user, (int) $class->id, (int) $s->id, $sessionId))
                    ->map(fn (Section $s) => ['id' => (int) $s->id, 'name' => (string) $s->name])
                    ->values()
                    ->all();

                return ['id' => (int) $class->id, 'name' => (string) $class->name, 'sections' => $sections];
            })
            ->filter(fn (array $class) => $class['sections'] !== [])
            ->values()
            ->all();
    }

    /**
     * Every student on roll in one class-section, by roll number, with their
     * stored result in this setup (nulls where they have none).
     *
     * @return Collection<int, array{student_id: int, name: string, roll_no: ?string, admission_no: ?string, is_rte: bool, result_id: ?int, percentage: ?float, grade: ?string, rank: ?int}>
     *
     * @throws DomainRefusal when the class is not in this result or the section is not run by the class
     * @throws AuthorizationException when a teacher does not teach the section
     */
    public function students(ResultSetup $setup, int $classId, int $sectionId, ?User $user): Collection
    {
        $sessionId = (int) $setup->academic_session_id;

        /** @var SchoolClass|null $class */
        $class = $setup->classes()->whereKey($classId)->first();

        if (! $class) {
            throw DomainRefusal::forField('class_id', __('This result does not cover that class.'));
        }

        if (! $class->sectionsIn($sessionId)->whereKey($sectionId)->exists()) {
            throw DomainRefusal::forField('section_id', __('That class has no such section this session.'));
        }

        if (! $this->scope->allowsSection($user, $classId, $sectionId, $sessionId)) {
            throw new AuthorizationException(__('You are not the class teacher of that section.'));
        }

        $enrollments = Enrollment::query()
            ->onRoll($sessionId)
            ->where('school_class_id', $classId)
            ->where('section_id', $sectionId)
            ->with('student')
            // Roll numbers are text: 2 before 10, and blanks last.
            ->orderByRaw('roll_no IS NULL, LENGTH(roll_no), roll_no')
            ->get();

        $results = Result::query()
            ->where('result_setup_id', $setup->id)
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get()
            ->keyBy('student_id');

        return $enrollments
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->map(function (Enrollment $e) use ($results) {
                $student = $e->student;
                /** @var Result|null $result */
                $result = $results->get($student->id);

                return [
                    'student_id' => (int) $student->id,
                    'name' => $student->fullName(),
                    'roll_no' => $e->roll_no !== null ? (string) $e->roll_no : null,
                    'admission_no' => $student->admission_no !== null ? (string) $student->admission_no : null,
                    'is_rte' => $student->isRte(),
                    'result_id' => $result ? (int) $result->id : null,
                    'percentage' => $result?->percent === null ? null : (float) $result->percent,
                    'grade' => $result?->grade,
                    'rank' => $result?->rank,
                ];
            })
            ->values();
    }
}
