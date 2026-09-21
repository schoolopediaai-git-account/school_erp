<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Optional subjects: which of a class's subjects are chosen rather than
 * taken by everybody, and what each student chose this session.
 *
 * The one writer (G-3). Two rules live here and nowhere else:
 *
 *   - a student can only choose a subject their own class offers as optional;
 *   - subjects in one group are one choice - picking French drops Sanskrit,
 *     because "third language" is a single decision.
 *
 * A student's subjects are the class's core plus their choices; the core is
 * never written per student, so it cannot drift from the class.
 */
class StudentSubjectService
{
    public function __construct(private readonly SchoolContext $context) {}

    // ------------------------------------------------------ what is on offer

    /** Make a class's subject optional (in a group, or on its own), or core again. */
    public function setOptional(SchoolClass $class, Subject $subject, bool $optional, ?string $group = null): void
    {
        if (! $class->subjects()->whereKey($subject->id)->exists()) {
            throw new DomainRefusal(__(':subject is not on :class.', ['subject' => $subject->name, 'class' => $class->name]));
        }

        $group = $optional ? (trim((string) $group) ?: null) : null;

        DB::transaction(function () use ($class, $subject, $optional, $group) {
            $class->subjects()->updateExistingPivot($subject->id, [
                'is_optional' => $optional,
                'option_group' => $group,
            ]);

            // A subject that is no longer optional is everybody's now, so the
            // choices against it mean nothing.
            if (! $optional) {
                StudentSubject::query()
                    ->where('academic_session_id', $this->context->sessionId())
                    ->where('school_class_id', $class->id)
                    ->where('subject_id', $subject->id)
                    ->delete();

                return;
            }

            // Moving a subject into another group moves the choices with it.
            StudentSubject::query()
                ->where('academic_session_id', $this->context->sessionId())
                ->where('school_class_id', $class->id)
                ->where('subject_id', $subject->id)
                ->update(['option_group' => $group]);
        });
    }

    /**
     * What a class offers, as the screen reads it: its optional subjects by
     * group (an ungrouped one stands alone), and its core list.
     *
     * @return array{groups: Collection<string, Collection<int, Subject>>, singles: Collection<int, Subject>, core: Collection<int, Subject>, optional: Collection<int, Subject>}
     */
    public function optionsFor(SchoolClass $class): array
    {
        $subjects = $class->subjects()->wherePivot('is_active', true)->where('subjects.is_active', true)->get();
        $optional = $subjects->filter(fn (Subject $s) => (bool) $s->pivot->is_optional)->values();

        return [
            'groups' => $optional->filter(fn (Subject $s) => filled($s->pivot->option_group))
                ->groupBy(fn (Subject $s) => $s->pivot->option_group),
            'singles' => $optional->filter(fn (Subject $s) => blank($s->pivot->option_group))->values(),
            'core' => $subjects->filter(fn (Subject $s) => ! $s->pivot->is_optional)->values(),
            'optional' => $optional,
        ];
    }

    /** The group names a class uses, for the picker's suggestions. */
    public function groupNames(): Collection
    {
        return collect(DB::table('class_subject')->whereNotNull('option_group')->distinct()->pluck('option_group'))->sort()->values();
    }

    // --------------------------------------------------------- what they chose

    /**
     * Replace a student's choices with exactly these subjects.
     *
     * @param  list<int>  $subjectIds
     */
    public function choose(Student $student, array $subjectIds, ?int $userId = null): void
    {
        $enrollment = $this->enrollment($student);
        $offer = $this->optionsFor($enrollment->schoolClass);
        $wanted = $offer['optional']->whereIn('id', $subjectIds);

        $unknown = collect($subjectIds)->diff($wanted->pluck('id'));

        if ($unknown->isNotEmpty()) {
            throw new DomainRefusal(__('That subject is not optional in :class.', ['class' => $enrollment->schoolClass->name]));
        }

        $clash = $wanted->filter(fn (Subject $s) => filled($s->pivot->option_group))
            ->groupBy(fn (Subject $s) => $s->pivot->option_group)
            ->filter(fn (Collection $group) => $group->count() > 1)
            ->keys()
            ->first();

        if ($clash !== null) {
            throw new DomainRefusal(__('A student takes one subject from :group.', ['group' => $clash]));
        }

        DB::transaction(function () use ($student, $enrollment, $wanted, $userId) {
            StudentSubject::query()
                ->where('academic_session_id', $enrollment->academic_session_id)
                ->where('student_id', $student->id)
                ->delete();

            foreach ($wanted as $subject) {
                StudentSubject::create([
                    'academic_session_id' => $enrollment->academic_session_id,
                    'student_id' => $student->id,
                    'school_class_id' => $enrollment->school_class_id,
                    'section_id' => $enrollment->section_id,
                    'subject_id' => $subject->id,
                    'option_group' => $subject->pivot->option_group,
                    'chosen_by' => $userId,
                ]);
            }
        });
    }

    /**
     * Choose one subject. In a group it replaces whatever was picked there;
     * on its own it is simply added.
     */
    public function pick(Student $student, Subject $subject, ?int $userId = null): void
    {
        $enrollment = $this->enrollment($student);
        $offered = $this->optionsFor($enrollment->schoolClass)['optional']->firstWhere('id', $subject->id);

        if ($offered === null) {
            throw new DomainRefusal(__(':subject is not optional in :class.', ['subject' => $subject->name, 'class' => $enrollment->schoolClass->name]));
        }

        $group = $offered->pivot->option_group;

        DB::transaction(function () use ($student, $enrollment, $offered, $group, $userId) {
            if (filled($group)) {
                StudentSubject::query()
                    ->where('academic_session_id', $enrollment->academic_session_id)
                    ->where('student_id', $student->id)
                    ->where('option_group', $group)
                    ->delete();
            }

            StudentSubject::query()->updateOrCreate([
                'academic_session_id' => $enrollment->academic_session_id,
                'student_id' => $student->id,
                'subject_id' => $offered->id,
            ], [
                'school_class_id' => $enrollment->school_class_id,
                'section_id' => $enrollment->section_id,
                'option_group' => $group,
                'chosen_by' => $userId,
            ]);
        });
    }

    /** Take one subject off a student. */
    public function drop(Student $student, Subject $subject): void
    {
        StudentSubject::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->delete();
    }

    /**
     * Give one subject to everybody in a section who has not chosen in its
     * group yet - the "rest of the class takes Sanskrit" button.
     *
     * @return int how many students it went to
     */
    public function pickForRest(SchoolClass $class, ?Section $section, Subject $subject, ?int $userId = null): int
    {
        $offered = $this->optionsFor($class)['optional']->firstWhere('id', $subject->id);

        if ($offered === null) {
            throw new DomainRefusal(__(':subject is not optional in :class.', ['subject' => $subject->name, 'class' => $class->name]));
        }

        $group = $offered->pivot->option_group;
        $given = 0;

        foreach ($this->roster($class, $section) as $row) {
            $taken = filled($group)
                ? collect($row['choices'])->contains(fn ($choice) => $choice['group'] === $group)
                : collect($row['choices'])->contains(fn ($choice) => $choice['subject_id'] === $subject->id);

            if ($taken) {
                continue;
            }

            $this->pick($row['student'], $offered, $userId);
            $given++;
        }

        return $given;
    }

    // ------------------------------------------------------------- reading

    /**
     * A section's students with what they chose and what they still owe.
     *
     * @return Collection<int, array{student: Student, enrollment: Enrollment, roll: ?int, choices: list<array{subject_id: int, group: ?string}>, missing: list<string>, done: bool}>
     */
    public function roster(SchoolClass $class, ?Section $section): Collection
    {
        $offer = $this->optionsFor($class);
        $groups = $offer['groups']->keys();

        // No section given means the whole class - every section of it.
        $enrollments = Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id))
            ->where('status', 'ACTIVE')
            ->with('student')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [$e->roll_no === null ? 1 : 0, (int) $e->roll_no, $e->student->first_name])
            ->values();

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get()
            ->groupBy('student_id');

        return $enrollments->map(function (Enrollment $enrollment) use ($chosen, $groups) {
            $choices = $chosen->get($enrollment->student_id, collect())
                ->map(fn (StudentSubject $row) => ['subject_id' => (int) $row->subject_id, 'group' => $row->option_group])
                ->values()->all();

            $missing = $groups->reject(fn (string $group) => collect($choices)->contains('group', $group))->values()->all();

            return [
                'student' => $enrollment->student,
                'enrollment' => $enrollment,
                'roll' => $enrollment->roll_no,
                'choices' => $choices,
                'missing' => $missing,
                'done' => $missing === [],
            ];
        });
    }

    /** How many students took each optional subject, in a section or the class. */
    public function counts(SchoolClass $class, ?Section $section = null): array
    {
        return StudentSubject::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id))
            ->selectRaw('subject_id, count(*) as n')
            ->groupBy('subject_id')
            ->pluck('n', 'subject_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * Every class with optional subjects, and how far its choosing has got -
     * the screen's class list.
     *
     * @return Collection<int, array{class: SchoolClass, groups: int, optional: int, students: int, done: int, pending: int}>
     */
    public function overview(): Collection
    {
        return SchoolClass::query()->where('is_active', true)->ordered()->get()->map(function (SchoolClass $class) {
            $offer = $this->optionsFor($class);
            $roster = $this->roster($class, null);

            return [
                'class' => $class,
                'groups' => $offer['groups']->count(),
                'optional' => $offer['optional']->count(),
                'students' => $roster->count(),
                'done' => $roster->where('done', true)->count(),
                'pending' => $roster->where('done', false)->count(),
            ];
        });
    }

    /**
     * Everything one student studies: the class's core subjects plus what
     * they chose. What a report card, a marksheet and a TC ask for.
     *
     * @return Collection<int, Subject>
     */
    public function subjectsFor(Student $student): Collection
    {
        $enrollment = $student->currentEnrollment ?? $this->enrollment($student);
        $offer = $this->optionsFor($enrollment->schoolClass);
        $chosen = StudentSubject::query()
            ->where('academic_session_id', $enrollment->academic_session_id)
            ->where('student_id', $student->id)
            ->pluck('subject_id');

        return $offer['core']
            ->concat($offer['optional']->whereIn('id', $chosen))
            ->sortBy([['sort_order', 'asc'], ['name', 'asc']])
            ->values();
    }

    private function enrollment(Student $student): Enrollment
    {
        $enrollment = Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('student_id', $student->id)
            ->where('status', 'ACTIVE')
            ->with('schoolClass')
            ->first();

        if ($enrollment === null || $enrollment->schoolClass === null) {
            throw new DomainRefusal(__(':name is not enrolled in a class this session.', ['name' => $student->fullName()]));
        }

        return $enrollment;
    }
}
