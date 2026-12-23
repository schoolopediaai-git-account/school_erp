<?php

namespace App\Services;

use App\Models\FeeTcAdjustment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * TC fee adjustments: the dues the school closed because a student took a TC
 * without paying ("TC taken" on Collect fees) - on the screen, as an Excel
 * workbook and as a PDF.
 *
 * Read-only. One line per fee_tc_adjustments row (FeeTcAdjustmentService
 * writes them); the figures are the ones kept on the row when the dues were
 * closed, so the report never works them out again. An undone adjustment no
 * longer stands: it is left out unless asked for, and never counted.
 *
 * The class is the student's class in the adjustment's session - the current
 * session, the one the report reads.
 *
 * Filters, everywhere in this class:
 * ['from' => 'Y-m-d', 'to' => 'Y-m-d', 'class_id' => ?int, 'section_id' => ?int,
 *  'search' => ?string, 'company_id' => ?int, 'include_undone' => bool,
 *  'sort' => string, 'dir' => 'asc'|'desc']
 */
class TcFeeAdjustmentReportService
{
    public const SORTS = ['date', 'student', 'adjusted'];

    /** The money columns, in the order they are shown. Labels are English source strings - pass them through __(). */
    #[Words]
    public const MONEY = [
        'assigned_amount' => 'Fees assigned',
        'concession_amount' => 'Concession & waived',
        'paid_amount' => 'Paid',
        'adjusted_fee' => 'Adjusted on TC',
        'adjusted_fine' => 'Late fee closed',
        'after_tc_amount' => 'Fees after TC',
    ];

    /** Rows a PDF is drawn for, at most. Past this the Excel file is the answer. */
    public const PDF_LIMIT = 1500;

    private const CHUNK = 500;

    public function __construct(private readonly SchoolContext $context) {}

    // ---------------------------------------------------------------- lists

    /**
     * The adjustments to list, in the asked order, with what a row needs loaded.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<FeeTcAdjustment>
     */
    public function query(array $filters): Builder
    {
        $filters = $this->normalise($filters);
        $sessionId = $this->context->sessionId();
        $dir = $filters['dir'];

        $query = $this->filtered($filters, $filters['include_undone'])
            ->select('fee_tc_adjustments.*')
            ->with([
                // A student removed since still has a TC row to account for.
                'student' => fn ($q) => $q->withTrashed()->with([
                    'enrollments' => fn ($e) => $e->where('academic_session_id', $sessionId)->with(['schoolClass', 'section']),
                ]),
                'transferCertificate',
                'adjustedBy',
                'undoneBy',
            ]);

        match ($filters['sort']) {
            'student' => $query->join('students', 'students.id', '=', 'fee_tc_adjustments.student_id')
                ->orderBy('students.first_name', $dir)->orderBy('students.last_name', $dir)->orderBy('fee_tc_adjustments.adjusted_on'),
            'adjusted' => $query->orderByRaw('(fee_tc_adjustments.adjusted_fee + fee_tc_adjustments.adjusted_fine) '.$dir),
            default => $query->orderBy('fee_tc_adjustments.adjusted_on', $dir),
        };

        // A tie-breaker, so paging through the export never skips a row.
        return $query->orderBy('fee_tc_adjustments.id', $filters['sort'] === 'date' ? $dir : 'asc');
    }

    /**
     * The lines of a page of adjustments.
     *
     * @param  iterable<FeeTcAdjustment>  $adjustments
     * @return array<int, array{id: int, date: Carbon, student_id: int, student: string, rte: bool, admission_no: string, class: string, section: string, assigned_amount: float, concession_amount: float, paid_amount: float, adjusted_fee: float, adjusted_fine: float, after_tc_amount: float, reason: string, done_by: string, tc_no: string, undone: bool, undone_on: ?Carbon, undo_reason: string, undone_by: string}>
     */
    public function rowsFor(iterable $adjustments): array
    {
        $rows = [];

        foreach ($adjustments as $adjustment) {
            $rows[$adjustment->id] = $this->row($adjustment);
        }

        return $rows;
    }

    /**
     * The figures above the list - over every standing adjustment the
     * filters leave, not the page on screen.
     *
     * @param  array<string, mixed>  $filters
     * @return array{assigned_amount: float, concession_amount: float, paid_amount: float, adjusted_fee: float, adjusted_fine: float, after_tc_amount: float, entries: int, students: int, undone: int}
     */
    public function summary(array $filters): array
    {
        $filters = $this->normalise($filters);

        $query = $this->filtered($filters, false)->toBase()
            ->selectRaw('COUNT(*) AS entries, COUNT(DISTINCT fee_tc_adjustments.student_id) AS students');

        foreach (array_keys(self::MONEY) as $column) {
            $query->selectRaw("COALESCE(SUM(fee_tc_adjustments.{$column}), 0) AS {$column}");
        }

        $sums = $query->first();
        $summary = [];

        foreach (array_keys(self::MONEY) as $column) {
            $summary[$column] = Money::paise((float) ($sums->{$column} ?? 0));
        }

        /** @var array{assigned_amount: float, concession_amount: float, paid_amount: float, adjusted_fee: float, adjusted_fine: float, after_tc_amount: float, entries: int, students: int, undone: int} */
        return $summary + [
            'entries' => (int) ($sums->entries ?? 0),
            'students' => (int) ($sums->students ?? 0),
            'undone' => $this->filtered($filters, true)->whereNotNull('fee_tc_adjustments.undone_at')->count(),
        ];
    }

    /**
     * The whole session, whatever the filters, from FeeStandingFigures - the
     * one calculation every fee page uses (owner, 2026-12-15):
     *
     *   payable   fees + late fee - concession - waive off of the students on
     *             the roll (the Active choice, what the Fee collection summary
     *             lists by default) - the summary's Payable to the rupee.
     *             Dues closed on TC are NOT taken off it
     *   adjusted  of that, closed on "TC taken" (fee and late fee waivers with
     *             reference_type tc_adjustment, not reversed)
     *   after     payable - adjusted: what is left to collect after TC
     *   tc        the TC taken choice's Payable (students who left with a TC)
     *
     * @return array{session: string, payable: float, adjusted: float, after: float, tc: float, students: int}
     */
    public function sessionTotals(): array
    {
        $sessionId = (int) $this->context->sessionId();
        $figures = app(FeeStandingFigures::class);
        $of = fn (string $students) => FeeStandingFigures::sum($figures->charged(
            $sessionId,
            $figures->roll($sessionId, $students)->pluck('enrollments.student_id')->map(fn ($id) => (int) $id)->all(),
        ));

        $active = $of(FeeStandingFigures::ACTIVE);
        $left = $of(FeeStandingFigures::TC);

        return [
            'session' => (string) ($this->context->session()?->name ?? ''),
            'payable' => $active['payable'],
            'adjusted' => $active['tc'],
            'after' => Money::paise($active['payable'] - $active['tc']),
            'tc' => $left['payable'],
            // Students on the roll whose dues were closed on TC.
            'students' => FeeTcAdjustment::query()
                ->where('fee_tc_adjustments.academic_session_id', $sessionId)
                ->standing()
                ->whereIn('fee_tc_adjustments.student_id', $figures->roll($sessionId)->select('enrollments.student_id'))
                ->distinct()
                ->count('fee_tc_adjustments.student_id'),
        ];
    }

    // ------------------------------------------------------------- downloads

    /**
     * The workbook: every matching adjustment (a Total line at the foot),
     * then the summary with the filters it was read under.
     *
     * @param  array<string, mixed>  $filters
     */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->writeWorkbook('php://output', $filters),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** @param array<string, mixed> $filters */
    public function writeWorkbook(string $target, array $filters): void
    {
        Sheet::writeBook($target, [
            ['name' => __('TC fee adjustments'), 'headings' => $this->headings(), 'rows' => $this->rows($filters), 'widths' => [1 => 26, 12 => 40]],
            ['name' => __('Summary'), 'headings' => [__('Item'), __('Amount')], 'rows' => $this->summaryRows($filters), 'widths' => [1 => 34, 2 => 22]],
        ], letterhead: true);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Student'), __('Adm. no'), __('Class'), __('Section'), __('TC taken on'),
            ...array_map(fn (string $label) => __($label), array_values(self::MONEY)),
            __('Reason'), __('Done by'), __('TC no.'), __('Status'),
        ];
    }

    /**
     * The workbook's first sheet, in the order of headings(), a chunk at a
     * time, then a blank line and the totals of the standing adjustments.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function rows(array $filters): \Generator
    {
        $sums = array_fill_keys(array_keys(self::MONEY), 0.0);

        foreach ($this->query($filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            foreach ($this->rowsFor($chunk) as $row) {
                if (! $row['undone']) {
                    foreach (array_keys(self::MONEY) as $column) {
                        $sums[$column] += $row[$column];
                    }
                }

                yield [
                    $row['student'],
                    $row['admission_no'],
                    $row['class'],
                    $row['section'],
                    $row['date']->format('d/m/Y'),
                    ...array_map(fn (string $column) => $row[$column], array_keys(self::MONEY)),
                    $row['reason'],
                    $row['done_by'],
                    $row['tc_no'],
                    $row['undone']
                        ? __('Undone :date — :reason', ['date' => $row['undone_on']?->format('d/m/Y') ?? '', 'reason' => $row['undo_reason']])
                        : __('Standing'),
                ];
            }
        }

        yield [];
        yield [__('Total'), null, null, null, null, ...array_map(fn (float $sum) => Money::paise($sum), array_values($sums)), null, null, null, null];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<list<string|int|float|null>>
     */
    public function summaryRows(array $filters): array
    {
        $summary = $this->summary($filters);
        $rows = [];

        foreach (self::MONEY as $column => $label) {
            $rows[] = [__($label), $summary[$column]];
        }

        $rows[] = [];
        $rows[] = [__('Students'), $summary['students']];
        $rows[] = [__('TCs taken'), $summary['entries']];
        $rows[] = [];
        $rows[] = [__('Filters'), $this->describe($filters)];

        return $rows;
    }

    /**
     * The filters in words, for the head of the PDF and the foot of the
     * workbook: "01/04/2026 to 14/10/2026 · Class V · Section A".
     *
     * @param  array<string, mixed>  $filters
     */
    public function describe(array $filters): string
    {
        $filters = $this->normalise($filters);

        $parts = [Carbon::parse($filters['from'])->format('d/m/Y').' '.__('to').' '.Carbon::parse($filters['to'])->format('d/m/Y')];

        if ($filters['class_id'] !== null) {
            $parts[] = (string) SchoolClass::query()->whereKey($filters['class_id'])->value('name');
        }

        if ($filters['section_id'] !== null) {
            $parts[] = __('Section :name', ['name' => Section::query()->whereKey($filters['section_id'])->value('name')]);
        }

        if ($filters['search'] !== null) {
            $parts[] = '"'.$filters['search'].'"';
        }

        if ($filters['company_id'] !== null) {
            $parts[] = app(FeeCompanyService::class)->nameOf($filters['company_id']);
        }

        if ($filters['include_undone']) {
            $parts[] = __('Undone shown, not counted');
        }

        return implode(' · ', array_filter($parts, fn ($part) => trim($part) !== ''));
    }

    // -------------------------------------------------------------- internal

    /**
     * One line of the report.
     *
     * @return array{id: int, date: Carbon, student_id: int, student: string, rte: bool, admission_no: string, class: string, section: string, assigned_amount: float, concession_amount: float, paid_amount: float, adjusted_fee: float, adjusted_fine: float, after_tc_amount: float, reason: string, done_by: string, tc_no: string, undone: bool, undone_on: ?Carbon, undo_reason: string, undone_by: string}
     */
    private function row(FeeTcAdjustment $adjustment): array
    {
        $student = $adjustment->student;
        $enrollment = $student?->relationLoaded('enrollments')
            ? $student->enrollments->firstWhere('academic_session_id', $adjustment->academic_session_id)
            : $student?->enrollments()->where('academic_session_id', $adjustment->academic_session_id)->with(['schoolClass', 'section'])->first();

        $tc = $adjustment->transferCertificate;
        // A TC given on paper has no row here; a draft or cancelled one has no number.
        $tcNo = $tc !== null && filled($tc->number) ? (string) $tc->number : __('On paper');

        $row = [
            'id' => (int) $adjustment->id,
            'date' => Carbon::parse($adjustment->adjusted_on),
            'student_id' => (int) $adjustment->student_id,
            'student' => $student?->fullName() ?? '—',
            'rte' => $student?->isRte() ?? false,
            'admission_no' => (string) ($student?->admission_no ?? ''),
            'class' => (string) ($enrollment?->schoolClass?->name ?? '—'),
            'section' => (string) ($enrollment?->section?->name ?? '—'),
        ];

        foreach (array_keys(self::MONEY) as $column) {
            $row[$column] = Money::paise((float) $adjustment->{$column});
        }

        /** @var array{id: int, date: Carbon, student_id: int, student: string, rte: bool, admission_no: string, class: string, section: string, assigned_amount: float, concession_amount: float, paid_amount: float, adjusted_fee: float, adjusted_fine: float, after_tc_amount: float, reason: string, done_by: string, tc_no: string, undone: bool, undone_on: ?Carbon, undo_reason: string, undone_by: string} */
        return $row + [
            'reason' => trim((string) $adjustment->reason),
            'done_by' => (string) ($adjustment->adjustedBy?->name ?? ''),
            'tc_no' => $tcNo,
            'undone' => $adjustment->isUndone(),
            'undone_on' => $adjustment->undone_at?->copy()->timezone('Asia/Kolkata'),
            'undo_reason' => trim((string) $adjustment->undo_reason),
            'undone_by' => (string) ($adjustment->undoneBy?->name ?? ''),
        ];
    }

    /**
     * The adjustments the filters leave, with no ordering or loading - the
     * one place the filters are applied, so the list, the figures and the
     * files always agree.
     *
     * @param  array{from: string, to: string, class_id: ?int, section_id: ?int, search: ?string, company_id: ?int, include_undone: bool, sort: string, dir: string}  $filters
     * @return Builder<FeeTcAdjustment>
     */
    private function filtered(array $filters, bool $withUndone): Builder
    {
        $query = FeeTcAdjustment::query()
            ->where('fee_tc_adjustments.academic_session_id', $this->context->sessionId())
            ->whereBetween('fee_tc_adjustments.adjusted_on', [$filters['from'], $filters['to']]);

        if (! $withUndone) {
            $query->whereNull('fee_tc_adjustments.undone_at');
        }

        if ($filters['class_id'] !== null || $filters['section_id'] !== null) {
            $query->whereExists(fn (QueryBuilder $e) => $e->selectRaw('1')->from('enrollments')
                ->whereColumn('enrollments.student_id', 'fee_tc_adjustments.student_id')
                ->whereColumn('enrollments.academic_session_id', 'fee_tc_adjustments.academic_session_id')
                ->when($filters['class_id'] !== null, fn ($q) => $q->where('enrollments.school_class_id', $filters['class_id']))
                ->when($filters['section_id'] !== null, fn ($q) => $q->where('enrollments.section_id', $filters['section_id'])));
        }

        if ($filters['search'] !== null) {
            // scope-exempt: a student removed since must still be found by name.
            $query->whereIn('fee_tc_adjustments.student_id', Student::query()->withTrashed()->search($filters['search'])->select('id'));
        }

        if ($filters['company_id'] !== null) {
            app(FeeCompanyService::class)->constrainStudents($query, 'fee_tc_adjustments.student_id', [$filters['company_id']]);
        }

        return $query;
    }

    /**
     * The filters with every key present: the session so far when no dates
     * are given, the dates the right way round, blanks read as no filter.
     *
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, search: ?string, company_id: ?int, include_undone: bool, sort: string, dir: string}
     */
    public function normalise(array $filters): array
    {
        [$defaultFrom, $defaultTo] = $this->defaultRange();

        $from = filled($filters['from'] ?? null) ? Carbon::parse((string) $filters['from'])->toDateString() : $defaultFrom;
        $to = filled($filters['to'] ?? null) ? Carbon::parse((string) $filters['to'])->toDateString() : $defaultTo;

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $search = trim((string) ($filters['search'] ?? ''));
        $sort = in_array($filters['sort'] ?? null, self::SORTS, true) ? (string) $filters['sort'] : 'date';

        return [
            'from' => $from,
            'to' => $to,
            'class_id' => filled($filters['class_id'] ?? null) ? (int) $filters['class_id'] : null,
            'section_id' => filled($filters['section_id'] ?? null) ? (int) $filters['section_id'] : null,
            'search' => $search !== '' ? mb_substr($search, 0, 80) : null,
            // The "School" filter (multi-company plan §4.4).
            'company_id' => app(FeeCompanyService::class)->validFilter($filters['company_id'] ?? null),
            'include_undone' => (bool) ($filters['include_undone'] ?? false),
            'sort' => $sort,
            'dir' => ($filters['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc',
        ];
    }

    /**
     * The session so far: its first day to today, or to its last day for a
     * session already over. Today alone when there is no session.
     *
     * @return array{0: string, 1: string}
     */
    public function defaultRange(): array
    {
        $session = $this->context->session();
        $today = now()->timezone('Asia/Kolkata')->toDateString();

        if ($session === null || $session->starts_on === null) {
            return [$today, $today];
        }

        $from = $session->starts_on->toDateString();
        $to = $session->ends_on !== null && $session->ends_on->toDateString() < $today ? $session->ends_on->toDateString() : $today;

        return $from <= $to ? [$from, $to] : [$from, $from];
    }
}
