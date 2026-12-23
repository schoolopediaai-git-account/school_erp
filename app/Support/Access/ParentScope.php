<?php

namespace App\Support\Access;

use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Which students a parent's login may see: their own children, and nothing
 * else.
 *
 * A parent's login belongs to one guardian (guardians.user_id), and through
 * the guardian's family (Parent ID) reaches every child of that family,
 * whatever class each is in. Whatever pages the parent role is given on
 * Settings -> Permissions, the data on them is only these children's.
 *
 * A parent never sees a class as a whole: a class list, a register or a
 * section's results holds other people's children, so class-level answers
 * here are always "no", and student-level ones "only your own".
 *
 * Kept apart from TeachingScope, which answers the same questions for staff;
 * TeachingScope hands a parent's login to this class.
 */
class ParentScope
{
    /** @var array<string, list<int>|null> "user id:view" => their children's ids */
    private array $children = [];

    public function forget(): void
    {
        $this->children = [];
    }

    /**
     * Whether this login is a parent's. A member of staff who is also a
     * parent at the school is read as staff - except on the phone app in its
     * Parent view (ViewAs), where they are read as the parent they are.
     */
    public function isParent(?User $user): bool
    {
        return $this->childIds($user) !== null;
    }

    /**
     * Every child of this parent's family. Null when the login is not a
     * parent's.
     *
     * @return list<int>|null
     */
    public function childIds(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        $asParent = app(ViewAs::class)->isParent($user);

        if ($user->staff && ! $asParent) {
            return null;
        }

        $key = $user->id.':'.($asParent ? ViewAs::PARENT : ViewAs::STAFF);

        if (! array_key_exists($key, $this->children)) {
            $familyId = $user->guardian?->family_id;

            $this->children[$key] = $familyId
                ? Student::query()->where('family_id', $familyId)->pluck('id')->map(fn ($id) => (int) $id)->all()
                : null;
        }

        return $this->children[$key];
    }

    public function allowsStudent(User $user, Student $student): bool
    {
        return in_array($student->id, $this->childIds($user) ?? [], true);
    }

    /** Students: only their children. */
    public function onStudents(Builder|Relation $query, User $user): Builder|Relation
    {
        return $query->whereKey($this->childIds($user) ?: [0]);
    }

    /**
     * Where each child sits this session - what homework, set to a section
     * rather than to a child, is read through. A child not enrolled this
     * session is left out.
     *
     * @return Collection<int, array{student: int, class: int, section: int}>
     */
    public function childSections(User $user, int $sessionId): Collection
    {
        return Enrollment::query()
            ->whereIn('student_id', $this->childIds($user) ?: [0])
            ->where('academic_session_id', $sessionId)
            ->whereNotNull('section_id')
            ->get(['student_id', 'school_class_id', 'section_id'])
            ->map(fn (Enrollment $e) => ['student' => (int) $e->student_id, 'class' => (int) $e->school_class_id, 'section' => (int) $e->section_id])
            ->values();
    }

    /**
     * Anything with a student_id - enrolments, attendance, results - narrowed
     * to their children's rows, never the rest of the class.
     */
    public function onEnrollments(Builder|Relation $query, User $user, string $table = ''): Builder|Relation
    {
        $prefix = $table !== '' ? $table.'.' : '';

        return $query->whereIn($prefix.'student_id', $this->childIds($user) ?: [0]);
    }
}
