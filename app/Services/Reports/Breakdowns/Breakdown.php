<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * One kind of Reports -> Students · class-wise: what the students on this
 * session's roll are split into (a gender, an attendance band, a grade, a
 * fee state ...), class by class or section by section, and the students
 * behind each count. The page draws every kind the same way - bars per
 * class, a donut and bars per section, then the list - so a new kind is one
 * class registered in Breakdowns::KINDS, never a new screen.
 *
 * Who is on the roll is always IncompleteDataService::roll($for, $class,
 * $section): live students, an ACTIVE enrolment this session, TeachingScope
 * for a teacher. A breakdown only says which group each of them falls in.
 *
 * Value keys are strings. Every student on the roll falls in exactly one
 * value, so the groups of a class add up to its roll; a student with nothing
 * to go on (no attendance marked, no result yet) is in a "none" value, shown
 * last and drawn muted.
 *
 * $filters are this kind's own, by the names filters() declares, already
 * checked against them (Breakdowns::clean()).
 */
interface Breakdown
{
    /** The kind's key in the URL: 'details', 'attendance', 'result' ... */
    public function key(): string;

    /** The Report dropdown's label. */
    public function label(): string;

    /**
     * The filters this kind adds next to Class and Section, in order:
     * name => ['label' => ..., 'type' => 'select'|'date', 'options' => [value => label] (select only)].
     * Options come from tables (lookups, exams, subjects ...), never typed lists.
     *
     * @return array<string, array{label: string, type: string, options?: array<string, string>}>
     */
    public function filters(): array;

    /**
     * A sensible starting value for each filter: the first exam that has
     * results, this session's start to today, gender ...
     *
     * @return array<string, string|null>
     */
    public function defaults(): array;

    /**
     * The values in order, the "none" value last.
     *
     * @param  array<string, string|null>  $filters
     * @return array<string, string> value key => label
     */
    public function values(array $filters): array;

    /**
     * The value keys drawn muted (grey) - the "none" value.
     *
     * @return list<string>
     */
    public function mutedValues(): array;

    /**
     * How many students fall in each value, group by group. A handful of
     * grouped queries, never one per student.
     *
     * @param  array<string, string|null>  $filters
     * @param  'class'|'section'  $by
     * @return array<int, array<string, int>> class or section id (0 = no section) => value key => students
     */
    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array;

    /**
     * The students in one value, ordered by class, section, roll no, name.
     *
     * @param  array<string, string|null>  $filters
     * @return Builder<Student>
     */
    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder;

    /**
     * Extra columns for the student list (after name, admission no, class,
     * roll no): heading => cell, given the page of students already
     * fetched - so one query per page, not per row.
     *
     * @param  array<string, string|null>  $filters
     * @param  iterable<Student>  $students
     * @return array<string, array<int, string>> heading => student id => cell text
     */
    public function listColumns(array $filters, iterable $students): array;
}
