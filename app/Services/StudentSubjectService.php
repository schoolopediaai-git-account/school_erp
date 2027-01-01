<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentDroppedSubject;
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
 * never written per student, so it cannot drift from the class. Only the
 * exception is written: a core subject one student does not take
 * (StudentDroppedSubject, owner 2026-12-31). dropped() is the one reader of
 * it, for marks, results, admit cards and every other list.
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

            // Nobody takes an optional subject unless they choose it, so "does
            // not take it" means nothing any more.
            StudentDroppedSubject::query()
                ->where('academic_session_id', $this->context->sessionId())
                ->where('school_class_id', $class->id)
                ->where('subject_id', $subject->id)
                ->delete();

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
     * With a section, only what that section is taught: Biology is offered in
     * XI Science, not in XI Arts. No section = the class as a whole.
     *
     * @return array{groups: Collection<string, Collection<int, Subject>>, singles: Collection<int, Subject>, core: Collection<int, Subject>, optional: Collection<int, Subject>}
     */
    public function optionsFor(SchoolClass $class, Section|int|null $section = null): array
    {
        $structure = app(AcademicStructureService::class);
        $sectionId = $section instanceof Section ? $section->id : $section;
        $subjects = $class->subjects()->wherePivot('is_active', true)->where('subjects.is_active', true)->get()
            ->filter(fn (Subject $s) => $sectionId === null || $structure->teaches($class->id, (int) $sectionId, $s->id))
            ->values();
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
        $offer = $this->optionsFor($enrollment->schoolClass, $enrollment->section_id);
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
        $offered = $this->optionsFor($enrollment->schoolClass, $enrollment->section_id)['optional']->firstWhere('id', $subject->id);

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

    // ------------------------------------------------- normal subjects, one student

    /**
     * Say whether one student takes a normal subject of their section. Taking
     * it is the default, so only "does not take it" is stored. Marks already
     * typed are never deleted: they stop showing, and come back with the tick.
     */
    public function setNormal(Student $student, Subject $subject, bool $takes, ?int $userId = null): void
    {
        $enrollment = $this->enrollment($student);

        if (! $this->optionsFor($enrollment->schoolClass, $enrollment->section_id)['core']->contains('id', $subject->id)) {
            throw new DomainRefusal(__(':subject is not a normal subject in :class.', ['subject' => $subject->name, 'class' => $enrollment->schoolClass->name]));
        }

        $key = [
            'academic_session_id' => $enrollment->academic_session_id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
        ];

        $takes
            ? StudentDroppedSubject::query()->where($key)->delete()
            : StudentDroppedSubject::query()->updateOrCreate($key, ['school_class_id' => $enrollment->school_class_id, 'dropped_by' => $userId]);
    }

    /** Whether the student has marks, AB or a grade in a subject this session. */
    public function hasMarks(Student $student, Subject $subject): bool
    {
        $typed = fn ($query, string $value) => $query
            ->where('student_id', $student->id)
            ->where('subject_id', $subject->id)
            ->where(fn ($q) => $q->whereNotNull($value)->orWhere('is_absent', true))
            ->whereIn('exam_id', DB::table('exams')->where('academic_session_id', $this->context->sessionId())->select('id'))
            ->exists();

        return $typed(ExamMark::query(), 'marks') || $typed(ExamGrade::query(), 'grade_band_id');
    }

    /**
     * Who does not take which normal subject: subject id => [student id =>
     * true]. A row of a class the student has left, or of a subject that has
     * become optional there, does not count.
     *
     * @param  iterable<int, int>|null  $studentIds  null = everybody
     * @return array<int, array<int, true>>
     */
    public function dropped(?int $sessionId, ?iterable $studentIds = null): array
    {
        if ($sessionId === null) {
            return [];
        }

        $out = [];

        DB::table('student_dropped_subjects as d')
            ->join('enrollments as e', fn ($join) => $join->on('e.student_id', '=', 'd.student_id')
                ->on('e.academic_session_id', '=', 'd.academic_session_id')
                ->on('e.school_class_id', '=', 'd.school_class_id'))
            ->join('class_subject as cs', fn ($join) => $join->on('cs.school_class_id', '=', 'd.school_class_id')
                ->on('cs.subject_id', '=', 'd.subject_id'))
            ->where('d.academic_session_id', $sessionId)
            ->where('cs.is_optional', false)
            ->when($studentIds !== null, fn ($q) => $q->whereIn('d.student_id', collect($studentIds)))
            ->get(['d.subject_id', 'd.student_id'])
            ->each(function ($row) use (&$out) {
                $out[(int) $row->subject_id][(int) $row->student_id] = true;
            });

        return $out;
    }

    /**
     * Give one subject to everybody in a section who has not chosen in its
     * group yet - the "rest of the class takes Sanskrit" button.
     *
     * @return int how many students it went to
     */
    public function pickForRest(SchoolClass $class, ?Section $section, Subject $subject, ?int $userId = null): int
    {
        $offered = $this->optionsFor($class, $section)['optional']->firstWhere('id', $subject->id);

        if ($offered === null) {
            throw new DomainRefusal($section
                ? __(':subject is not optional in :class :section.', ['subject' => $subject->name, 'class' => $class->name, 'section' => $section->name])
                : __(':subject is not optional in :class.', ['subject' => $subject->name, 'class' => $class->name]));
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
     * Each student is read against their own section's offer: a choice kept
     * for a subject the section is no longer taught is not shown (nor
     * deleted), and a group the section does not have is not owed.
     *
     * @return Collection<int, array{student: Student, enrollment: Enrollment, roll: ?int, choices: list<array{subject_id: int, group: ?string}>, offered: list<int>, normal: list<int>, dropped: list<int>, missing: list<string>, done: bool}>
     */
    public function roster(SchoolClass $class, ?Section $section): Collection
    {
        $offers = [];
        $offerOf = function (Enrollment $enrollment) use ($class, &$offers): array {
            $key = (int) $enrollment->section_id;

            return $offers[$key] ??= $this->optionsFor($class, $enrollment->section_id);
        };

        // No section given means the whole class - every section of it.
        $enrollments = Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->when($section, fn ($q) => $q->where('section_id', $section->id))
            ->where('status', 'ACTIVE')
            ->with(['student', 'stream'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [$e->roll_no === null ? 1 : 0, (int) $e->roll_no, $e->student->first_name])
            ->values();

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->whereIn('student_id', $enrollments->pluck('student_id'))
            ->get()
            ->groupBy('student_id');

        $structure = app(AcademicStructureService::class);
        $dropped = $this->dropped($this->context->sessionId(), $enrollments->pluck('student_id'));

        return $enrollments->map(function (Enrollment $enrollment) use ($class, $chosen, $offerOf, $structure, $dropped) {
            $offer = $offerOf($enrollment);
            $groups = $offer['groups']->keys();
            $offered = $offer['optional']->pluck('id')->map(fn ($id) => (int) $id)->all();
            $choices = $chosen->get($enrollment->student_id, collect())
                ->reject(function (StudentSubject $row) use ($class, $enrollment, $structure) {
                    $limits = $structure->sectionIdsFor($class->id, (int) $row->subject_id, (int) $enrollment->academic_session_id);

                    return $limits !== null && ! in_array((int) $enrollment->section_id, $limits, true);
                })
                ->map(fn (StudentSubject $row) => ['subject_id' => (int) $row->subject_id, 'group' => $row->option_group])
                ->values()->all();

            // The section's normal subjects, less the ones this student does not take.
            $core = $offer['core']->pluck('id')->map(fn ($id) => (int) $id);
            [$not, $normal] = $core->partition(fn (int $id) => isset($dropped[$id][(int) $enrollment->student_id]));

            $missing = $groups->reject(fn (string $group) => collect($choices)->contains('group', $group))->values()->all();

            return [
                'student' => $enrollment->student,
                'enrollment' => $enrollment,
                'roll' => $enrollment->roll_no,
                'choices' => $choices,
                'offered' => $offered,
                'normal' => $normal->values()->all(),
                'dropped' => $not->values()->all(),
                'missing' => $missing,
                'done' => $missing === [],
            ];
        });
    }

    /**
     * The subjects a stream's students take in a class (or one section of
     * it) this session: the class's core subjects (less one that none of
     * them takes), and the optional ones at least one of them chose. A subject carries no stream of its own; this
     * is how a Stream filter knows which subjects are the stream's.
     *
     * @return list<int> subject ids
     */
    public function subjectIdsOfStream(SchoolClass $class, ?int $sectionId, int $streamId): array
    {
        $offer = $this->optionsFor($class, $sectionId);

        $students = Enrollment::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->where('stream_id', $streamId)
            ->where('status', 'ACTIVE')
            ->pluck('student_id');

        $chosen = StudentSubject::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->whereIn('student_id', $students)
            ->distinct()
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $dropped = $this->dropped($this->context->sessionId(), $students);

        return $offer['core']->pluck('id')->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $students->isNotEmpty() && count($dropped[$id] ?? []) >= $students->count())
            ->merge($offer['optional']->pluck('id')->map(fn ($id) => (int) $id)->intersect($chosen))
            ->unique()->values()->all();
    }

    /** How many students took each optional subject, in a section or the class. */
    public function counts(SchoolClass $class, ?Section $section = null): array
    {
        // A choice kept for a subject the section is no longer taught is not counted.
        return app(AcademicStructureService::class)->onTaught(
            StudentSubject::query(),
            'student_subjects.school_class_id', 'student_subjects.section_id', 'student_subjects.subject_id',
            $this->context->sessionId(),
        )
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
     * Everything one student studies: the class's core subjects, less any
     * they do not take, plus what they chose. What a report card, a marksheet and a TC ask for.
     *
     * @return Collection<int, Subject>
     */
    public function subjectsFor(Student $student): Collection
    {
        return $this->subjectsIn($student->currentEnrollment ?? $this->enrollment($student));
    }

    /**
     * The same for one enrolment - any session's, not only the current one.
     * A transfer certificate lists the subjects of the class the pupil last
     * studied, which may be last year's.
     *
     * @return Collection<int, Subject>
     */
    public function subjectsIn(Enrollment $enrollment): Collection
    {
        // The student's own section: a pupil of XI Arts has no Biology.
        $offer = $this->optionsFor($enrollment->schoolClass, $enrollment->section_id);
        $chosen = StudentSubject::query()
            ->where('academic_session_id', $enrollment->academic_session_id)
            ->where('student_id', $enrollment->student_id)
            ->pluck('subject_id');

        $dropped = $this->dropped((int) $enrollment->academic_session_id, [$enrollment->student_id]);

        return $offer['core']
            ->reject(fn (Subject $s) => isset($dropped[$s->id]))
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
