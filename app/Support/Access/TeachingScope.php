<?php

namespace App\Support\Access;

use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Which students a person may see: everybody's, or only those of their own
 * class.
 *
 * Only the teacher roles (CLASS_LIMITED_ROLES) are kept to a class: they see
 * only the class-sections they are **class teacher** of for the session they
 * are working in (Academics -> Class teachers), unless they are given
 * `students.all`. A teacher who is class teacher of nothing sees nobody, which
 * is the safe answer. Every other member of staff sees every class on whichever
 * pages they are given - a page given to a clerk is a page of the whole school
 * (owner, 2026-11-05). Which pages they open is still Permissions' to say.
 *
 * A **subject teacher** does not get the class's students this way. They get
 * their own subject only - its homework, its marks - in the class-sections
 * they teach it (subjects(), allowsSubject(), onSubjects()). A subject
 * teacher named for a whole class (no section) covers every section of it.
 * Marks entry keeps its own copy of that rule (MarkEntryService::teaching).
 *
 * A parent's login is not answered here: it is handed to ParentScope, which
 * keeps the parent's own rule - their children, never a whole class. Every
 * screen still asks this one class, so none of them can forget the parents.
 *
 * One rule, read by every screen and API endpoint that lists or opens a
 * student, so "the teacher cannot see Class VIII" is not true on the list and
 * false on the parents page.
 */
class TeachingScope
{
    public const ALL = 'students.all';

    /**
     * The roles that see only their own class. A parent's and a student's are
     * here so that a login with no guardian row behind it still sees nobody.
     */
    private const CLASS_LIMITED_ROLES = ['teacher', 'class_teacher', 'parent', 'student'];

    /** @var array<string, Collection<int, array{class: int, section: ?int}>> */
    private array $memo = [];

    public function __construct(private readonly ParentScope $parents) {}

    /** After a class or subject teacher changes, and between tests. */
    public function forget(): void
    {
        $this->memo = [];
        $this->parents->forget();
    }

    public function seesEverything(?User $user): bool
    {
        // A member of staff using the app as a parent (ViewAs) sees their
        // own children only, whatever their staff role could see.
        if (app(ViewAs::class)->isParent($user)) {
            return false;
        }

        if (Abilities::allows($user, self::ALL)) {
            return true;
        }

        $role = $user?->role?->code;

        return $role !== null
            && ! in_array($role, self::CLASS_LIMITED_ROLES, true)
            && ! $this->parents->isParent($user);
    }

    /** A parent's login, answered by ParentScope rather than here. */
    public function isParent(?User $user): bool
    {
        return ! $this->seesEverything($user) && $this->parents->isParent($user);
    }

    /**
     * Null: every class. Otherwise the class-sections this person is class
     * teacher of; a null section means the whole class. A parent, and a
     * subject teacher who is class teacher of nothing, get none.
     *
     * @return Collection<int, array{class: int, section: ?int}>|null
     */
    public function sections(?User $user, ?int $sessionId = null): ?Collection
    {
        if ($this->seesEverything($user)) {
            return null;
        }

        return $this->classTeacherSections($user, $sessionId);
    }

    /**
     * Null: every subject everywhere. Otherwise the subjects this person is
     * subject teacher of, this session, with the class-section each is
     * taught in; a null section means every section of the class.
     *
     * @return Collection<int, array{class: int, section: ?int, subject: int}>|null
     */
    public function subjects(?User $user, ?int $sessionId = null): ?Collection
    {
        if ($this->seesEverything($user)) {
            return null;
        }

        $sessionId ??= app(SchoolContext::class)->sessionId();
        $staffId = $user?->staff?->id;

        if (! $staffId || ! $sessionId || $this->parents->isParent($user)) {
            return collect();
        }

        return $this->memo["st:{$staffId}:{$sessionId}"] ??= SubjectTeacher::query()
            ->where('academic_session_id', $sessionId)
            ->where('staff_id', $staffId)
            ->get(['school_class_id', 'section_id', 'subject_id'])
            ->map(fn ($row) => [
                'class' => (int) $row->school_class_id,
                'section' => $row->section_id ? (int) $row->section_id : null,
                'subject' => (int) $row->subject_id,
            ])
            ->values();
    }

    /**
     * Whether this person may read and enter one subject's work in a
     * class-section: its class teacher (every subject of their own class),
     * or that subject's teacher there. Work with no subject is the class
     * teacher's alone.
     */
    public function allowsSubject(?User $user, int $classId, ?int $sectionId, ?int $subjectId, ?int $sessionId = null): bool
    {
        if ($this->allowsSection($user, $classId, $sectionId, $sessionId)) {
            return true;
        }

        return $subjectId !== null && $this->subjects($user, $sessionId)->contains(
            fn (array $s) => $s['class'] === $classId && $s['subject'] === $subjectId
                && ($s['section'] === null || $s['section'] === $sectionId),
        );
    }

    /**
     * The subjects this person may enter work for in one class-section, as
     * allowsSubject() answers it. Null: every subject (class teacher of it,
     * or `students.all`).
     *
     * @return list<int>|null
     */
    public function subjectIdsIn(?User $user, int $classId, ?int $sectionId, ?int $sessionId = null): ?array
    {
        if ($this->allowsSection($user, $classId, $sectionId, $sessionId)) {
            return null;
        }

        return $this->subjects($user, $sessionId)
            ->filter(fn (array $s) => $s['class'] === $classId && ($s['section'] === null || $s['section'] === $sectionId))
            ->pluck('subject')->unique()->values()->all();
    }

    /**
     * Narrow a query with school_class_id, section_id and subject_id -
     * homework - to the rows this person may see: every row of a section they
     * are class teacher of, and their own subject's rows where they teach it.
     * A parent's rows are not answered here.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function onSubjects(Builder|Relation $query, ?User $user, ?int $sessionId = null, string $table = ''): Builder|Relation
    {
        if ($this->seesEverything($user)) {
            return $query;
        }

        $rows = $this->classTeacherSections($user, $sessionId)->concat($this->subjects($user, $sessionId));

        if ($rows->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $prefix = $table !== '' ? $table.'.' : '';

        return $query->where(function (Builder $any) use ($rows, $prefix) {
            foreach ($rows as $s) {
                $any->orWhere(function (Builder $one) use ($s, $prefix) {
                    $one->where($prefix.'school_class_id', $s['class']);

                    if ($s['section'] !== null) {
                        $one->where($prefix.'section_id', $s['section']);
                    }

                    if (isset($s['subject'])) {
                        $one->where($prefix.'subject_id', $s['subject']);
                    }
                });
            }
        });
    }

    /**
     * The class-sections this person is **class teacher** of, this session -
     * only those, whatever else they may see. What sections() answers for a
     * teacher, and on its own for a page that is the class teacher's own view
     * of their class (the library's late books, read only: LIBRARY_PLAN.md
     * §12). Subject teaching does not count, and neither does `students.all`:
     * seeing every class is not being their class teacher.
     *
     * @return Collection<int, array{class: int, section: ?int}>
     */
    public function classTeacherSections(?User $user, ?int $sessionId = null): Collection
    {
        $sessionId ??= app(SchoolContext::class)->sessionId();
        $staffId = $user?->staff?->id;

        if (! $staffId || ! $sessionId || $this->parents->isParent($user)) {
            return collect();
        }

        return $this->memo["ct:{$staffId}:{$sessionId}"] ??= ClassTeacher::query()
            ->where('academic_session_id', $sessionId)
            ->where('staff_id', $staffId)
            ->get(['school_class_id', 'section_id'])
            ->map(fn ($row) => ['class' => (int) $row->school_class_id, 'section' => $row->section_id ? (int) $row->section_id : null])
            ->unique(fn (array $s) => $s['class'].'-'.($s['section'] ?? 'all'))
            ->values();
    }

    /**
     * Narrow a query with school_class_id and section_id to the
     * class-sections this person is class teacher of (classTeacherSections);
     * nothing when they are class teacher of none.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function onClassTeacherEnrollments(Builder|Relation $query, ?User $user, ?int $sessionId = null, string $table = ''): Builder|Relation
    {
        $sections = $this->classTeacherSections($user, $sessionId);

        if ($sections->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $prefix = $table !== '' ? $table.'.' : '';

        return $query->where(function (Builder $any) use ($sections, $prefix) {
            foreach ($sections as $s) {
                $any->orWhere(function (Builder $one) use ($s, $prefix) {
                    $one->where($prefix.'school_class_id', $s['class']);

                    if ($s['section'] !== null) {
                        $one->where($prefix.'section_id', $s['section']);
                    }
                });
            }
        });
    }

    /**
     * The students of the class-sections this person is class teacher of,
     * this session, as a subquery of student ids - for whereIn().
     *
     * @return Builder<Enrollment>
     */
    public function classTeacherStudentIds(?User $user, ?int $sessionId = null): Builder
    {
        $sessionId ??= app(SchoolContext::class)->sessionId();

        return $this->onClassTeacherEnrollments(
            Enrollment::query()->select('student_id')->where('academic_session_id', $sessionId ?? 0),
            $user,
            $sessionId,
        );
    }

    /** @return list<int>|null the classes this person may open; null for all */
    public function classIds(?User $user, ?int $sessionId = null): ?array
    {
        return $this->sections($user, $sessionId)?->pluck('class')->unique()->values()->all();
    }

    public function allowsSection(?User $user, int $classId, ?int $sectionId, ?int $sessionId = null): bool
    {
        $sections = $this->sections($user, $sessionId);

        return $sections === null || $sections->contains(
            fn (array $s) => $s['class'] === $classId && ($s['section'] === null || $s['section'] === $sectionId),
        );
    }

    /**
     * One student's own record in a class - a result, a report card: the
     * class teacher of that class-section, or the student's parent.
     */
    public function allowsRecord(?User $user, int $studentId, int $classId, ?int $sectionId, ?int $sessionId = null): bool
    {
        if ($this->isParent($user)) {
            return in_array($studentId, $this->parents->childIds($user) ?? [], true);
        }

        return $this->allowsSection($user, $classId, $sectionId, $sessionId);
    }

    /** Whether this person may see this student - in the session they are working in. */
    public function allowsStudent(?User $user, Student $student, ?int $sessionId = null): bool
    {
        if ($this->seesEverything($user)) {
            return true;
        }

        if ($this->isParent($user)) {
            return $this->parents->allowsStudent($user, $student);
        }

        $sessionId ??= app(SchoolContext::class)->sessionId();

        return $this->onEnrollments($student->enrollments()->where('academic_session_id', $sessionId)->getQuery(), $user, $sessionId)->exists();
    }

    public function authorizeStudent(?User $user, Student $student, ?int $sessionId = null): void
    {
        abort_unless($this->allowsStudent($user, $student, $sessionId), 403, $this->isParent($user)
            ? __('This is not one of your children.')
            : __('This student is not in your class.'));
    }

    /**
     * Narrow a query on students to those this person may see: enrolled this
     * session in a class-section they are class teacher of - or, for a
     * parent, their children.
     */
    public function onStudents(Builder|Relation $query, ?User $user, ?int $sessionId = null): Builder|Relation
    {
        if ($this->seesEverything($user)) {
            return $query;
        }

        if ($this->isParent($user)) {
            return $this->parents->onStudents($query, $user);
        }

        $sessionId ??= app(SchoolContext::class)->sessionId();

        return $query->whereHas('enrollments', fn (Builder $e) => $this->onEnrollments(
            $e->where('academic_session_id', $sessionId),
            $user,
            $sessionId,
        ));
    }

    /**
     * Narrow a query that has school_class_id and section_id - enrollments,
     * attendance, results - to the class-sections this person is class
     * teacher of; for a parent, to their children's rows.
     */
    public function onEnrollments(Builder|Relation $query, ?User $user, ?int $sessionId = null, string $table = ''): Builder|Relation
    {
        if ($this->seesEverything($user)) {
            return $query;
        }

        if ($this->isParent($user)) {
            return $this->parents->onEnrollments($query, $user, $table);
        }

        $sections = $this->sections($user, $sessionId);

        if ($sections->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $prefix = $table !== '' ? $table.'.' : '';

        return $query->where(function (Builder $any) use ($sections, $prefix) {
            foreach ($sections as $s) {
                $any->orWhere(function (Builder $one) use ($s, $prefix) {
                    $one->where($prefix.'school_class_id', $s['class']);

                    if ($s['section'] !== null) {
                        $one->where($prefix.'section_id', $s['section']);
                    }
                });
            }
        });
    }
}
