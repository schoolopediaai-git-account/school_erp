<?php

namespace App\Services;

use App\Models\ClassTeacher;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Academics -> Class teachers: who is class teacher of each section, and who
 * teaches each of its subjects, this session. The one place these are set;
 * the timetable, marks entry and what a teacher may see (TeachingScope) all
 * read the same rows.
 *
 * Every subject of the class is listed, not only those in the timetable: a
 * subject without periods (a project, an activity) still has somebody who
 * enters its marks.
 *
 * The writing is TimetableSetupService's - one class teacher a section, a
 * teacher class teacher of as many sections as the school allows, only a
 * teacher on the roll, a subject given also recorded as one they can teach.
 */
class TeacherAssignmentService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly TimetableSetupService $setup,
    ) {}

    /**
     * overview() kept for the life of this instance - one request at most.
     * Every write below forgets it, so a read after a save is fresh.
     *
     * @var Collection<int, array{class: SchoolClass, section: ?Section, key: int, class_teacher: ?Staff, subjects: int, missing: int}>|null
     */
    private ?Collection $overview = null;

    /**
     * Every class-section of the school, in school order, with its class
     * teacher and how many of its subjects still have nobody.
     *
     * @return Collection<int, array{class: SchoolClass, section: ?Section, key: int, class_teacher: ?Staff, subjects: int, missing: int}>
     */
    public function overview(): Collection
    {
        return $this->overview ??= $this->buildOverview();
    }

    /** @return Collection<int, array{class: SchoolClass, section: ?Section, key: int, class_teacher: ?Staff, subjects: int, missing: int}> */
    private function buildOverview(): Collection
    {
        $sessionId = $this->context->sessionId();

        $classTeachers = ClassTeacher::query()->where('academic_session_id', $sessionId)->with('staff')->get()
            ->keyBy(fn ($r) => $r->school_class_id.'-'.(int) $r->section_id);
        $given = SubjectTeacher::query()->where('academic_session_id', $sessionId)->get(['school_class_id', 'section_id', 'subject_id'])
            ->groupBy(fn ($r) => $r->school_class_id.'-'.(int) $r->section_id);

        $classes = SchoolClass::query()->where('is_active', true)->ordered()
            ->with(['sections' => fn ($q) => $q->wherePivot('is_active', true)])
            ->get();
        $subjectsByClass = $this->subjectsOfClasses($classes->modelKeys());

        return $classes
            ->flatMap(function (SchoolClass $class) use ($classTeachers, $given, $subjectsByClass) {
                $all = $subjectsByClass->get($class->id) ?? collect();
                $sections = $class->sections->isEmpty() ? collect([null]) : $class->sections;

                return $sections->map(function (?Section $section) use ($class, $classTeachers, $given, $all) {
                    // Only the section's own subjects count (Biology in Science, not Arts).
                    $subjectIds = $this->onlyIn($class, $section, $all)->pluck('id');
                    $at = $class->id.'-'.(int) $section?->id;
                    $done = ($given->get($at) ?? collect())->pluck('subject_id')->intersect($subjectIds)->unique()->count();

                    return [
                        'class' => $class,
                        'section' => $section,
                        'key' => (int) $section?->id,
                        'class_teacher' => $classTeachers->get($at)?->staff,
                        'subjects' => $subjectIds->count(),
                        'missing' => $subjectIds->count() - $done,
                    ];
                });
            })
            ->values();
    }

    /**
     * One section's sheet: its class teacher, and each subject the section is
     * taught with its teacher and its periods a week (0 when it is not
     * timetabled). A teacher kept for a subject the section is no longer
     * taught stays saved, just not listed.
     *
     * @return array{class_teacher: ?Staff, subjects: Collection<int, array{subject: Subject, teacher: ?Staff, periods: int}>}
     */
    public function sheet(SchoolClass $class, ?Section $section): array
    {
        $keys = $this->keys($class, $section);
        $teachers = SubjectTeacher::query()->where($keys)->with('staff')->get()->keyBy('subject_id');

        return [
            'class_teacher' => ClassTeacher::query()->where($keys)->with('staff')->first()?->staff,
            'subjects' => $this->onlyIn($class, $section, $this->arranged($class, $this->subjectsOf($class)))->map(fn (Subject $s) => [
                'subject' => $s,
                'teacher' => $teachers->get($s->id)?->staff,
                'periods' => (int) $s->pivot->periods_per_week,
            ])->values(),
        ];
    }

    /**
     * Which sections each teacher is class teacher of this session - for the
     * picker to say so beside their name.
     *
     * @return array<int, string> staff id => "VI / A, VII / B"
     */
    public function classTeacherOf(): array
    {
        return ClassTeacher::query()->where('academic_session_id', $this->context->sessionId())
            ->with(['schoolClass', 'section'])->get()
            ->sortBy(fn (ClassTeacher $row) => [(int) $row->schoolClass?->sequence, (string) $row->section?->name])
            ->groupBy('staff_id')
            ->map(fn (Collection $rows) => $rows->map(fn (ClassTeacher $row) => TimetableSetupService::sectionLabel($row))->implode(', '))
            ->all();
    }

    /**
     * The other sections a teacher is class teacher of - what the screen
     * names before giving them one more.
     *
     * @return Collection<int, string>
     */
    public function classTeacherElsewhere(Staff $staff, SchoolClass $class, ?Section $section): Collection
    {
        return $this->setup->classTeacherElsewhere($staff, $class, $section);
    }

    public function setClassTeacher(SchoolClass $class, ?Section $section, ?Staff $staff): void
    {
        $this->overview = null;
        $this->setup->setClassTeacher($class, $section, $staff);
    }

    public function setSubjectTeacher(SchoolClass $class, ?Section $section, Subject $subject, ?Staff $staff): void
    {
        $this->overview = null;
        $this->setup->setSubjectTeacher($class, $section, $subject, $staff);
    }

    /**
     * A section's picks saved in one go - the class teacher (when the key is
     * there) and every subject that changed. All or nothing: one refusal
     * (a teacher at the class-teacher limit, somebody off the roll) saves
     * none of them.
     *
     * @param  array{class_teacher?: ?Staff, subjects?: list<array{0: Subject, 1: ?Staff}>}  $changes
     */
    public function saveSheet(SchoolClass $class, ?Section $section, array $changes): void
    {
        $this->overview = null;
        DB::transaction(function () use ($class, $section, $changes) {
            if (array_key_exists('class_teacher', $changes)) {
                $this->setup->setClassTeacher($class, $section, $changes['class_teacher']);
            }

            foreach ($changes['subjects'] ?? [] as [$subject, $staff]) {
                $this->setup->setSubjectTeacher($class, $section, $subject, $staff);
            }
        });
    }

    /**
     * One section's subject teachers given to every other section of the
     * class - for a subject, or for all of them. A subject nobody teaches in
     * the source section is left alone elsewhere.
     *
     * @return int how many assignments changed
     */
    public function spread(SchoolClass $class, ?Section $from, ?Subject $only = null): int
    {
        $this->overview = null;
        $source = $this->sheet($class, $from)['subjects']
            ->filter(fn ($row) => $row['teacher'] && (! $only || $row['subject']->id === $only->id));
        $others = $class->sections()->wherePivot('is_active', true)->get()
            ->reject(fn (Section $s) => $s->id === $from?->id);
        $changed = 0;

        DB::transaction(function () use ($class, $source, $others, &$changed) {
            foreach ($others as $section) {
                $current = $this->sheet($class, $section)['subjects']->keyBy(fn ($row) => $row['subject']->id);

                foreach ($source as $row) {
                    // A subject this section is not taught is left out.
                    if (! $current->has($row['subject']->id)) {
                        continue;
                    }

                    if ($current->get($row['subject']->id)['teacher']?->id !== $row['teacher']->id) {
                        $this->setup->setSubjectTeacher($class, $section, $row['subject'], $row['teacher']);
                        $changed++;
                    }
                }
            }
        });

        return $changed;
    }

    /**
     * The order the class's subjects are listed in on Class teachers, and
     * nowhere else. Given the ids of the section on screen, which may be only
     * some of the class's: the others keep the places they had.
     *
     * @param  list<int>  $ids
     */
    public function arrange(SchoolClass $class, array $ids): void
    {
        $this->overview = null;
        $all = $this->arranged($class, $this->subjectsOf($class))->pluck('id');
        $moved = collect($ids)->map(fn ($id) => (int) $id)->unique()->intersect($all)->values();
        $queue = $moved->all();
        $order = $all->map(function (int $id) use ($moved, &$queue) {
            return $moved->contains($id) ? array_shift($queue) : $id;
        });

        DB::transaction(function () use ($class, $order) {
            foreach ($order->values() as $at => $subjectId) {
                DB::table('class_subject')
                    ->where('school_class_id', $class->id)
                    ->where('subject_id', $subjectId)
                    ->update(['teacher_page_order' => $at + 1]);
            }
        });
    }

    /**
     * Subjects never arranged come last, in the usual order.
     *
     * @param  Collection<int, Subject>  $subjects
     * @return Collection<int, Subject>
     */
    private function arranged(SchoolClass $class, Collection $subjects): Collection
    {
        $order = DB::table('class_subject')->where('school_class_id', $class->id)->pluck('teacher_page_order', 'subject_id');

        return $subjects->sortBy(fn (Subject $s) => $order->get($s->id) ?? PHP_INT_MAX)->values();
    }

    /** @return Collection<int, Subject> the class's live subjects, with the pivot */
    private function subjectsOf(SchoolClass $class): Collection
    {
        return $class->subjects()
            ->wherePivot('is_active', true)
            ->where('subjects.is_active', true)
            ->orderBy('subjects.sort_order')
            ->orderBy('subjects.name')
            ->get();
    }

    /**
     * subjectsOf() for many classes in one query - the same subjects in the
     * same order, by class id. Without the pivot: overview() reads only ids.
     *
     * @param  list<int>  $classIds
     * @return Collection<int, Collection<int, Subject>>
     */
    private function subjectsOfClasses(array $classIds): Collection
    {
        if ($classIds === []) {
            return collect();
        }

        return Subject::query()
            ->join('class_subject', 'class_subject.subject_id', '=', 'subjects.id')
            ->whereIn('class_subject.school_class_id', $classIds)
            ->where('class_subject.is_active', true)
            ->where('subjects.is_active', true)
            ->orderBy('subjects.sort_order')
            ->orderBy('subjects.name')
            ->get(['subjects.*', 'class_subject.school_class_id as of_class_id'])
            ->groupBy(fn (Subject $s) => (int) $s->getAttribute('of_class_id'))
            ->map(fn (Collection $subjects) => $subjects->values());
    }

    /**
     * The subjects a section is taught, of the class's list (null section =
     * all of them).
     *
     * @param  Collection<int, Subject>  $subjects
     * @return Collection<int, Subject>
     */
    private function onlyIn(SchoolClass $class, ?Section $section, Collection $subjects): Collection
    {
        if ($section === null) {
            return $subjects;
        }

        $structure = app(AcademicStructureService::class);

        return $subjects->filter(fn (Subject $s) => $structure->teaches($class->id, $section->id, $s->id))->values();
    }

    /** @return array{academic_session_id: ?int, school_class_id: int, section_id: ?int} */
    private function keys(SchoolClass $class, ?Section $section): array
    {
        return [
            'academic_session_id' => $this->context->sessionId(),
            'school_class_id' => $class->id,
            'section_id' => $section?->id,
        ];
    }
}
