<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ClassSubjectSection;
use App\Models\Exam;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffLocationSetting;
use App\Models\Student;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupChoice;
use App\Support\Printing\Letterhead;
use ArrayObject;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Classes, sections, academic sessions and the school profile.
 *
 * The rules that live here are the ones a screen must not be trusted with:
 * what may be deleted, and that exactly one session is the school default.
 */
class AcademicStructureService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly UploadHandler $uploads,
    ) {}

    // ---------------------------------------------------------------- classes

    /** @param array<string, mixed> $data */
    public function saveClass(array $data, ?SchoolClass $class = null): SchoolClass
    {
        return DB::transaction(function () use ($data, $class) {
            $attributes = [
                'code' => $data['code'],
                'name' => $data['name'],
                'sequence' => (int) ($data['sequence'] ?? 0),
                'stream_code' => ($data['stream_code'] ?? null) ?: null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ];

            if ($class) {
                $class->update($attributes);

                return $class;
            }

            return SchoolClass::create($attributes);
        });
    }

    /**
     * A class with enrolments is never deleted. Those enrolments are what last
     * year's marksheet resolves against, and a dangling one is a report that
     * silently loses students.
     */
    public function deleteClass(SchoolClass $class): void
    {
        if ($class->enrollments()->exists()) {
            throw new DomainRefusal(
                __('This class has students enrolled against it. Mark it inactive instead - deleting it would break their records.')
            );
        }

        DB::transaction(function () use ($class) {
            // Every session's sections go with it, not only the one picked.
            DB::table('school_class_section')->where('school_class_id', $class->id)->delete();
            $class->delete();
        });
    }

    // --------------------------------------------------------------- sections

    /** @param array<string, mixed> $data */
    public function saveSection(array $data, ?Section $section = null): Section
    {
        $attributes = [
            'name' => $data['name'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($section) {
            $section->update($attributes);

            return $section;
        }

        return Section::create($attributes);
    }

    public function deleteSection(Section $section): void
    {
        if ($section->enrollments()->exists()) {
            throw new DomainRefusal(
                __('This section has students in it. Mark it inactive instead.')
            );
        }

        DB::transaction(function () use ($section) {
            // Every session's use of it goes, not only the one picked.
            $rows = DB::table('school_class_section')->where('section_id', $section->id)->get(['school_class_id', 'academic_session_id']);

            foreach ($rows as $row) {
                $this->dropSectionLimits((int) $row->school_class_id, $section->id, (int) $row->academic_session_id);
            }

            DB::table('school_class_section')->where('section_id', $section->id)->delete();
            $section->delete();
        });
    }

    // ------------------------------------------------- class-section assignment

    public function assignSection(SchoolClass $class, Section $section, ?int $capacity = null): void
    {
        $class->sections()->syncWithoutDetaching([
            $section->id => [
                'school_id' => $class->school_id,
                'capacity' => $capacity,
                'is_active' => true,
            ],
        ]);
    }

    /**
     * Take a section off a class. A subject limited to some sections loses
     * that section; one limited to that section alone is taken off the class
     * (see dropSectionLimits()).
     *
     * @return list<string> names of the subjects taken off the class because of it
     */
    public function detachSection(SchoolClass $class, Section $section): array
    {
        // Only the session picked in the top bar loses it, so only its students count.
        $inUse = $class->enrollments()->where('section_id', $section->id)
            ->where('academic_session_id', SchoolClass::sectionSessionId())->exists();

        if ($inUse) {
            throw new DomainRefusal(
                __('Students are enrolled in this class and section. Move them first, or leave the assignment in place.')
            );
        }

        return DB::transaction(function () use ($class, $section) {
            $dropped = $this->dropSectionLimits($class->id, $section->id);
            $class->sections()->detach($section->id);

            return $dropped;
        });
    }

    public function setSectionCapacity(SchoolClass $class, Section $section, ?int $capacity): void
    {
        $class->sections()->updateExistingPivot($section->id, ['capacity' => $capacity]);
    }

    // --------------------------------------------------------------- sessions

    /**
     * One of the subject's list choices: the school's value, and the built-in
     * behaviour it has.
     *
     * A caller that names the school's value (the Subjects screen) gets that
     * value's behaviour. A caller that names only a behaviour (the seeders, the
     * API, older code - `'type' => 'BOTH'`) gets the value of that code, or the
     * first one that behaves like it - unless the subject already holds a value
     * that behaves that way, which it keeps. A caller that names neither keeps
     * what the subject has, and a new subject gets the default.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}|null [value code, behaviour]
     */
    private function listChoice(string $type, array $data, string $codeKey, string $behaviourKey, ?Subject $subject, ?string $default): ?array
    {
        return LookupChoice::resolve(
            $type,
            isset($data[$codeKey]) ? (string) $data[$codeKey] : null,
            isset($data[$behaviourKey]) ? (string) $data[$behaviourKey] : null,
            $subject?->{$codeKey},
            $subject?->{$behaviourKey},
            $default,
            $codeKey,
        );
    }

    /**
     * The subject's kind: the one asked for, else the kind named like the
     * part asked for (`category`), else what it has, else the first kind a
     * new subject is marked in.
     *
     * @param  array<string, mixed>  $data
     */
    private function subjectKind(array $data, ?Subject $subject): string
    {
        $catalogue = app(LookupCatalogue::class);
        $asked = trim((string) ($data['kind_code'] ?? '')) ?: trim((string) ($data['category'] ?? ''));

        if ($asked !== '') {
            if ($catalogue->find('subject_kind', $asked) === null) {
                throw DomainRefusal::forField('kind_code', __('That choice is not on the list. Pick another, or add it under Settings → Lists.'));
            }

            return $asked;
        }

        return $subject?->kind_code
            ?? $catalogue->firstMappedTo('subject_kind', 'MARKS')
            ?? 'SCHOLASTIC';
    }

    /**
     * Save a subject: what it is, how it is examined, where it shows, and the
     * percentage it takes to pass.
     *
     * No marks distribution is written here. What theory, practical and
     * internal are each out of is set per exam in exam setup (M11-02); the old
     * marks columns keep their numbers for that to import, and nothing here
     * touches them.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSubject(array $data, ?Subject $subject = null): Subject
    {
        return DB::transaction(function () use ($data, $subject) {
            $catalogue = app(LookupCatalogue::class);

            [$sourceCode, $source] = $this->listChoice('subject_source', $data, 'source_code', 'source', $subject, 'BOARD');
            [$typeCode, $type] = $this->listChoice('subject_exam_type', $data, 'exam_type_code', 'type', $subject, 'THEORY');
            // A kind is its own part of the report card, so its code is also
            // the part (`category`). Older callers name only the part.
            $kind = $this->subjectKind($data, $subject);
            $category = $kind;

            $attributes = [
                'code' => strtoupper(trim($data['code'])),
                'source' => $source,
                'source_code' => $sourceCode,
                'name' => trim($data['name']),
                'short_name' => trim((string) ($data['short_name'] ?? '')) ?: null,
                'type' => $type,
                'exam_type_code' => $typeCode,
                'category' => $category,
                'kind_code' => $kind,
                'is_elective' => (bool) ($data['is_elective'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
                // Kept in catalogue order, and only codes the app knows: a
                // module code nobody reads is a checkbox that does nothing.
                'modules' => array_values(array_intersect(
                    Subject::MODULES,
                    $data['modules'] ?? Subject::defaultModules($source),
                )),
            ];

            // How its result is recorded. A caller that does not say leaves an
            // existing subject's alone; a new one starts the way its report
            // card part says - graded in a co-scholastic part, marked otherwise.
            $result = $this->listChoice('subject_result', $data, 'result_code', 'result_as', $subject,
                $catalogue->mapsTo('subject_kind', $kind) ?? 'MARKS');

            if ($result) {
                [$attributes['result_code'], $attributes['result_as']] = $result;
            }

            // Whether it decides a pass or a fail. Its pass marks are a number
            // set with each exam's marks distribution (owner, 2026-09-23); the
            // subject only says whether they apply to it. An older caller that
            // sends a pass percentage is heard: blank is "decides nothing".
            if (array_key_exists('decides_pass', $data)) {
                $attributes['decides_pass'] = (bool) $data['decides_pass'];
            } elseif (array_key_exists('pass_percent', $data)) {
                $attributes['decides_pass'] = $data['pass_percent'] !== null && $data['pass_percent'] !== '';
            }

            // Pass marks as numbers (owner, 2026-09-23): the theory's and the
            // practical's. Blank is none. A caller that does not mention one
            // leaves it alone.
            foreach (['theory_pass_marks', 'practical_pass_marks'] as $key) {
                if (array_key_exists($key, $data)) {
                    $pass = trim((string) $data[$key]);
                    $attributes[$key] = $pass === '' ? null : max(1, min(999, (int) $pass));
                }
            }

            // The old percentage, still stored for a caller that sends it;
            // nothing reads it.
            if (array_key_exists('pass_percent', $data)) {
                $pass = $data['pass_percent'];
                // Blank is "no pass mark", never 0.
                $attributes['pass_percent'] = ($pass === null || $pass === '') ? null : max(1, min(100, (int) $pass));
            }

            // The practical's own pass mark (theory and practical passed
            // separately). Blank: the subject passes on its total.
            if (array_key_exists('practical_pass_percent', $data)) {
                $pass = $data['practical_pass_percent'];
                $attributes['practical_pass_percent'] = ($pass === null || $pass === '') ? null : max(1, min(100, (int) $pass));
            }

            if ($subject) {
                $subject->update($attributes);

                return $subject->fresh();
            }

            return Subject::create($attributes + [
                'sort_order' => (Subject::max('sort_order') ?? 0) + 10,
            ]);
        });
    }

    /**
     * The subject's result type, from the school's list (a built-in code such
     * as GRADE works too) - decided by the admin or the principal. Whoever
     * calls this has been checked for `subjects.result`.
     */
    public function setResultAs(Subject $subject, string $result): Subject
    {
        [$code, $behaviour] = $this->listChoice('subject_result', ['result_code' => $result], 'result_code', 'result_as', $subject, null);

        $subject->update(['result_code' => $code, 'result_as' => $behaviour]);

        return $subject->fresh();
    }

    public function deleteSubject(Subject $subject): void
    {
        $classes = $subject->schoolClasses()->count();

        if ($classes > 0) {
            // Removing it would take the subject off those classes without
            // anybody deciding to, and a marksheet would silently lose a column.
            throw new DomainRefusal(trans_choice(
                '{1}:name runs in 1 class. Take it off that class first.|[2,*]:name runs in :count classes. Take it off those classes first.',
                $classes,
                ['name' => $subject->name, 'count' => $classes],
            ));
        }

        DB::transaction(fn () => $subject->delete());
    }

    /**
     * Put a subject on a class (every section of it). An optional subject
     * starts as a choice there; one already on the class keeps what it was.
     */
    public function assignSubject(SchoolClass $class, Subject $subject): void
    {
        DB::transaction(function () use ($class, $subject) {
            $new = ! $class->subjects()->whereKey($subject->id)->exists();

            $class->subjects()->syncWithoutDetaching([
                $subject->id => ['school_id' => $class->school_id, 'is_active' => true]
                    + ($new ? ['is_optional' => (bool) $subject->is_elective] : []),
            ]);
        });

        $class->unsetRelation('subjects');
        self::forgetSubjectSections();
    }

    /**
     * Its section limits go with it - in every session, not only the current
     * one: class_subject itself is not per session, and the FK cascades. A
     * subject off a class is off it in every year's lists.
     */
    public function detachSubject(SchoolClass $class, Subject $subject): void
    {
        DB::transaction(fn () => $class->subjects()->detach($subject->id));

        $class->unsetRelation('subjects');
        self::forgetSubjectSections();
    }

    // ------------------------------------------------------ subjects by section
    //
    // docs/design/subject-sections-plan.md. A class-subject with no
    // class_subject_sections rows is taught in every section of the class; rows
    // limit it to those sections. Every screen asks through these methods, never
    // the table, so "no rows = all" lives in one place.
    //
    // Limits are per academic session (section 11): every method takes an
    // optional session id as its last parameter, null meaning the session the
    // user is working in (SchoolContext::sessionId()). A session with no rows
    // teaches every subject of the class in every section.

    private const SECTIONS_CACHE = 'academic.subject-sections';

    /**
     * The per-request store (a scoped binding, so a queue job or the next
     * request starts empty).
     *
     * @return ArrayObject<string, mixed>
     */
    private static function sectionsCache(): ArrayObject
    {
        $app = app();

        if (! $app->bound(self::SECTIONS_CACHE)) {
            $app->scoped(self::SECTIONS_CACHE, fn () => new ArrayObject);
        }

        return $app->make(self::SECTIONS_CACHE);
    }

    /**
     * Drop what this request has read about class subjects and their sections:
     * everything (null), or one session's limits.
     */
    public static function forgetSubjectSections(?int $sessionId = null): void
    {
        if ($sessionId === null || ! app()->bound(self::SECTIONS_CACHE)) {
            app()->forgetInstance(self::SECTIONS_CACHE);

            return;
        }

        $cache = self::sectionsCache();

        foreach (array_keys($cache->getArrayCopy()) as $key) {
            if (str_starts_with((string) $key, 'map:') && str_ends_with((string) $key, ':'.$sessionId)) {
                $cache->offsetUnset($key);
            }
        }
    }

    /** The session asked for, else the one the user is working in. */
    private function sessionOf(?int $sessionId): ?int
    {
        return $sessionId ?? $this->context->sessionId();
    }

    /**
     * Every class-subject of the school, with one session's section limits,
     * read once a request per session.
     *
     * @return array{pairs: array<int, array<int, true>>, limits: array<int, array<int, list<int>>>}
     */
    private function subjectSectionMap(?int $sessionId = null): array
    {
        $sessionId = $this->sessionOf($sessionId);
        $cache = self::sectionsCache();
        $key = 'map:'.($this->context->schoolId() ?? 0).':'.($sessionId ?? 0);

        if (! isset($cache[$key])) {
            $rows = DB::table('class_subject')
                // No session at all matches no rows: every section, as before.
                ->leftJoin('class_subject_sections', fn ($join) => $join
                    ->on('class_subject_sections.class_subject_id', '=', 'class_subject.id')
                    ->where('class_subject_sections.academic_session_id', '=', $sessionId ?? 0))
                ->when($this->context->schoolId(), fn ($q, $schoolId) => $q->where('class_subject.school_id', $schoolId))
                ->get(['class_subject.school_class_id', 'class_subject.subject_id', 'class_subject_sections.section_id']);

            $pairs = [];
            $limits = [];

            foreach ($rows as $row) {
                $classId = (int) $row->school_class_id;
                $subjectId = (int) $row->subject_id;
                $pairs[$classId][$subjectId] = true;

                if ($row->section_id !== null) {
                    $limits[$classId][$subjectId][] = (int) $row->section_id;
                }
            }

            foreach ($limits as $classId => $subjects) {
                foreach ($subjects as $subjectId => $ids) {
                    sort($ids);
                    $limits[$classId][$subjectId] = array_values(array_unique($ids));
                }
            }

            $cache[$key] = ['pairs' => $pairs, 'limits' => $limits];
        }

        return $cache[$key];
    }

    /**
     * Subjects taught in this section (null = the class as a whole: every
     * subject of the class). Same order and pivot as $class->subjects.
     *
     * @return Collection<int, Subject>
     */
    public function subjectsFor(SchoolClass|int $class, Section|int|null $section, ?int $sessionId = null): Collection
    {
        $model = $class instanceof SchoolClass ? $class : $this->classWithSubjects($class);

        if ($model === null) {
            return collect();
        }

        $subjects = collect($model->subjects->all());

        if ($section === null) {
            return $subjects;
        }

        $sectionId = $section instanceof Section ? $section->id : $section;
        $limits = $this->subjectSectionMap($sessionId)['limits'][$model->id] ?? [];

        return $subjects
            ->filter(fn (Subject $subject) => ! isset($limits[$subject->id]) || in_array($sectionId, $limits[$subject->id], true))
            ->values();
    }

    /** A class by id with its subjects, read once a request. */
    private function classWithSubjects(int $classId): ?SchoolClass
    {
        $cache = self::sectionsCache();
        $key = 'class:'.$classId;

        if (! $cache->offsetExists($key)) {
            $cache[$key] = SchoolClass::query()->with('subjects')->find($classId);
        }

        return $cache[$key];
    }

    /**
     * Null = every section of the class; else the section ids the subject is
     * limited to. (A subject not on the class at all is also null - ask
     * teaches() for that.)
     *
     * @return list<int>|null
     */
    public function sectionIdsFor(int $classId, int $subjectId, ?int $sessionId = null): ?array
    {
        return $this->subjectSectionMap($sessionId)['limits'][$classId][$subjectId] ?? null;
    }

    /** Whether this subject is taught in this class-section (null section = in the class at all). */
    public function teaches(int $classId, ?int $sectionId, int $subjectId, ?int $sessionId = null): bool
    {
        $map = $this->subjectSectionMap($sessionId);

        if (! isset($map['pairs'][$classId][$subjectId])) {
            return false;
        }

        $limits = $map['limits'][$classId][$subjectId] ?? null;

        return $sectionId === null || $limits === null || in_array($sectionId, $limits, true);
    }

    /**
     * Query helper: limits a query on (class_id, section_id, subject_id)
     * columns to taught combinations - the same answer as teaches() row by
     * row: the subject is on the class, and the row's section is null, or the
     * subject has no section limits, or the section is one of them.
     *
     * Pass qualified column names ("exam_marks.section_id").
     *
     * @template TQuery of EloquentBuilder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function onTaught(EloquentBuilder|QueryBuilder $query, string $classColumn, string $sectionColumn, string $subjectColumn, ?int $sessionId = null)
    {
        $sessionId = $this->sessionOf($sessionId) ?? 0;

        $query->whereExists(function (QueryBuilder $taught) use ($classColumn, $sectionColumn, $subjectColumn, $sessionId) {
            $taught->selectRaw('1')
                ->from('class_subject as taught_cs')
                ->whereColumn('taught_cs.school_class_id', $classColumn)
                ->whereColumn('taught_cs.subject_id', $subjectColumn)
                ->where(function (QueryBuilder $inSection) use ($sectionColumn, $sessionId) {
                    $inSection->whereNull($sectionColumn)
                        ->orWhereNotExists(fn (QueryBuilder $any) => $any->selectRaw('1')
                            ->from('class_subject_sections as taught_any')
                            ->whereColumn('taught_any.class_subject_id', 'taught_cs.id')
                            ->where('taught_any.academic_session_id', $sessionId))
                        ->orWhereExists(fn (QueryBuilder $own) => $own->selectRaw('1')
                            ->from('class_subject_sections as taught_own')
                            ->whereColumn('taught_own.class_subject_id', 'taught_cs.id')
                            ->where('taught_own.academic_session_id', $sessionId)
                            ->whereColumn('taught_own.section_id', $sectionColumn));
                });
        });

        return $query;
    }

    /**
     * Teach the subject only in these sections of the class. Every section of
     * the class removes the rows - back to "all". Ids that are not a section of
     * the class are ignored. The subject is put on the class first if it is
     * not there.
     *
     * An empty list is refused: no rows already means "every section", so it
     * cannot also mean "none". To teach it nowhere, take it off the class
     * (detachSubject()).
     *
     * Only this session's limits change; other years keep theirs.
     *
     * @param  array<int|string>  $sectionIds
     */
    public function limitSubjectToSections(SchoolClass $class, Subject $subject, array $sectionIds, ?int $sessionId = null): void
    {
        $sessionId = $this->sessionOf($sessionId);

        if ($sessionId === null) {
            throw new DomainRefusal(__('Set up an academic session first.'));
        }

        $classSections = $class->sections()->pluck('sections.id')->map(fn ($id) => (int) $id)->all();
        $wanted = array_values(array_intersect($classSections, array_map('intval', $sectionIds)));

        if ($wanted === []) {
            throw new DomainRefusal(__('Pick at least one section of :class for :subject, or take the subject off the class.', [
                'class' => $class->name, 'subject' => $subject->name,
            ]));
        }

        DB::transaction(function () use ($class, $subject, $classSections, $wanted, $sessionId) {
            $this->assignSubject($class, $subject);

            $classSubjectId = (int) DB::table('class_subject')
                ->where('school_class_id', $class->id)
                ->where('subject_id', $subject->id)
                ->value('id');

            $rows = fn () => ClassSubjectSection::query()
                ->where('academic_session_id', $sessionId)
                ->where('class_subject_id', $classSubjectId);

            if (count($wanted) === count($classSections)) {
                $rows()->delete();

                return;
            }

            $rows()->whereNotIn('section_id', $wanted)->delete();

            $have = $rows()->pluck('section_id')->map(fn ($id) => (int) $id)->all();

            foreach (array_diff($wanted, $have) as $sectionId) {
                ClassSubjectSection::create([
                    'school_id' => $class->school_id,
                    'academic_session_id' => $sessionId,
                    'class_subject_id' => $classSubjectId,
                    'section_id' => $sectionId,
                ]);
            }
        });

        $class->unsetRelation('subjects');
        self::forgetSubjectSections();
    }

    /**
     * A section leaves a class: its limit rows go. When that leaves a subject
     * with no rows, the subject was taught in that section only, and "no rows"
     * would now read as "every section" - quietly putting Biology into Arts.
     * So the subject is taken off the class instead, and its name returned for
     * the caller to say so.
     *
     * The session's rows only (by default the current one): other years keep
     * the section in their limits, so their marksheets read as they did.
     * Taking a subject off the class, though, is for every session -
     * class_subject is not per session, and its FK cascades their rows.
     *
     * @return list<string> names of the subjects taken off the class
     */
    private function dropSectionLimits(int $classId, int $sectionId, ?int $sessionId = null): array
    {
        $sessionId = $this->sessionOf($sessionId) ?? 0;

        $rows = DB::table('class_subject_sections')
            ->join('class_subject', 'class_subject.id', '=', 'class_subject_sections.class_subject_id')
            ->where('class_subject.school_class_id', $classId)
            ->where('class_subject_sections.academic_session_id', $sessionId)
            ->where('class_subject_sections.section_id', $sectionId)
            ->get(['class_subject_sections.id', 'class_subject_sections.class_subject_id', 'class_subject.subject_id']);

        if ($rows->isEmpty()) {
            return [];
        }

        DB::table('class_subject_sections')->whereIn('id', $rows->pluck('id'))->delete();

        $dropped = [];

        foreach ($rows as $row) {
            if (DB::table('class_subject_sections')->where('academic_session_id', $sessionId)->where('class_subject_id', $row->class_subject_id)->exists()) {
                continue;
            }

            DB::table('class_subject')->where('id', $row->class_subject_id)->delete();
            $dropped[] = (string) Subject::query()->whereKey($row->subject_id)->value('name');
        }

        self::forgetSubjectSections();

        return $dropped;
    }

    /**
     * What a section already has for a subject this session - what unticking
     * the section would stop showing there (nothing is deleted).
     *
     * @return array{marks: int, periods: int, teachers: int, choices: int}
     */
    public function sectionSubjectData(SchoolClass $class, Subject $subject, int $sectionId, ?int $sessionId = null): array
    {
        $sessionId = $this->sessionOf($sessionId);
        $where = fn ($query) => $query
            ->where('school_class_id', $class->id)
            ->where('section_id', $sectionId)
            ->where('subject_id', $subject->id);

        $examIds = Exam::query()->where('academic_session_id', $sessionId)->pluck('id');
        $timetableIds = Timetable::query()->where('academic_session_id', $sessionId)->pluck('id');

        return [
            'marks' => $where(ExamMark::query())->whereIn('exam_id', $examIds)->count()
                + $where(ExamGrade::query())->whereIn('exam_id', $examIds)->count(),
            'periods' => $where(TimetableEntry::query())->whereIn('timetable_id', $timetableIds)->count(),
            'teachers' => $where(SubjectTeacher::query())->where('academic_session_id', $sessionId)->count(),
            'choices' => $where(StudentSubject::query())->where('academic_session_id', $sessionId)->count(),
        ];
    }

    /**
     * A new session starts with the old one's limits (section 11, rollover).
     * Only when the new session has none of its own yet, so running it again -
     * or after somebody set the new year up by hand - changes nothing.
     *
     * @return int rows copied
     */
    public function copySubjectSections(int $fromSessionId, int $toSessionId): int
    {
        if ($fromSessionId === $toSessionId || ClassSubjectSection::query()->where('academic_session_id', $toSessionId)->exists()) {
            return 0;
        }

        $now = now();
        $rows = ClassSubjectSection::query()
            ->where('academic_session_id', $fromSessionId)
            ->get(['school_id', 'class_subject_id', 'section_id'])
            ->map(fn (ClassSubjectSection $row) => [
                'school_id' => $row->school_id,
                'academic_session_id' => $toSessionId,
                'class_subject_id' => $row->class_subject_id,
                'section_id' => $row->section_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();

        $copied = $rows === [] ? 0 : DB::table('class_subject_sections')->insertOrIgnore($rows);

        self::forgetSubjectSections($toSessionId);

        return $copied;
    }

    /**
     * A session starts with another's class sections - which sections each
     * class runs, their capacity and home room. Only when it has none of its
     * own yet, so running it again changes nothing.
     *
     * @return int rows copied
     */
    public function copyClassSections(int $fromSessionId, int $toSessionId): int
    {
        if ($fromSessionId === $toSessionId || DB::table('school_class_section')->where('academic_session_id', $toSessionId)->exists()) {
            return 0;
        }

        $now = now();
        $rows = DB::table('school_class_section')
            ->where('academic_session_id', $fromSessionId)
            ->get(['school_id', 'school_class_id', 'section_id', 'capacity', 'room_id', 'is_active'])
            ->map(fn ($row) => [
                'school_id' => $row->school_id,
                'academic_session_id' => $toSessionId,
                'school_class_id' => $row->school_class_id,
                'section_id' => $row->section_id,
                'capacity' => $row->capacity,
                'room_id' => $row->room_id,
                'is_active' => $row->is_active,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();

        return $rows === [] ? 0 : DB::table('school_class_section')->insertOrIgnore($rows);
    }

    public function saveSession(array $data, ?AcademicSession $session = null): AcademicSession
    {
        return DB::transaction(function () use ($data, $session) {
            $attributes = [
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'note' => $data['note'] ?? null,
                'is_locked' => (bool) ($data['is_locked'] ?? false),
            ];

            $isNew = $session === null;
            $session = $session
                ? tap($session)->update($attributes)
                : AcademicSession::create($attributes);

            // A new year opens with the sections of the school default, then
            // is edited on its own (sections-per-session-plan.md section 5).
            $from = $isNew ? $this->context->defaultSession() : null;

            if ($from !== null && $from->id !== $session->id) {
                $this->copyClassSections($from->id, $session->id);
            }

            if (! empty($data['is_current'])) {
                $this->makeDefault($session);
            }

            return $session->refresh();
        });
    }

    /**
     * Exactly one session is the school default. Users who have not chosen
     * their own follow it; users who have are untouched.
     */
    public function makeDefault(AcademicSession $session): void
    {
        DB::transaction(function () use ($session) {
            AcademicSession::query()
                ->where('school_id', $session->school_id)
                ->whereKeyNot($session->id)
                ->update(['is_current' => false]);

            $session->forceFill(['is_current' => true])->save();
        });

        $this->context->forget();
    }

    public function deleteSession(AcademicSession $session): void
    {
        if ($session->is_current) {
            throw new DomainRefusal(
                __('This is the school default session. Make another session the default first.')
            );
        }

        if ($session->enrollments()->exists()) {
            throw new DomainRefusal(
                __('This session has enrolments in it, and they are what last year\'s reports resolve against. Lock it instead of deleting it.')
            );
        }

        $session->delete();
    }

    // ----------------------------------------------------------------- school

    /** @param array<string, mixed> $data */
    public function saveSchool(School $school, array $data, ?UploadedFile $logo = null): School
    {
        return DB::transaction(function () use ($school, $data, $logo) {
            // The school's board from its list, or - from older callers - just
            // the built-in board, which the model maps to a value (HasLookups).
            $board = ($data['board'] ?? null)
                ? ['board' => $data['board']]
                : ['board_code' => $data['board_code']];

            $school->update($board + [
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'affiliation_no' => $data['affiliation_no'] ?? null,
                'udise_code' => $data['udise_code'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'principal_name' => $data['principal_name'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'district' => $data['district'] ?? null,
                'state_code' => ($data['state_code'] ?? null) ?: null,
                'pin' => $data['pin'] ?? null,
                'established_year' => $data['established_year'] ?? null,
            ]);

            // Only when the caller sends it: an older caller that does not know
            // the field must not wipe the school's numbering.
            if (array_key_exists('admission_prefix', $data)) {
                $school->update(['admission_prefix' => School::normaliseAdmissionPrefix($data['admission_prefix'])]);
            }

            if ($logo) {
                $this->replaceLogo($school, $logo);
            }

            // Only when sent, like the prefix: an older caller keeps the quota.
            if (array_key_exists('rte_quota_percent', $data) && $data['rte_quota_percent'] !== null && $data['rte_quota_percent'] !== '') {
                $school->update(['rte_quota_percent' => round((float) $data['rte_quota_percent'], 1)]);
            }

            // The school's point on the map (staff attendance by location),
            // only when the caller sends it: blank clears both together.
            if (array_key_exists('latitude', $data) || array_key_exists('longitude', $data)) {
                $lat = trim((string) ($data['latitude'] ?? ''));
                $lng = trim((string) ($data['longitude'] ?? ''));
                // Location attendance needs the point: it cannot be taken
                // away while the school's switch is on.
                if (($lat === '' || $lng === '') && $school->latitude !== null
                    && StaffLocationSetting::current()->is_enabled) {
                    throw DomainRefusal::forField('latitude', __('Attendance by location is on, so the school location cannot be cleared. Switch it off on Attendance by location first.'));
                }

                $school->update($lat === '' || $lng === ''
                    ? ['latitude' => null, 'longitude' => null]
                    : ['latitude' => round((float) $lat, 7), 'longitude' => round((float) $lng, 7)]);
            }

            // Only when the caller sends them, like the prefix above.
            if (array_key_exists('boards', $data)) {
                $this->syncBoards($school->refresh(), (array) $data['boards']);
            }

            $this->context->forget();
            // Board-only list values (ICSE's groups) follow the board.
            app(LookupCatalogue::class)->forget();

            return $school->refresh();
        });
    }

    /**
     * The boards the school offers: the codes ticked on School details, and
     * always the main board. A board still held by a student cannot be taken
     * off - the student would be left on a board the school does not teach.
     *
     * @param  list<string>  $codes  values of the 'board' list
     *
     * @throws DomainRefusal when a board being removed still has students
     */
    public function syncBoards(School $school, array $codes): void
    {
        DB::transaction(function () use ($school, $codes) {
            $catalogue = app(LookupCatalogue::class);

            $ids = collect($codes)
                ->filter(fn ($code) => is_string($code) && $code !== '')
                ->map(fn (string $code) => $catalogue->id('board', $code))
                ->push($school->board_id ? (int) $school->board_id : null)
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()->values()->all();

            $removed = array_diff($school->offeredBoardIds(), $ids);

            foreach ($removed as $boardId) {
                $count = Student::query()
                    ->where('school_id', $school->id)
                    ->where('board_id', $boardId)
                    ->count();

                if ($count > 0) {
                    throw DomainRefusal::forField('boards', trans_choice(
                        '{1}1 student is on :board — move them first.|[2,*]:count students are on :board — move them first.',
                        $count,
                        ['count' => $count, 'board' => $catalogue->label($boardId) ?? __('that board')],
                    ));
                }
            }

            $school->boards()->sync($ids);
            $school->unsetRelation('boards');
        });
    }

    public function replaceLogo(School $school, UploadedFile $logo): void
    {
        $previous = $school->logo_path;
        $previousDisk = $school->logo_disk;

        // Same handler as every other upload: WebP, at least 25% smaller,
        // private disk, byte-sniffed.
        $stored = $this->uploads->store($logo, 'school/logo');

        $school->forceFill(['logo_disk' => $stored->disk, 'logo_path' => $stored->path])->save();

        if ($previous) {
            $this->uploads->delete($previous, $previousDisk);
        }
    }

    /**
     * The print header - a letterhead image the school lays out itself. Same
     * upload handler as everything else.
     */
    public function replacePrintHeader(School $school, UploadedFile $header): void
    {
        $previous = $school->print_header_path;
        $previousDisk = $school->print_header_disk;

        $stored = $this->uploads->store($header, 'school/print-header');

        $school->forceFill(['print_header_disk' => $stored->disk, 'print_header_path' => $stored->path])->save();

        if ($previous) {
            $this->uploads->delete($previous, $previousDisk);
        }

        $this->context->forget();
        Letterhead::forget();
    }

    public function removePrintHeader(School $school): void
    {
        if (! $school->print_header_path) {
            return;
        }

        $this->uploads->delete($school->print_header_path, $school->print_header_disk);

        $school->forceFill(['print_header_disk' => null, 'print_header_path' => null])->save();

        $this->context->forget();
        Letterhead::forget();
    }

    public function removeLogo(School $school): void
    {
        if (! $school->logo_path) {
            return;
        }

        $this->uploads->delete($school->logo_path, $school->logo_disk);

        $school->forceFill(['logo_disk' => null, 'logo_path' => null])->save();
    }
}
