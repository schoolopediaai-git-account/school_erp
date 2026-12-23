<?php

namespace App\Services\Chatbot\Query;

use App\Models\Enrollment;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * One named, safe view of school data the chatbot may query
 * (chatbot-rag-plan.md §4). Claude sees only its name and columns; the
 * rows come from source(), which our code builds for the person asking and
 * puts in front of Claude's SELECT as a CTE (wall 3).
 *
 * A dataset never lists Aadhaar, a phone, an address, a password, a token,
 * a bank detail, a salary or the board (board-entered-never-shown).
 */
abstract class Dataset
{
    /** 'ds_students' - always ds_ + snake case. */
    abstract public function name(): string;

    /** @return list<string> abilities; any one lets a person use it (Access::allowsAny) */
    abstract public function abilities(): array;

    /** The licence module key, null = always on. */
    abstract public function module(): ?string;

    /** One line about what a row is, for the menu Claude reads. */
    abstract public function description(): string;

    /** @return array<string, array{type: string, meaning: string}> column => type (int|string|date|decimal|bool) + one line */
    abstract public function columns(): array;

    /**
     * The CTE body for this person: already limited to school, session,
     * soft deletes and the person's scope. Its select list is exactly
     * columns(), in that order.
     */
    abstract public function source(User $user): Builder;

    /** @return list<string> */
    public function columnNames(): array
    {
        return array_keys($this->columns());
    }

    protected function sessionId(): int
    {
        return (int) (app(SchoolContext::class)->sessionId() ?? 0);
    }

    protected function schoolId(): int
    {
        return (int) (app(SchoolContext::class)->schoolId() ?? 0);
    }

    /**
     * This session's enrolments on the roll (Enrollment::onRoll: ACTIVE, the
     * student not removed, not LWTC, not TC taken) of the class-sections this
     * person may see (TeachingScope: only teacher and class_teacher are kept
     * to their classes; every other staff role sees every class), with the
     * student, class and section joined as st, c and sec.
     *
     * @return EloquentBuilder<Enrollment>
     */
    protected function rollFor(User $user): EloquentBuilder
    {
        $sessionId = $this->sessionId();

        $query = Enrollment::query()->onRoll($sessionId);
        app(TeachingScope::class)->onEnrollments($query, $user, $sessionId, 'enrollments');

        return $query
            ->join('students as st', 'st.id', '=', 'enrollments.student_id')
            ->join('school_classes as c', 'c.id', '=', 'enrollments.school_class_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 'enrollments.section_id')
            ->where('st.school_id', $this->schoolId())
            ->whereNull('st.deleted_at');
    }

    /** "first middle last" AS name, as every list shows a student's name. */
    protected function studentName(string $alias = 'st'): Expression
    {
        return DB::raw("TRIM(CONCAT_WS(' ', {$alias}.first_name, NULLIF({$alias}.middle_name, ''), NULLIF({$alias}.last_name, ''))) AS name");
    }

    /** RTE AS is_rte, as Student::isRte() reads it: ticked, or RTE as the concession. */
    protected function isRte(string $alias = 'st'): Expression
    {
        $rte = (int) (app(LookupCatalogue::class)->find('concession_type', 'RTE') ?? 0);

        return DB::raw("CASE WHEN {$alias}.is_rte = 1 OR {$alias}.concession_type_id = {$rte} THEN 1 ELSE 0 END AS is_rte");
    }
}
