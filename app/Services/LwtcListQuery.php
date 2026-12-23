<?php

namespace App\Services;

use App\Models\LwtcStudent;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fees -> LWTC students: the list behind the screen (Left Without TC).
 *
 * One row per LWTC student, with what the school typed as due, what has been
 * received on receipts that are not cancelled, and the balance. The class
 * and section are the student's enrolment in the session being looked at.
 * The screen only holds the filters and calls this; LwtcService does every
 * change.
 */
final class LwtcListQuery
{
    /** Open rows, or the ones made active again. */
    public const OPEN = 'open';

    public const REACTIVATED = 'reactivated';

    /** The columns a heading can sort by. */
    public const SORTS = ['name', 'admission', 'class', 'marked', 'due', 'received', 'balance', 'last'];

    private const CHUNK = 500;

    /**
     * @param  array{state?: string|null, search?: string|null, class?: int|null, section?: int|null, sort?: string|null, dir?: string|null}  $filters
     * @return LengthAwarePaginator<int, LwtcStudent>
     */
    public function page(array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $query = $this->sorted($this->filtered($filters), $filters['sort'] ?? 'marked', $filters['dir'] ?? 'desc');

        return $query
            ->with([
                // Father's name and mobile, else the mother's (owner, 2026-11-23).
                'student.father.relationshipLookup',
                'student.mother.relationshipLookup',
                'student.currentEnrollment.schoolClass',
                'student.currentEnrollment.section',
            ])
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * The list as an Excel file: every row the filters match (all pages), in
     * the screen's order, then the totals line the table shows under it.
     * Money goes in as numbers so Excel can add it up.
     *
     * @param  array{state?: string|null, search?: string|null, class?: int|null, section?: int|null, sort?: string|null, dir?: string|null}  $filters
     */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->writeWorkbook('php://output', $filters), $fileName, ['Content-Type' => Sheet::MIME]);
    }

    /** @param  array{state?: string|null, search?: string|null, class?: int|null, section?: int|null, sort?: string|null, dir?: string|null}  $filters */
    public function writeWorkbook(string $target, array $filters): void
    {
        Sheet::writeBook($target, [
            ['name' => __('LWTC students'), 'headings' => $this->headings($filters), 'rows' => $this->lines($filters), 'widths' => [1 => 28, 4 => 24]],
        ], letterhead: true);
    }

    /**
     * @param  array{state?: string|null}  $filters
     * @return list<string>
     */
    public function headings(array $filters): array
    {
        $headings = [
            __('Student'), __('Adm. no'), __('Class'), __('Parent'), __('Marked on'),
            __('Due'), __('Received'), __('Balance'), __('Status'), __('Last received'),
        ];

        if (self::isReactivated($filters)) {
            $headings[] = __('Active again since');
        }

        return $headings;
    }

    /**
     * One line a student, in the order of headings(), then the totals.
     *
     * @param  array{state?: string|null, search?: string|null, class?: int|null, section?: int|null, sort?: string|null, dir?: string|null}  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function lines(array $filters): \Generator
    {
        $reactivated = self::isReactivated($filters);
        $query = $this->sorted($this->filtered($filters), $filters['sort'] ?? 'marked', $filters['dir'] ?? 'desc')
            ->with([
                // Father's name and mobile, else the mother's (owner, 2026-11-23).
                'student.father.relationshipLookup',
                'student.mother.relationshipLookup',
                'student.currentEnrollment.schoolClass',
                'student.currentEnrollment.section',
            ]);

        foreach ($query->lazy(self::CHUNK) as $row) {
            yield $this->line($row, $reactivated);
        }

        $totals = $this->totals($filters);
        $total = [__('Total'), null, null, null, null, $totals['due'], $totals['received'], $totals['balance'], null, null];

        if ($reactivated) {
            $total[] = null;
        }

        yield $total;
    }

    /** @return list<string|int|float|null> */
    public function line(LwtcStudent $row, bool $reactivated = false): array
    {
        $student = $row->student;
        $enrollment = $student?->currentEnrollment;
        $due = round((float) $row->due_amount, 2);
        $received = round((float) $row->received(), 2);
        $balance = round($due - $received, 2);
        // received_at is typed on the school's clock (IST) and kept as typed.
        $last = $row->last_received_at ? Carbon::parse($row->last_received_at) : null;

        $class = $enrollment?->schoolClass
            ? $enrollment->schoolClass->name.($enrollment->section ? ' - '.$enrollment->section->name : '')
            : __('Not in this session');

        $line = [
            $student?->fullName(),
            $student?->admission_no,
            $class,
            $student?->namedParentLine(),
            $row->marked_on->format('d/m/Y'),
            $due,
            $received,
            $balance,
            self::status($due, $received, $balance),
            $last?->format('d/m/Y h:i A'),
        ];

        if ($reactivated) {
            $line[] = $row->reactivated_at?->format('d/m/Y');
        }

        return $line;
    }

    /** The word the Balance cell shows under the figure. */
    private static function status(float $due, float $received, float $balance): ?string
    {
        return match (true) {
            $due > 0 && $balance <= 0 => __('Fully paid'),
            $received > 0 => __('Part paid'),
            $due <= 0 => __('No due typed'),
            default => null,
        };
    }

    /** @param  array{state?: string|null}  $filters */
    private static function isReactivated(array $filters): bool
    {
        return ($filters['state'] ?? self::OPEN) === self::REACTIVATED;
    }

    /**
     * The totals row: every row the filters match, not just this page.
     *
     * @param  array{state?: string|null, search?: string|null, class?: int|null, section?: int|null}  $filters
     * @return array{students: int, due: float, received: float, balance: float}
     */
    public function totals(array $filters): array
    {
        $rows = $this->filtered($filters)->get();
        $due = (float) $rows->sum(fn (LwtcStudent $row) => (float) $row->due_amount);
        $received = (float) $rows->sum(fn (LwtcStudent $row) => (float) $row->received());

        return [
            'students' => $rows->count(),
            'due' => round($due, 2),
            'received' => round($received, 2),
            'balance' => round($due - $received, 2),
        ];
    }

    /** @return array{open: int, reactivated: int} how many on each tab */
    public function counts(): array
    {
        return [
            self::OPEN => LwtcStudent::query()->open()->count(),
            self::REACTIVATED => LwtcStudent::query()->whereNotNull('reactivated_at')->count(),
        ];
    }

    /**
     * @param  array{state?: string|null, search?: string|null, class?: int|null, section?: int|null}  $filters
     * @return Builder<LwtcStudent>
     */
    private function filtered(array $filters): Builder
    {
        $sessionId = app(SchoolContext::class)->sessionId() ?? 0;
        $search = trim((string) ($filters['search'] ?? ''));
        $class = $filters['class'] ?? null;
        $section = $class ? ($filters['section'] ?? null) : null;

        return LwtcStudent::query()
            ->select('lwtc_students.*')
            ->join('students', 'students.id', '=', 'lwtc_students.student_id')
            ->whereNull('students.deleted_at')
            // Received: receipts that are not cancelled (received_sum, which
            // the model's received() reads), so the page and the totals read
            // the same figure.
            ->withReceived()
            ->selectSub(
                'select max(r.received_at) from lwtc_receipts r where r.lwtc_student_id = lwtc_students.id and r.cancelled_at is null',
                'last_received_at',
            )
            ->when(
                ($filters['state'] ?? self::OPEN) === self::REACTIVATED,
                fn (Builder $q) => $q->whereNotNull('lwtc_students.reactivated_at'),
                fn (Builder $q) => $q->whereNull('lwtc_students.reactivated_at'),
            )
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search) {
                $like = '%'.$search.'%';
                $w->where('students.first_name', 'like', $like)
                    ->orWhere('students.last_name', 'like', $like)
                    ->orWhereRaw("CONCAT_WS(' ', students.first_name, students.middle_name, students.last_name) like ?", [$like])
                    ->orWhere('students.admission_no', 'like', $like);
            }))
            ->when($class, fn (Builder $q) => $q->whereExists(fn ($e) => $e
                ->selectRaw('1')
                ->from('enrollments')
                ->whereColumn('enrollments.student_id', 'lwtc_students.student_id')
                ->where('enrollments.academic_session_id', $sessionId)
                ->where('enrollments.school_class_id', $class)
                ->when($section, fn ($s) => $s->where('enrollments.section_id', $section))));
    }

    /**
     * In the order the headings ask for. Blank values last either way; the
     * class sorts in teaching order, not A to Z.
     *
     * @param  Builder<LwtcStudent>  $query
     * @return Builder<LwtcStudent>
     */
    private function sorted(Builder $query, ?string $sort, ?string $dir): Builder
    {
        $dir = $dir === 'asc' ? 'asc' : 'desc';
        $sessionId = (int) (app(SchoolContext::class)->sessionId() ?? 0);
        $received = '(select coalesce(sum(r.amount), 0) from lwtc_receipts r where r.lwtc_student_id = lwtc_students.id and r.cancelled_at is null)';

        $blankLast = fn (Builder $q, string $expression): Builder => $q
            ->orderByRaw("({$expression}) IS NULL")
            ->orderByRaw("{$expression} {$dir}");

        match (in_array($sort, self::SORTS, true) ? $sort : 'marked') {
            'name' => $query->orderBy('students.first_name', $dir)->orderBy('students.last_name', $dir),
            'admission' => $query->orderBy('students.admission_no', $dir),
            'class' => $blankLast($query, "(select c.sequence from enrollments e join school_classes c on c.id = e.school_class_id where e.student_id = lwtc_students.student_id and e.academic_session_id = {$sessionId} limit 1)"),
            'due' => $query->orderBy('lwtc_students.due_amount', $dir),
            'received' => $query->orderByRaw("{$received} {$dir}"),
            'balance' => $query->orderByRaw("(lwtc_students.due_amount - {$received}) {$dir}"),
            'last' => $blankLast($query, '(select max(r.received_at) from lwtc_receipts r where r.lwtc_student_id = lwtc_students.id and r.cancelled_at is null)'),
            'marked' => $query->orderBy('lwtc_students.marked_on', $dir),
        };

        return $query->orderBy('lwtc_students.id', 'desc');
    }
}
