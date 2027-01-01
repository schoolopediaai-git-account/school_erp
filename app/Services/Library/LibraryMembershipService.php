<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryClass;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who may borrow from a library (LIBRARY_PLAN.md §6).
 *
 *   - **Students.** A student's library is the one serving their class this
 *     session. With the library's auto_membership on (the default), every
 *     student of its classes is a member without a row; otherwise a student
 *     is a member once enrolled - a whole class from the Members page, or
 *     one at the counter.
 *   - **Staff.** Only where the library's staff_allowed is on. Then the same
 *     switch decides (owner, 2026-12-31): with auto_membership on every
 *     active member of staff is a member without a row; with it off they are
 *     added one by one or together, as students are.
 *
 * Either way the member row is made the first time it is needed - an issue,
 * a block - by memberFor(). A row once made stays: a student promoted into
 * the other library's classes keeps theirs, so the books they still hold
 * stay on the old library's list (plan §6, "Class badalne par").
 */
class LibraryMembershipService
{
    /** People the counter's search lists, at most. */
    public const SEARCH_LIMIT = 20;

    public function __construct(private readonly SchoolContext $context) {}

    /** The library serving the student's class this session, if any. */
    public function libraryFor(Student $student): ?Library
    {
        $classId = $this->classIdOf($student);

        if ($classId === null) {
            return null;
        }

        $libraryId = LibraryClass::query()->where('school_class_id', $classId)->value('library_id');

        return $libraryId ? Library::query()->find($libraryId) : null;
    }

    /** Whether they may borrow from the library now (blocked members included - check() stops them). */
    public function isMember(Library $library, Student|Staff $person): bool
    {
        if ($this->rowFor($library, $person) !== null) {
            return true;
        }

        if ($person instanceof Staff) {
            return $this->staffAreAutomatic($library) && $person->status === 'ACTIVE';
        }

        return $library->auto_membership && $this->libraryFor($person)?->id === $library->id;
    }

    /**
     * Whether they are a member of any active library - what puts the
     * library button on the app and My library books in the menu. The same
     * rule as isMember(), over every library: a row of their own, or the
     * library that takes them automatically.
     */
    public function isMemberAnywhere(Student|Staff $person): bool
    {
        $hasRow = LibraryMember::query()
            ->where($person instanceof Student ? 'student_id' : 'staff_id', $person->id)
            ->whereHas('library', fn ($q) => $q->where('is_active', true))
            ->exists();

        if ($hasRow) {
            return true;
        }

        if ($person instanceof Staff) {
            return $person->status === 'ACTIVE' && Library::query()
                ->where('is_active', true)->where('staff_allowed', true)->where('auto_membership', true)
                ->exists();
        }

        $library = $this->libraryFor($person);

        return $library !== null && $library->is_active && $library->auto_membership;
    }

    /** Whether this login's own staff record is a library member. */
    public function userIsMember(?User $user): bool
    {
        return $user?->staff !== null && $this->isMemberAnywhere($user->staff);
    }

    /**
     * Their member row, made now if they have none - which makes them a
     * member if they were not (the counter's "make a member now?"). Refused
     * for a student whose class another library serves, and for staff where
     * staff do not borrow.
     */
    public function memberFor(Library $library, Student|Staff $person): LibraryMember
    {
        if ($row = $this->rowFor($library, $person)) {
            return $row;
        }

        if ($person instanceof Staff) {
            if (! $library->staff_allowed) {
                throw new DomainRefusal(__('Staff cannot take books from :library. Turn this on in Library setup first.', ['library' => $library->name]));
            }
        } else {
            $theirs = $this->libraryFor($person);

            if ($theirs !== null && $theirs->id !== $library->id) {
                throw new DomainRefusal(__(':name’s class belongs to :library.', ['name' => $person->fullName(), 'library' => $theirs->name]));
            }
        }

        $isStudent = $person instanceof Student;

        try {
            return LibraryMember::create([
                'library_id' => $library->id,
                'member_type' => $isStudent ? LibraryMember::TYPE_STUDENT : LibraryMember::TYPE_STAFF,
                'student_id' => $isStudent ? $person->id : null,
                'staff_id' => $isStudent ? null : $person->id,
                'status' => LibraryMember::STATUS_ACTIVE,
                'joined_on' => today()->toDateString(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two counters made it at the same moment: the other one's row is the row.
            return $this->rowFor($library, $person) ?? throw new DomainRefusal(__('Could not make them a member. Please try again.'));
        }
    }

    /**
     * Make these students members - the Members page's class at a time.
     * Students whose class another library serves are left out, and so is
     * anybody already a member.
     *
     * @param  iterable<Student>  $students
     * @return int how many became members
     */
    public function enrol(Library $library, iterable $students): int
    {
        $made = 0;

        DB::transaction(function () use ($library, $students, &$made) {
            foreach ($students as $student) {
                if ($this->rowFor($library, $student) !== null) {
                    continue;
                }

                $theirs = $this->libraryFor($student);

                if ($theirs !== null && $theirs->id !== $library->id) {
                    continue;
                }

                $this->memberFor($library, $student);
                $made++;
            }
        });

        return $made;
    }

    /**
     * Make these members of staff members, skipping anybody who is one.
     *
     * @param  iterable<Staff>  $staff
     * @return int how many became members
     */
    public function enrolStaff(Library $library, iterable $staff): int
    {
        return DB::transaction(function () use ($library, $staff) {
            $made = 0;

            foreach ($staff as $person) {
                if ($this->rowFor($library, $person) === null) {
                    $this->memberFor($library, $person);
                    $made++;
                }
            }

            return $made;
        });
    }

    /** Whether every active member of staff is a member without being added. */
    public function staffAreAutomatic(Library $library): bool
    {
        return $library->staff_allowed && $library->auto_membership;
    }

    /** Stop a member borrowing, with the reason shown at the counter. */
    public function block(LibraryMember $member, string $reason): LibraryMember
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Write the reason. It is shown at the Counter.'));
        }

        $member->update([
            'status' => LibraryMember::STATUS_BLOCKED,
            'block_reason' => mb_substr($reason, 0, 255),
            'blocked_at' => now(),
            'blocked_by' => auth()->id(),
        ]);

        return $member;
    }

    public function unblock(LibraryMember $member): LibraryMember
    {
        $member->update([
            'status' => LibraryMember::STATUS_ACTIVE,
            'block_reason' => null,
            'blocked_at' => null,
            'blocked_by' => null,
        ]);

        return $member;
    }

    /**
     * The counter's search: students and staff by name, admission number or
     * employee code. An exact number comes first. Listed: anybody who is a
     * member, has a member row here, or whose number was typed exactly - the
     * last with a note when they cannot borrow here, so a scan of the wrong
     * card is answered rather than met with nothing. $type (LibraryMember::
     * TYPE_STUDENT / TYPE_STAFF) keeps it to students only or staff only.
     *
     * @return Collection<int, LibraryBorrower>
     */
    public function findBorrower(Library $library, string $term, ?string $type = null): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return collect();
        }

        $sessionId = $this->context->sessionId();
        $libraryClasses = LibraryClass::query()->where('library_id', $library->id)->pluck('school_class_id')->all();
        $rows = LibraryMember::query()->where('library_id', $library->id);
        $studentRows = (clone $rows)->whereNotNull('student_id')->pluck('student_id')->all();

        $students = $type === LibraryMember::TYPE_STAFF ? collect() : Student::query()
            ->search($term)
            ->where('status', 'ACTIVE')
            ->where(function ($q) use ($term, $sessionId, $libraryClasses, $studentRows) {
                $q->where('admission_no', $term)
                    ->orWhereIn('id', $studentRows ?: [0])
                    ->orWhereIn('id', Enrollment::query()
                        ->where('academic_session_id', $sessionId)
                        ->whereIn('school_class_id', $libraryClasses ?: [0])
                        ->select('student_id'));
            })
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderByRaw('admission_no = ? DESC', [$term])
            ->orderBy('first_name')
            ->limit(self::SEARCH_LIMIT)
            ->get();

        $staff = $type !== LibraryMember::TYPE_STUDENT && ($library->staff_allowed || (clone $rows)->whereNotNull('staff_id')->exists())
            ? Staff::query()
                ->search($term)
                ->where('status', 'ACTIVE')
                ->when(! $library->staff_allowed, fn ($q) => $q->whereIn('id', (clone $rows)->whereNotNull('staff_id')->select('staff_id')))
                ->orderByRaw('employee_code = ? DESC', [$term])
                ->orderBy('first_name')
                ->limit(self::SEARCH_LIMIT)
                ->get()
            : collect();

        $members = (clone $rows)
            ->where(fn ($q) => $q->whereIn('student_id', $students->pluck('id')->all() ?: [0])->orWhereIn('staff_id', $staff->pluck('id')->all() ?: [0]))
            ->get();

        $found = collect();

        foreach ($students as $student) {
            $member = $members->first(fn (LibraryMember $m) => $m->student_id === $student->id);
            $member?->setRelation('student', $student);
            $isMember = $member !== null || $this->isMember($library, $student);
            $note = null;

            if (! $isMember) {
                $theirs = $this->libraryFor($student);
                $note = $theirs !== null
                    ? __(':name’s class belongs to :library.', ['name' => $student->fullName(), 'library' => $theirs->name])
                    : __(':name is not a member of :library yet.', ['name' => $student->fullName(), 'library' => $library->name]);
            }

            $found->push(new LibraryBorrower($student, $isMember, $member, $note));
        }

        foreach ($staff as $person) {
            $member = $members->first(fn (LibraryMember $m) => $m->staff_id === $person->id);
            $member?->setRelation('staff', $person);
            $isMember = $member !== null || $this->isMember($library, $person);
            $found->push(new LibraryBorrower($person, $isMember, $member, $isMember
                ? null
                : __(':name is not a member of :library yet.', ['name' => $person->fullName(), 'library' => $library->name])));
        }

        // An exact admission number or employee code first, then by name.
        return $found
            ->sortBy(fn (LibraryBorrower $b) => [strcasecmp((string) $b->memberId(), $term) === 0 ? 0 : 1, $b->name()])
            ->values()
            ->take(self::SEARCH_LIMIT);
    }

    /*
     | The Members page and the counter's class picker (L-12, L-13).
     */

    /** What the Members page says about a person. */
    public const STANDING_MEMBER = 'member';

    public const STANDING_NOT_MEMBER = 'not_member';

    public const STANDING_BLOCKED = 'blocked';

    /**
     * The students this library lists: those of its classes this session,
     * and anybody else with a member row here (a student promoted into the
     * other library's classes, still holding a book from this one). Narrowed
     * to one class - and one section of it - when given.
     *
     * @return Builder<Student>
     */
    public function studentRoster(Library $library, ?int $classId = null, ?int $sectionId = null, string $term = ''): Builder
    {
        $sessionId = $this->context->sessionId();
        $libraryClasses = LibraryClass::query()->where('library_id', $library->id)->pluck('school_class_id')->all();

        return Student::query()
            ->where('status', 'ACTIVE')
            ->search($term)
            ->where(fn ($q) => $q
                ->whereIn('id', Enrollment::query()
                    ->where('academic_session_id', $sessionId ?? 0)
                    ->whereIn('school_class_id', $libraryClasses ?: [0])
                    ->select('student_id'))
                ->orWhereIn('id', LibraryMember::query()
                    ->where('library_id', $library->id)
                    ->whereNotNull('student_id')
                    ->select('student_id')))
            ->when($classId, fn ($q) => $q->whereIn('id', Enrollment::query()
                ->where('academic_session_id', $sessionId ?? 0)
                ->where('school_class_id', $classId)
                ->when($sectionId, fn ($e) => $e->where('section_id', $sectionId))
                ->select('student_id')))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id');
    }

    /**
     * The library's student members. Where every student of its classes is a
     * member by itself that is the whole roster, otherwise those with a
     * member row.
     *
     * @return Builder<Student>
     */
    public function studentMembers(Library $library, ?int $classId = null, ?int $sectionId = null, string $term = ''): Builder
    {
        return $this->studentRoster($library, $classId, $sectionId, $term)
            ->when(! $library->auto_membership, fn ($q) => $q->whereIn('id', $this->studentRows($library)));
    }

    /**
     * Students of the library's classes who are not members yet - none where
     * they become members by themselves.
     *
     * @return Builder<Student>
     */
    public function studentsToAdd(Library $library, ?int $classId = null, ?int $sectionId = null, string $term = ''): Builder
    {
        return $this->studentRoster($library, $classId, $sectionId, $term)
            ->when($library->auto_membership, fn ($q) => $q->whereRaw('1 = 0'))
            ->whereNotIn('id', $this->studentRows($library));
    }

    /**
     * The library's staff members: every active one where they are members by
     * themselves, otherwise those with a member row.
     *
     * @return Builder<Staff>
     */
    public function staffMembers(Library $library, string $term = ''): Builder
    {
        return $this->staffRoster($library, $term)
            ->when(! $this->staffAreAutomatic($library), fn ($q) => $q->whereIn('id', $this->staffRows($library)));
    }

    /**
     * Active staff who are not members yet - none where they need no adding,
     * or cannot borrow.
     *
     * @return Builder<Staff>
     */
    public function staffToAdd(Library $library, string $term = ''): Builder
    {
        return $this->staffRoster($library, $term)
            ->where('status', 'ACTIVE')
            ->when($library->auto_membership || ! $library->staff_allowed, fn ($q) => $q->whereRaw('1 = 0'))
            ->whereNotIn('id', $this->staffRows($library));
    }

    /** @return Builder<LibraryMember> ids of the staff with a member row here */
    private function staffRows(Library $library): Builder
    {
        return LibraryMember::query()
            ->where('library_id', $library->id)
            ->whereNotNull('staff_id')
            ->select('staff_id');
    }

    /** @return Builder<LibraryMember> ids of the students with a member row here */
    private function studentRows(Library $library): Builder
    {
        return LibraryMember::query()
            ->where('library_id', $library->id)
            ->whereNotNull('student_id')
            ->select('student_id');
    }

    /**
     * The staff this library lists: every active member of staff where staff
     * borrow here, otherwise only those who already have a member row.
     *
     * @return Builder<Staff>
     */
    public function staffRoster(Library $library, string $term = ''): Builder
    {
        return Staff::query()
            ->search($term)
            ->where(fn ($q) => $q
                ->when($library->staff_allowed, fn ($s) => $s->where('status', 'ACTIVE'), fn ($s) => $s->whereRaw('1 = 0'))
                ->orWhereIn('id', LibraryMember::query()
                    ->where('library_id', $library->id)
                    ->whereNotNull('staff_id')
                    ->select('staff_id')))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id');
    }

    /**
     * Where each of these people stands with the library - member, not a
     * member, blocked - with their member row and the books they hold from
     * it. One query for the rows and one for the counts, whatever the page
     * size. Students should come with currentEnrollment loaded.
     *
     * @param  iterable<Student|Staff>  $people  all students or all staff
     * @return array<int, array{standing: string, member: ?LibraryMember, books: int, late: int}> keyed by the person's id
     */
    public function standings(Library $library, iterable $people): array
    {
        $people = collect($people);

        if ($people->isEmpty()) {
            return [];
        }

        $isStudent = $people->first() instanceof Student;
        $column = $isStudent ? 'student_id' : 'staff_id';
        $rows = LibraryMember::query()
            ->where('library_id', $library->id)
            ->whereIn($column, $people->pluck('id')->all())
            ->get()
            ->keyBy($column);

        $memberIds = $rows->pluck('id')->all();
        $open = $memberIds === [] ? collect() : LibraryIssue::query()
            ->open()
            ->whereIn('library_member_id', $memberIds)
            ->selectRaw('library_member_id, count(*) as books, sum(case when due_on < ? then 1 else 0 end) as late', [today()->toDateString()])
            ->groupBy('library_member_id')
            ->get()
            ->keyBy('library_member_id');

        $libraryClasses = $isStudent
            ? array_flip(LibraryClass::query()->where('library_id', $library->id)->pluck('school_class_id')->map(fn ($id) => (int) $id)->all())
            : [];

        $standings = [];

        foreach ($people as $person) {
            /** @var LibraryMember|null $row */
            $row = $rows->get($person->id);

            if ($row !== null) {
                $standing = $row->isBlocked() ? self::STANDING_BLOCKED : self::STANDING_MEMBER;
            } elseif ($person instanceof Staff) {
                $standing = $this->staffAreAutomatic($library) && $person->status === 'ACTIVE' ? self::STANDING_MEMBER : self::STANDING_NOT_MEMBER;
            } else {
                $classId = $person->currentEnrollment?->school_class_id;
                $standing = $library->auto_membership && $classId !== null && isset($libraryClasses[(int) $classId])
                    ? self::STANDING_MEMBER
                    : self::STANDING_NOT_MEMBER;
            }

            $counts = $row !== null ? $open->get($row->id) : null;

            $standings[$person->id] = [
                'standing' => $standing,
                'member' => $row,
                'books' => (int) ($counts->books ?? 0),
                'late' => (int) ($counts->late ?? 0),
            ];
        }

        return $standings;
    }

    /**
     * One person as the counter shows them - picked from the class list or
     * opened from a link rather than typed into the search.
     */
    public function borrowerFor(Library $library, Student|Staff $person): LibraryBorrower
    {
        $row = $this->rowFor($library, $person);

        if ($row !== null) {
            $row->setRelation($person instanceof Student ? 'student' : 'staff', $person);

            return new LibraryBorrower($person, true, $row);
        }

        if ($this->isMember($library, $person)) {
            return new LibraryBorrower($person, true);
        }

        if ($person instanceof Staff) {
            return new LibraryBorrower($person, false, null, $library->staff_allowed
                ? ($person->status === 'ACTIVE'
                    ? __(':name is not a member of :library yet.', ['name' => $person->fullName(), 'library' => $library->name])
                    : __(':name is not working here any more.', ['name' => $person->fullName()]))
                : __('Staff cannot take books from :library. Turn this on in Library setup first.', ['library' => $library->name]));
        }

        $theirs = $this->libraryFor($person);

        return new LibraryBorrower($person, false, null, $theirs !== null && $theirs->id !== $library->id
            ? __(':name’s class belongs to :library.', ['name' => $person->fullName(), 'library' => $theirs->name])
            : __(':name is not a member of :library yet.', ['name' => $person->fullName(), 'library' => $library->name]));
    }

    private function rowFor(Library $library, Student|Staff $person): ?LibraryMember
    {
        return LibraryMember::query()
            ->where('library_id', $library->id)
            ->where($person instanceof Student ? 'student_id' : 'staff_id', $person->id)
            ->first();
    }

    private function classIdOf(Student $student): ?int
    {
        $sessionId = $this->context->sessionId();

        if ($sessionId === null) {
            return null;
        }

        $classId = Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->where('student_id', $student->id)
            ->value('school_class_id');

        return $classId !== null ? (int) $classId : null;
    }
}
