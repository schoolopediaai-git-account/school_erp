<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\Library\LibraryIssue;
use App\Models\User;
use App\Services\IncompleteDataService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Reports -> Students · class-wise, "Library books": each student on the roll
 * by the books they have out right now, from any of the school's libraries.
 *
 * Read as the library reads it (LibraryIssue): a book is out while its issue
 * is open - not returned, not cancelled (LibraryIssue::scopeOpen) - and it is
 * overdue once today is past its return date (LibraryIssue::scopeOverdue,
 * LibraryOverdueService::overdue's "past due" band: due_on before today). A
 * book due back today is still on time.
 *
 * A book counts whatever session it was lent in: a book lent in March and
 * still out in April is still out. No filters.
 */
class LibraryBreakdown implements Breakdown
{
    public const OVERDUE = 'overdue';

    public const OUT = 'out';

    public const NONE = 'none';

    public function __construct(private readonly IncompleteDataService $incomplete) {}

    public function key(): string
    {
        return 'library';
    }

    public function label(): string
    {
        return __('Library books');
    }

    public function filters(): array
    {
        return [];
    }

    public function defaults(): array
    {
        return [];
    }

    public function values(array $filters): array
    {
        return [
            self::OVERDUE => __('Has a book overdue'),
            self::OUT => __('Has a book, on time'),
            self::NONE => __('No book out'),
        ];
    }

    public function mutedValues(): array
    {
        return [self::NONE];
    }

    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array
    {
        $group = $by === 'section' ? 'enrollments.section_id' : 'enrollments.school_class_id';
        $counts = [];

        $rows = $this->incomplete->roll($for, $classId, $sectionId)
            ->toBase()
            ->leftJoinSub($this->perStudent(), 'books', 'books.student_id', '=', 'students.id')
            ->selectRaw("{$group} as grp, ".self::valueSql().' as val, count(*) as students')
            ->groupByRaw('grp, val')
            ->get();

        foreach ($rows as $row) {
            $grp = (int) $row->grp;
            $counts[$grp][(string) $row->val] = ($counts[$grp][(string) $row->val] ?? 0) + (int) $row->students;
        }

        return $counts;
    }

    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder
    {
        $query = $this->incomplete->roll($for, $classId, $sectionId)
            ->leftJoinSub($this->perStudent(), 'books', 'books.student_id', '=', 'students.id');

        if (array_key_exists($value, $this->values($filters))) {
            $query->whereRaw(self::valueSql().' = ?', [$value]);
        } else {
            $query->whereRaw('1 = 0');
        }

        return Breakdowns::inListOrder($query);
    }

    public function listColumns(array $filters, iterable $students): array
    {
        $ids = [];

        foreach ($students as $student) {
            $ids[] = (int) $student->id;
        }

        $books = $ids === [] ? collect() : $this->perStudent()
            ->whereIn('library_members.student_id', $ids)
            ->get()
            ->keyBy(fn (object $row) => (int) $row->student_id);

        $columns = [__('Books out') => [], __('Overdue') => [], __('Oldest due date') => []];

        foreach ($ids as $id) {
            $row = $books->get($id);

            $columns[__('Books out')][$id] = (string) (int) ($row->books_out ?? 0);
            $columns[__('Overdue')][$id] = (string) (int) ($row->overdue ?? 0);
            $columns[__('Oldest due date')][$id] = ($row->oldest_due ?? null) !== null
                ? Carbon::parse($row->oldest_due)->format('d/m/Y')
                : '—';
        }

        return $columns;
    }

    /**
     * One row per student with a book out: student_id, books_out, overdue,
     * oldest_due. LibraryIssue carries the school scope.
     */
    private function perStudent(): QueryBuilder
    {
        return LibraryIssue::query()
            ->open()
            ->join('library_members', 'library_members.id', '=', 'library_issues.library_member_id')
            ->whereNotNull('library_members.student_id')
            ->selectRaw(
                'library_members.student_id, COUNT(*) AS books_out, '
                .'SUM(CASE WHEN library_issues.due_on < ? THEN 1 ELSE 0 END) AS overdue, '
                .'MIN(library_issues.due_on) AS oldest_due',
                [today()->toDateString()],
            )
            ->groupBy('library_members.student_id')
            ->toBase();
    }

    /** The value a roll row falls in, from the joined books row (none when there is no row). */
    private static function valueSql(): string
    {
        return "(CASE WHEN COALESCE(books.overdue, 0) > 0 THEN '".self::OVERDUE."'"
            ." WHEN COALESCE(books.books_out, 0) > 0 THEN '".self::OUT."'"
            ." ELSE '".self::NONE."' END)";
    }
}
