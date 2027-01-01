<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\FeeConcessionGrant;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeeTcAdjustment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Concessions and waivers: every rupee the school let a student off over a
 * stretch of days - on the screen, as an Excel workbook and as a PDF.
 *
 * Read-only. It reads the fee ledger (append-only, ADR-009) and never writes
 * to it. Four kinds of relief, told apart by what the entry itself says:
 *
 *   - LIST     a `concession` entry posted by a rule from the school's list
 *              of concessions (reference_type empty). Who gave it and who
 *              approved it are the student's grant's, not the entry's - the
 *              entry is written by whichever screen happened to refresh the
 *              student's fees.
 *   - COUNTER  a `concession` entry typed at the counter
 *              (reference_type = counter_concession).
 *   - WAIVER_FINE  a `waiver` whose reason begins "Fine waived:" - the one
 *              marker FeeCollectionService::waiveFine() writes and the fee
 *              engine itself relies on (FeeCalculationService::FINE_WAIVED).
 *   - WAIVER_FEE   every other `waiver`: waived off at the counter, from the
 *              student's ledger, a balance written off, a library fine removed.
 *   - TC       a `waiver` closing the dues of a student who took a TC without
 *              paying (reference_type tc_adjustment, FeeTcAdjustmentService) -
 *              its late fee part too. Checked first (owner, 2026-11-19).
 *
 * An RTE shortfall (reference_type rte_shortfall) is the government paying
 * less than the fee, not relief anybody gave, and is left out.
 *
 * The ledger's sign is "negative = owes less"; every amount here is shown the
 * other way round, as what was given. A reversed entry is netted against its
 * reversal: what is listed is what still stands today, whenever the reversal
 * was posted. "Show reversed" lists the reversed ones too, struck through and
 * never counted.
 *
 * The class is the student's class in the current session - the session the
 * report reads.
 *
 * Filters, everywhere in this class:
 * ['from' => 'Y-m-d', 'to' => 'Y-m-d', 'class_id' => ?int, 'section_id' => ?int,
 *  'kind' => ?string, 'head_id' => ?int, 'given_by' => ?int, 'search' => ?string, 'student_id' => ?int,
 *  'include_reversed' => bool, 'sort' => string, 'dir' => 'asc'|'desc']
 */
class FeeConcessionReportService
{
    public const LIST = 'LIST';

    public const COUNTER = 'COUNTER';

    public const WAIVER_FEE = 'WAIVER_FEE';

    public const WAIVER_FINE = 'WAIVER_FINE';

    public const TC = 'TC';

    /** The kinds, in the order they are shown. Labels are English source strings - pass them through __(). */
    #[Words]
    public const KINDS = [
        self::LIST => 'Concession from list',
        self::COUNTER => 'Concession at counter',
        self::WAIVER_FEE => 'Waive off — fee',
        self::WAIVER_FINE => 'Waive off — late fee',
        self::TC => 'Adjusted on TC',
    ];

    public const SORTS = ['date', 'student', 'amount', 'kind'];

    /** Rows a PDF is drawn for, at most. Past this the Excel file is the answer. */
    public const PDF_LIMIT = 1500;

    private const CHUNK = 500;

    /** When an entry was typed in, as its row shows it ('given_at'); value_date is the day it counts from. */
    public const ENTERED_AT = 'COALESCE(fee_ledger_entries.posted_at, fee_ledger_entries.created_at)';

    public function __construct(private readonly SchoolContext $context) {}

    // ---------------------------------------------------------------- lists

    /**
     * The entries to list, in the asked order, with what a row needs loaded.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<FeeLedgerEntry>
     */
    public function query(array $filters): Builder
    {
        $filters = $this->normalise($filters);
        $sessionId = $this->context->sessionId();
        $dir = $filters['dir'];

        $query = $this->filtered($filters, $filters['include_reversed'])
            ->select('fee_ledger_entries.*')
            ->join('students', 'students.id', '=', 'fee_ledger_entries.student_id')
            ->with([
                'student' => fn ($q) => $q->with([
                    'enrollments' => fn ($e) => $e->where('academic_session_id', $sessionId)->with(['schoolClass', 'section']),
                ]),
                'demand.head',
            ])
            ->withCount('reversedBy');

        match ($filters['sort']) {
            'student' => $query->orderBy('students.first_name', $dir)->orderBy('students.last_name', $dir)->orderBy('fee_ledger_entries.value_date'),
            // The ledger holds relief as a negative; the biggest relief is the smallest number.
            'amount' => $query->orderBy('fee_ledger_entries.amount', $dir === 'asc' ? 'desc' : 'asc'),
            'kind' => $query->orderByRaw($this->kindSql().' '.$dir, $this->kindBindings())->orderBy('fee_ledger_entries.value_date'),
            default => $query->orderBy('fee_ledger_entries.value_date', $dir),
        };

        // A tie-breaker, so paging through the export never skips a row.
        return $query->orderBy('fee_ledger_entries.id', $filters['sort'] === 'date' ? $dir : 'asc');
    }

    /**
     * The standing entries the filters leave - reversed ones netted out, the
     * RTE shortfall left out - with no ordering, loading or select. For a
     * report that lists relief beside something else (Fee collection), so the
     * rules about what counts as relief live here only.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<FeeLedgerEntry>
     */
    public function standing(array $filters): Builder
    {
        return $this->filtered($this->normalise($filters), false);
    }

    /**
     * One line per student, with what each kind came to - standing entries
     * only. Ordered by the student's name, or by the total given.
     *
     * @param  array<string, mixed>  $filters
     */
    public function byStudentQuery(array $filters): QueryBuilder
    {
        $filters = $this->normalise($filters);
        $kind = $this->kindSql();
        $bindings = $this->kindBindings();

        $query = $this->filtered($filters, false)
            ->toBase()
            ->join('students', 'students.id', '=', 'fee_ledger_entries.student_id')
            ->select('fee_ledger_entries.student_id', 'students.first_name', 'students.middle_name', 'students.last_name', 'students.admission_no')
            ->selectRaw('COUNT(*) AS entries, -SUM(fee_ledger_entries.amount) AS total');

        foreach (array_keys(self::KINDS) as $code) {
            $query->selectRaw("-SUM(CASE WHEN {$kind} = ? THEN fee_ledger_entries.amount ELSE 0 END) AS ".strtolower($code), [...$bindings, $code]);
        }

        $query->groupBy('fee_ledger_entries.student_id', 'students.first_name', 'students.middle_name', 'students.last_name', 'students.admission_no');

        return match ($filters['sort']) {
            'amount' => $query->orderByRaw('total '.($filters['dir'] === 'asc' ? 'asc' : 'desc'))->orderBy('students.first_name'),
            default => $query->orderBy('students.first_name', $filters['sort'] === 'student' ? $filters['dir'] : 'asc')
                ->orderBy('students.last_name')
                ->orderBy('fee_ledger_entries.student_id'),
        };
    }

    /**
     * A by-student line as the screen and the workbook read it.
     *
     * @return array{student_id: int, student: string, admission_no: string, class: string, entries: int, total: float, LIST: float, COUNTER: float, WAIVER_FEE: float, WAIVER_FINE: float, TC: float}
     */
    public function studentRow(object $line, ?Enrollment $enrollment): array
    {
        $row = [
            'student_id' => (int) $line->student_id,
            'student' => trim(implode(' ', array_filter([$line->first_name, $line->middle_name, $line->last_name]))),
            'admission_no' => (string) ($line->admission_no ?? ''),
            'class' => $enrollment?->classLabel() ?? '—',
            'entries' => (int) $line->entries,
            'total' => Money::paise((float) $line->total),
        ];

        foreach (array_keys(self::KINDS) as $code) {
            $row[$code] = Money::paise((float) $line->{strtolower($code)});
        }

        /** @var array{student_id: int, student: string, admission_no: string, class: string, entries: int, total: float, LIST: float, COUNTER: float, WAIVER_FEE: float, WAIVER_FINE: float, TC: float} */
        return $row;
    }

    /**
     * Each student's enrolment in the current session, for a page of
     * by-student lines - one query for the lot.
     *
     * @param  iterable<object>  $lines
     * @return Collection<int, Enrollment>
     */
    public function enrollmentsFor(iterable $lines): Collection
    {
        $ids = collect($lines)->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values();

        return Enrollment::query()
            ->whereIn('student_id', $ids)
            ->where('academic_session_id', $this->context->sessionId())
            ->with(['schoolClass', 'section'])
            ->get()
            ->keyBy('student_id');
    }

    /**
     * The lines of a page of entries, in one go: who gave them and the grants
     * behind a concession from the list are read once for the page, not once
     * a row.
     *
     * @param  iterable<FeeLedgerEntry>  $entries
     * @return array<int, array{date: Carbon, student_id: int, student: string, admission_no: string, class: string, head: string, instalment: string, kind: string, kind_label: string, amount: float, reason: string, given_by: string, approved_by: string, reversed: bool}>
     */
    public function rowsFor(iterable $entries): array
    {
        $entries = collect($entries);

        $users = User::query()
            ->whereIn('id', $entries->pluck('created_by')->filter()->unique()->values())
            ->pluck('name', 'id');

        $listStudents = $entries->filter(fn (FeeLedgerEntry $e) => $this->kindOf($e) === self::LIST)->pluck('student_id')->unique()->values();

        $grants = $listStudents->isEmpty() ? collect() : FeeConcessionGrant::query()
            ->whereIn('student_id', $listStudents)
            ->where('academic_session_id', $this->context->sessionId())
            ->where('status', FeeConcessionGrant::ACTIVE)
            ->with(['concession.heads', 'concession.reason', 'approvedBy'])
            ->orderBy('id')
            ->get()
            ->groupBy('student_id');

        $grantors = User::query()
            ->whereIn('id', $grants->flatten()->pluck('granted_by')->filter()->unique()->values())
            ->pluck('name', 'id');

        $rows = [];

        foreach ($entries as $entry) {
            $rows[$entry->id] = $this->row($entry, $users, $grants->get($entry->student_id, collect()), $grantors);
        }

        return $rows;
    }

    /**
     * The figures above the list - over every standing entry the filters
     * leave, not the page on screen. Pending is the grants from the list
     * still waiting for approval for the students the class, section and
     * search leave: they have taken nothing off yet, so they are not in any
     * total.
     *
     * @param  array<string, mixed>  $filters
     * @return array{LIST: float, COUNTER: float, WAIVER_FEE: float, WAIVER_FINE: float, TC: float, total: float, entries: int, students: int, reversed: int, pending: int}
     */
    public function summary(array $filters): array
    {
        $filters = $this->normalise($filters);
        $kind = $this->kindSql();

        $sums = $this->filtered($filters, false)
            ->toBase()
            ->selectRaw("{$kind} AS kind", $this->kindBindings())
            ->selectRaw('COUNT(*) AS entries, -SUM(fee_ledger_entries.amount) AS total')
            // By the alias: the CASE written twice with placeholders is not
            // the same expression to ONLY_FULL_GROUP_BY.
            ->groupBy('kind')
            ->get()
            ->keyBy('kind');

        $summary = [];
        $total = 0.0;

        foreach (array_keys(self::KINDS) as $code) {
            $summary[$code] = Money::paise((float) ($sums->get($code)->total ?? 0));
            $total += $summary[$code];
        }

        $reversed = $filters['include_reversed']
            ? $this->filtered($filters, true)->whereExists($this->reversalOf())->count()
            : 0;

        /** @var array{LIST: float, COUNTER: float, WAIVER_FEE: float, WAIVER_FINE: float, TC: float, total: float, entries: int, students: int, reversed: int, pending: int} */
        return $summary + [
            'total' => Money::paise($total),
            'entries' => (int) $sums->sum('entries'),
            'students' => $this->filtered($filters, false)->distinct()->count('fee_ledger_entries.student_id'),
            'reversed' => $reversed,
            'pending' => $this->pending($filters),
        ];
    }

    /**
     * Everybody who gave relief this session: who typed a concession or a
     * waiver at the counter, and who granted one from the list.
     *
     * @return array<int, string>
     */
    public function givers(): array
    {
        $sessionId = $this->context->sessionId();

        $posted = FeeLedgerEntry::query()
            ->where('academic_session_id', $sessionId)
            ->where(fn (Builder $q) => $q->where('type', FeeLedgerEntry::WAIVER)
                ->orWhere(fn (Builder $c) => $c->where('type', FeeLedgerEntry::CONCESSION)->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)))
            ->whereNotNull('created_by')
            ->distinct()
            ->pluck('created_by');

        $granted = FeeConcessionGrant::query()
            ->where('academic_session_id', $sessionId)
            ->whereNotNull('granted_by')
            ->distinct()
            ->pluck('granted_by');

        return User::query()
            ->whereIn('id', $posted->concat($granted)->unique()->values())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<int, string> every fee head, retired ones too - an old waiver still names one */
    public function heads(): array
    {
        return FeeHead::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all();
    }

    // ------------------------------------------------------------- downloads

    /**
     * The workbook: every matching entry (a Total line at the foot), then one
     * line per student, then the summary with the filters it was read under.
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
            ['name' => __('Concessions and waivers'), 'headings' => $this->headings(), 'rows' => $this->rows($filters), 'widths' => [3 => 26, 8 => 40]],
            ['name' => __('By student'), 'headings' => $this->studentHeadings(), 'rows' => $this->studentRows($filters), 'widths' => [1 => 26]],
            ['name' => __('Summary'), 'headings' => [__('Type'), __('Amount')], 'rows' => $this->summaryRows($filters), 'widths' => [1 => 34, 2 => 22]],
        ], letterhead: true);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Date'), __('Adm. no'), __('Student'), __('Class'), __('Fee head'), __('Instalment'),
            __('Type'), __('Amount'), __('Reason'), __('Given by'), __('Approved by'), __('Status'),
        ];
    }

    /**
     * The workbook's first sheet, in the order of headings(), a chunk at a
     * time, then a blank line and the total of the standing entries.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function rows(array $filters): \Generator
    {
        $sum = 0.0;

        foreach ($this->query($filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $rows = $this->rowsFor($chunk);

            foreach ($chunk as $entry) {
                $row = $rows[$entry->id];

                if (! $row['reversed']) {
                    $sum += $row['amount'];
                }

                yield [
                    $row['date']->format('d/m/Y'),
                    $row['admission_no'],
                    $row['student'],
                    $row['class'],
                    $row['head'],
                    $row['instalment'],
                    $row['kind_label'],
                    $row['amount'],
                    $row['reason'],
                    $row['given_by'],
                    $row['approved_by'],
                    $row['reversed'] ? __('Reversed') : __('Standing'),
                ];
            }
        }

        yield [];
        yield [__('Total'), null, null, null, null, null, null, Money::paise($sum), null, null, null, null];
    }

    /** @return list<string> */
    public function studentHeadings(): array
    {
        return [
            __('Student'), __('Adm. no'), __('Class'),
            ...array_map(fn (string $label) => __($label), array_values(self::KINDS)),
            __('Total'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function studentRows(array $filters): \Generator
    {
        foreach ($this->byStudentQuery($filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $enrollments = $this->enrollmentsFor($chunk);

            foreach ($chunk as $line) {
                $row = $this->studentRow($line, $enrollments->get((int) $line->student_id));

                yield [$row['student'], $row['admission_no'], $row['class'], $row['LIST'], $row['COUNTER'], $row['WAIVER_FEE'], $row['WAIVER_FINE'], $row['TC'], $row['total']];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<list<string|int|float|null>>
     */
    public function summaryRows(array $filters): array
    {
        $summary = $this->summary($filters);
        $rows = [];

        foreach (self::KINDS as $code => $label) {
            $rows[] = [__($label), $summary[$code]];
        }

        $rows[] = [__('Total relief'), $summary['total']];
        $rows[] = [];
        $rows[] = [__('Students'), $summary['students']];
        $rows[] = [__('Entries'), $summary['entries']];
        $rows[] = [__('Waiting for approval (not counted)'), $summary['pending']];
        $rows[] = [];
        $rows[] = [__('Filters'), $this->describe($filters)];

        return $rows;
    }

    /**
     * The filters in words, for the head of the PDF and the foot of the
     * workbook: "01/04/2026 to 14/10/2026 · Class V · A · Waive off — fee".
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

        if ($filters['kind'] !== null) {
            $parts[] = __(self::KINDS[$filters['kind']]);
        }

        if ($filters['head_id'] !== null) {
            $parts[] = (string) FeeHead::query()->whereKey($filters['head_id'])->value('name');
        }

        if ($filters['given_by'] !== null) {
            $parts[] = __('Given by :name', ['name' => User::query()->whereKey($filters['given_by'])->value('name')]);
        }

        if ($filters['search'] !== null) {
            $parts[] = '"'.$filters['search'].'"';
        }

        if ($filters['company_id'] !== null) {
            $parts[] = app(FeeCompanyService::class)->nameOf($filters['company_id']);
        }

        return implode(' · ', array_filter($parts, fn ($part) => trim($part) !== ''));
    }

    // -------------------------------------------------------------- internal

    /**
     * One line of the report.
     *
     * @param  Collection<int|string, string>  $users
     * @param  Collection<int, FeeConcessionGrant>  $grants  the student's standing grants, for a concession from the list
     * @param  Collection<int|string, string>  $grantors
     * @return array{date: Carbon, student_id: int, student: string, admission_no: string, class: string, head: string, instalment: string, kind: string, kind_label: string, amount: float, reason: string, given_by: string, approved_by: string, reversed: bool}
     */
    private function row(FeeLedgerEntry $entry, Collection $users, Collection $grants, Collection $grantors): array
    {
        $kind = $this->kindOf($entry);
        $demand = $entry->demand;
        $reason = trim((string) $entry->reason);
        $givenBy = (string) ($users[$entry->created_by] ?? '');
        $approvedBy = '';

        if ($kind === self::WAIVER_FINE) {
            $reason = trim(substr($reason, strlen(FeeCalculationService::FINE_WAIVED)));
        }

        if ($kind === self::LIST) {
            // The grants that reach this head; all of them when none says so
            // (a grant revoked since leaves the entry reversed, not here).
            $reaching = $demand?->head !== null
                ? $grants->filter(fn (FeeConcessionGrant $g) => $g->concession !== null && $g->concession->covers($demand->head))
                : $grants;
            $reaching = $reaching->isEmpty() ? $grants : $reaching;

            $reason = $reaching->map(function (FeeConcessionGrant $g) {
                $why = trim((string) $g->reason) !== '' ? (string) $g->reason : (string) $g->concession?->reason?->name;

                return trim((string) $g->concession?->name.($why !== '' ? ' — '.$why : ''));
            })->filter()->implode('; ');

            $givenBy = $reaching->map(fn (FeeConcessionGrant $g) => (string) ($grantors[$g->granted_by] ?? ''))->filter()->unique()->implode(', ');
            $approvedBy = $reaching->map(fn (FeeConcessionGrant $g) => $g->approvedBy
                ? $g->approvedBy->name.($g->approved_at ? ' ('.$g->approved_at->timezone('Asia/Kolkata')->format('d/m/Y').')' : '')
                : '')->filter()->unique()->implode(', ');
        }

        $enrollment = $entry->student?->relationLoaded('enrollments')
            ? $entry->student->enrollments->firstWhere('academic_session_id', $entry->academic_session_id)
            : $entry->student?->enrollments()->where('academic_session_id', $entry->academic_session_id)->with(['schoolClass', 'section'])->first();

        return [
            'date' => Carbon::parse($entry->value_date),
            'student_id' => (int) $entry->student_id,
            'student' => $entry->student?->fullName() ?? '—',
            'admission_no' => (string) ($entry->student?->admission_no ?? ''),
            'class' => $enrollment?->classLabel() ?? '—',
            'head' => (string) ($demand?->head?->name ?? '—'),
            'instalment' => $demand !== null ? $demand->instalmentLabel() : '—',
            'kind' => $kind,
            'kind_label' => __(self::KINDS[$kind]),
            'amount' => Money::paise(abs((float) $entry->amount)),
            'reason' => $reason,
            'given_by' => $givenBy,
            'given_at' => $entry->posted_at ?? $entry->created_at,
            'approved_by' => $approvedBy,
            'reversed' => $entry->reversed_by_count !== null ? $entry->reversed_by_count > 0 : $entry->reversedBy()->exists(),
        ];
    }

    /** Which kind of relief an entry is - the same reading as kindSql(). */
    public function kindOf(FeeLedgerEntry $entry): string
    {
        if ($entry->reference_type === FeeTcAdjustment::LEDGER_REF) {
            return self::TC;
        }

        if ($entry->type === FeeLedgerEntry::WAIVER) {
            return str_starts_with((string) $entry->reason, FeeCalculationService::FINE_WAIVED) ? self::WAIVER_FINE : self::WAIVER_FEE;
        }

        return $entry->reference_type === FeeLedgerEntry::REF_COUNTER_CONCESSION ? self::COUNTER : self::LIST;
    }

    /** The kind as SQL, with ? for kindBindings(). */
    private function kindSql(): string
    {
        return 'CASE WHEN fee_ledger_entries.reference_type = ? THEN ?'
            .' WHEN fee_ledger_entries.type = ? AND fee_ledger_entries.reason LIKE ? THEN ?'
            .' WHEN fee_ledger_entries.type = ? THEN ?'
            .' WHEN fee_ledger_entries.reference_type = ? THEN ?'
            .' ELSE ? END';
    }

    /** @return list<string> */
    private function kindBindings(): array
    {
        return [
            FeeTcAdjustment::LEDGER_REF, self::TC,
            FeeLedgerEntry::WAIVER, $this->finePattern(), self::WAIVER_FINE,
            FeeLedgerEntry::WAIVER, self::WAIVER_FEE,
            FeeLedgerEntry::REF_COUNTER_CONCESSION, self::COUNTER,
            self::LIST,
        ];
    }

    /** "Fine waived:%", with LIKE's own characters escaped. */
    private function finePattern(): string
    {
        return addcslashes(FeeCalculationService::FINE_WAIVED, '%_\\').'%';
    }

    /**
     * The entries the filters leave, with no ordering or loading - the one
     * place the filters are applied, so the list, the figures and the files
     * always agree.
     *
     * @param  array{from: string, to: string, class_id: ?int, section_id: ?int, kind: ?string, head_id: ?int, given_by: ?int, search: ?string, student_id: ?int, company_id: ?int, include_reversed: bool, sort: string, dir: string}  $filters
     * @return Builder<FeeLedgerEntry>
     */
    private function filtered(array $filters, bool $withReversed): Builder
    {
        $query = FeeLedgerEntry::query()
            ->where('fee_ledger_entries.academic_session_id', $this->context->sessionId())
            ->whereIn('fee_ledger_entries.type', [FeeLedgerEntry::CONCESSION, FeeLedgerEntry::WAIVER])
            // The government's RTE shortfall is not relief anybody gave.
            ->where(fn (Builder $q) => $q->whereNull('fee_ledger_entries.reference_type')
                ->orWhere('fee_ledger_entries.reference_type', '!=', FeeLedgerEntry::REF_RTE_SHORTFALL))
            ->whereNull('fee_ledger_entries.reversal_of_id');

        $filters['date_by'] === FeeCollectionReportService::BY_ENTRY
            ? $query->whereRaw('DATE('.self::ENTERED_AT.') BETWEEN ? AND ?', [$filters['from'], $filters['to']])
            : $query->whereBetween('fee_ledger_entries.value_date', [$filters['from'], $filters['to']]);

        if (! $withReversed) {
            $query->whereNotExists($this->reversalOf());
        }

        if ($filters['kind'] !== null) {
            $this->whereKind($query, $filters['kind']);
        }

        if ($filters['head_id'] !== null) {
            $query->whereExists(fn (QueryBuilder $d) => $d->selectRaw('1')->from('fee_demands')
                ->whereColumn('fee_demands.id', 'fee_ledger_entries.fee_demand_id')
                ->where('fee_demands.fee_head_id', $filters['head_id']));
        }

        if ($filters['class_id'] !== null || $filters['section_id'] !== null) {
            $query->whereExists(fn (QueryBuilder $e) => $e->selectRaw('1')->from('enrollments')
                ->whereColumn('enrollments.student_id', 'fee_ledger_entries.student_id')
                ->whereColumn('enrollments.academic_session_id', 'fee_ledger_entries.academic_session_id')
                ->when($filters['class_id'] !== null, fn ($q) => $q->where('enrollments.school_class_id', $filters['class_id']))
                ->when($filters['section_id'] !== null, fn ($q) => $q->where('enrollments.section_id', $filters['section_id'])));
        }

        if ($filters['search'] !== null) {
            $query->whereIn('fee_ledger_entries.student_id', Student::query()->search($filters['search'])->select('id'));
        }

        if (($filters['student_id'] ?? null) !== null) {
            $query->where('fee_ledger_entries.student_id', $filters['student_id']);
        }

        if (($filters['company_id'] ?? null) !== null) {
            app(FeeCompanyService::class)->constrainStudents($query, 'fee_ledger_entries.student_id', [$filters['company_id']]);
        }

        if ($filters['given_by'] !== null) {
            $by = $filters['given_by'];

            $query->where(function (Builder $q) use ($by) {
                // From the list: the person who granted the student's concession.
                $q->where(function (Builder $list) use ($by) {
                    $this->whereKind($list, self::LIST);
                    $list->whereExists(fn (QueryBuilder $g) => $g->selectRaw('1')->from('fee_concession_grants')
                        ->whereColumn('fee_concession_grants.student_id', 'fee_ledger_entries.student_id')
                        ->whereColumn('fee_concession_grants.academic_session_id', 'fee_ledger_entries.academic_session_id')
                        ->where('fee_concession_grants.status', FeeConcessionGrant::ACTIVE)
                        ->where('fee_concession_grants.granted_by', $by));
                })->orWhere(function (Builder $posted) use ($by) {
                    // Everything else: the person who posted it.
                    $posted->where(fn (Builder $k) => $k->where('fee_ledger_entries.type', FeeLedgerEntry::WAIVER)
                        ->orWhere('fee_ledger_entries.reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION))
                        ->where('fee_ledger_entries.created_by', $by);
                });
            });
        }

        return $query;
    }

    /** @param Builder<FeeLedgerEntry> $query */
    private function whereKind(Builder $query, string $kind): void
    {
        match ($kind) {
            self::TC => $query->where('fee_ledger_entries.reference_type', FeeTcAdjustment::LEDGER_REF),
            self::WAIVER_FINE => $query->where('fee_ledger_entries.type', FeeLedgerEntry::WAIVER)
                ->where('fee_ledger_entries.reason', 'like', $this->finePattern())
                ->where(fn (Builder $q) => $q->whereNull('fee_ledger_entries.reference_type')
                    ->orWhere('fee_ledger_entries.reference_type', '!=', FeeTcAdjustment::LEDGER_REF)),
            self::WAIVER_FEE => $query->where('fee_ledger_entries.type', FeeLedgerEntry::WAIVER)
                ->where(fn (Builder $q) => $q->whereNull('fee_ledger_entries.reason')
                    ->orWhere('fee_ledger_entries.reason', 'not like', $this->finePattern()))
                ->where(fn (Builder $q) => $q->whereNull('fee_ledger_entries.reference_type')
                    ->orWhere('fee_ledger_entries.reference_type', '!=', FeeTcAdjustment::LEDGER_REF)),
            self::COUNTER => $query->where('fee_ledger_entries.type', FeeLedgerEntry::CONCESSION)
                ->where('fee_ledger_entries.reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION),
            default => $query->where('fee_ledger_entries.type', FeeLedgerEntry::CONCESSION)
                ->where(fn (Builder $q) => $q->whereNull('fee_ledger_entries.reference_type')
                    ->orWhereNotIn('fee_ledger_entries.reference_type', [FeeLedgerEntry::REF_COUNTER_CONCESSION, FeeLedgerEntry::REF_RTE_SHORTFALL])),
        };
    }

    /** A reversal of the entry in hand. */
    private function reversalOf(): \Closure
    {
        return fn (QueryBuilder $r) => $r->selectRaw('1')->from('fee_ledger_entries as rev')
            ->whereColumn('rev.reversal_of_id', 'fee_ledger_entries.id');
    }

    /**
     * Grants waiting for approval for the students the class, section and
     * search leave. Dates, type, head and giver do not narrow it: a grant
     * waiting has no date the report reads and has taken nothing off.
     *
     * @param  array{from: string, to: string, class_id: ?int, section_id: ?int, kind: ?string, head_id: ?int, given_by: ?int, search: ?string, student_id: ?int, company_id: ?int, include_reversed: bool, sort: string, dir: string}  $filters
     */
    private function pending(array $filters): int
    {
        return FeeConcessionGrant::query()
            ->where('fee_concession_grants.academic_session_id', $this->context->sessionId())
            ->where('fee_concession_grants.status', FeeConcessionGrant::PENDING)
            ->when($filters['class_id'] !== null || $filters['section_id'] !== null, fn (Builder $q) => $q->whereExists(
                fn (QueryBuilder $e) => $e->selectRaw('1')->from('enrollments')
                    ->whereColumn('enrollments.student_id', 'fee_concession_grants.student_id')
                    ->whereColumn('enrollments.academic_session_id', 'fee_concession_grants.academic_session_id')
                    ->when($filters['class_id'] !== null, fn ($w) => $w->where('enrollments.school_class_id', $filters['class_id']))
                    ->when($filters['section_id'] !== null, fn ($w) => $w->where('enrollments.section_id', $filters['section_id'])),
            ))
            ->when($filters['search'] !== null, fn (Builder $q) => $q->whereIn('fee_concession_grants.student_id', Student::query()->search($filters['search'])->select('id')))
            ->when(($filters['student_id'] ?? null) !== null, fn (Builder $q) => $q->where('fee_concession_grants.student_id', $filters['student_id']))
            ->count();
    }

    /**
     * The filters with every key present: the session so far when no dates
     * are given, the dates the right way round, blanks read as no filter.
     *
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, kind: ?string, head_id: ?int, given_by: ?int, search: ?string, student_id: ?int, company_id: ?int, include_reversed: bool, sort: string, dir: string}
     */
    public function normalise(array $filters): array
    {
        [$defaultFrom, $defaultTo] = $this->defaultRange();

        $from = filled($filters['from'] ?? null) ? Carbon::parse((string) $filters['from'])->toDateString() : $defaultFrom;
        $to = filled($filters['to'] ?? null) ? Carbon::parse((string) $filters['to'])->toDateString() : $defaultTo;

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $kind = filled($filters['kind'] ?? null) ? strtoupper((string) $filters['kind']) : null;
        $sort = in_array($filters['sort'] ?? null, self::SORTS, true) ? (string) $filters['sort'] : 'date';
        $search = trim((string) ($filters['search'] ?? ''));

        return [
            'from' => $from,
            'to' => $to,
            // Fee transactions can go by the day an entry was typed in.
            'date_by' => ($filters['date_by'] ?? null) === FeeCollectionReportService::BY_ENTRY ? FeeCollectionReportService::BY_ENTRY : FeeCollectionReportService::BY_PAYMENT,
            'class_id' => filled($filters['class_id'] ?? null) ? (int) $filters['class_id'] : null,
            'section_id' => filled($filters['section_id'] ?? null) ? (int) $filters['section_id'] : null,
            // A kind that does not exist is no filter rather than an error.
            'kind' => $kind !== null && array_key_exists($kind, self::KINDS) ? $kind : null,
            'head_id' => filled($filters['head_id'] ?? null) ? (int) $filters['head_id'] : null,
            'given_by' => filled($filters['given_by'] ?? null) ? (int) $filters['given_by'] : null,
            'search' => $search !== '' ? mb_substr($search, 0, 80) : null,
            // One student (the app's drill from a student's line to their entries).
            'student_id' => filled($filters['student_id'] ?? null) ? (int) $filters['student_id'] : null,
            // The "School" filter (multi-company plan §4.4).
            'company_id' => app(FeeCompanyService::class)->validFilter($filters['company_id'] ?? null),
            'include_reversed' => (bool) ($filters['include_reversed'] ?? false),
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
