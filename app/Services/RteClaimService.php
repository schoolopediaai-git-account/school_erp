<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\RteClaim;
use App\Models\RteClaimAdjustment;
use App\Models\Student;
use App\Models\StudentRteDemand;
use App\Models\User;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fees -> RTE claims: what the government owes for each RTE student in one
 * academic session (design §5.10 part 3).
 *
 * Read live from the fee ledger: a child's claim is their standing
 * rte_transfer entries, the shortfall their standing "RTE shortfall"
 * concessions, and the covered fee the two together. Nothing is copied into a
 * claim-lines table yet - that, with submit / sanction / receipt, is the next
 * phase; the session's `rte_claims` row only says Draft.
 *
 * The rows are a page; the tiles and the export are every row the filters
 * match, so a total never changes as the page turns.
 */
class RteClaimService
{
    /** `only`: the students with a claim on the government (a tile on the page opens it). */
    public const ONLY_CLAIM = 'claim';

    /** `only`: the students whose covered fee is above the government's rate. */
    public const ONLY_SHORTFALL = 'shortfall';

    /** `only`: the students whose claim is not all received yet - Part and Pending. */
    public const ONLY_DUE = 'due';

    public const ONLY = [self::ONLY_CLAIM, self::ONLY_SHORTFALL, self::ONLY_DUE];

    public function __construct(
        private readonly RteService $rte,
        private readonly FeeCalculationService $calculator,
    ) {}

    /**
     * One student's claim, instalment by instalment - the drawer that opens
     * from a row of the register. The instalments on RTE, each with its
     * claim, shortfall and when and by whom it was marked; then the ones
     * still with the parent. No voucher: a claim is not in the books until
     * the government pays.
     *
     * @return array{student: Student, enrollment: Enrollment|null, covered: list<array<string, mixed>>, parent: list<array<string, mixed>>, totals: array{fee: float, claim: float, shortfall: float, parent: float, parent_due: float}}|null
     */
    public function studentDetail(int $sessionId, int $studentId): ?array
    {
        $student = Student::query()->find($studentId);

        if ($student === null) {
            return null;
        }

        $ticks = StudentRteDemand::query()
            ->where('academic_session_id', $sessionId)
            ->where('student_id', $studentId)
            ->get()
            ->keyBy('fee_demand_id');
        $markers = User::query()->whereIn('id', $ticks->pluck('created_by')->filter()->unique())->pluck('name', 'id');

        $demands = FeeDemand::query()
            ->where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with('head')
            ->orderBy('due_date')
            ->orderBy('fee_head_id')
            ->orderBy('id')
            ->get();

        $covered = [];
        $parent = [];

        foreach ($demands as $demand) {
            $claim = $this->calculator->rteCovered($demand);
            $shortfall = $this->calculator->rteShortfall($demand);
            $tick = $ticks->get($demand->id);

            if ($tick === null && $claim <= 0.004 && $shortfall <= 0.004) {
                $balance = max(0.0, $demand->balance());
                $parent[] = [
                    'head' => (string) $demand->head?->name,
                    'seq' => (int) $demand->instalment_seq,
                    'due_date' => $demand->due_date,
                    'fee' => Money::paise((float) $demand->gross_amount),
                    'paid' => $this->calculator->paidSoFar($demand),
                    'balance' => Money::paise($balance),
                ];

                continue;
            }

            $covered[] = [
                'head' => (string) $demand->head?->name,
                'seq' => (int) $demand->instalment_seq,
                'due_date' => $demand->due_date,
                'fee' => Money::paise((float) $demand->gross_amount),
                'claim' => $claim,
                'shortfall' => $shortfall,
                'marked_at' => $tick?->created_at,
                'marked_by' => $tick?->created_by ? ($markers[$tick->created_by] ?? null) : null,
            ];
        }

        $sum = fn (array $rows, string $key) => Money::paise((float) array_sum(array_column($rows, $key)));

        return [
            'student' => $student,
            'enrollment' => Enrollment::query()->where('academic_session_id', $sessionId)->where('student_id', $studentId)->with(['schoolClass', 'section'])->first(),
            'covered' => $covered,
            'parent' => $parent,
            'totals' => [
                'fee' => $sum($covered, 'fee'),
                'claim' => $sum($covered, 'claim'),
                'shortfall' => $sum($covered, 'shortfall'),
                'parent' => $sum($parent, 'fee'),
                'parent_due' => $sum($parent, 'balance'),
            ],
        ];
    }

    /**
     * @param  array{class?: int|null, section?: int|null, state?: string|null, only?: string|null, search?: string|null}  $filters
     * @return array{rows: LengthAwarePaginator<int, array<string, mixed>>, totals: array{students: int, instalments: int, covered: float, claim: float, shortfall: float}, adjustedTotal: float, rate: float|null, status: string, sessionModel: AcademicSession|null}
     */
    public function register(int $sessionId, array $filters = [], int $perPage = 25, int $page = 1): array
    {
        $all = $this->rows($sessionId, $filters);

        return [
            'rows' => new LengthAwarePaginator(
                $all->forPage($page, $perPage)->values(),
                $all->count(),
                $perPage,
                $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page'],
            ),
            'totals' => $this->totals($all),
            // Apart from `totals`, which names the claim's own figures.
            'adjustedTotal' => Money::paise((float) $all->sum('adjusted')),
            'rate' => $this->rte->rate($sessionId),
            'status' => RteClaim::query()->where('academic_session_id', $sessionId)->first()?->statusLabel() ?? __('Draft'),
            'sessionModel' => AcademicSession::query()->find($sessionId),
        ];
    }

    /**
     * Every RTE student on the session's roll, and anybody else with a
     * standing claim (taken off RTE but not yet moved back), in register
     * order: class, section, roll no, name. Each row carries the received
     * money adjusted to the student and its tag - Adjusted, Part, Pending
     * (null with no claim); `state` narrows the rows to one tag, and `only`
     * to the students with a claim, a shortfall or money still due (ONLY);
     * `search` finds a name or admission number, as on Students. A student
     * marked LWTC stays on the claim (owner, 2026-11-13), with `is_lwtc`.
     *
     * @param  array{class?: int|null, section?: int|null, state?: string|null, only?: string|null, search?: string|null}  $filters
     * @return Collection<int, array{student_id: int, name: string, admission_no: string|null, class: string, class_sequence: int, section: string, roll_no: string|null, is_rte: bool, is_lwtc: bool, instalments: int, covered: float, claim: float, shortfall: float, adjusted: float, pending: float, tag: string|null}>
     */
    public function rows(int $sessionId, array $filters = []): Collection
    {
        $sums = $this->sums($sessionId);
        $adjusted = RteClaimAdjustment::query()
            ->where('academic_session_id', $sessionId)
            ->pluck('amount', 'student_id')
            ->map(fn ($amount) => Money::paise((float) $amount))
            ->all();
        $state = in_array($filters['state'] ?? null, RteClaimAdjustment::TAGS, true) ? $filters['state'] : null;
        $ticked = StudentRteDemand::query()
            ->where('academic_session_id', $sessionId)
            ->selectRaw('student_id, COUNT(*) AS n')
            ->groupBy('student_id')
            ->pluck('n', 'student_id')
            ->all();
        $class = $filters['class'] ?? null;
        $section = $class ? ($filters['section'] ?? null) : null;
        $only = in_array($filters['only'] ?? null, self::ONLY, true) ? $filters['only'] : null;
        $search = trim((string) ($filters['search'] ?? ''));

        return Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->where(fn ($q) => $q
                ->whereHas('student', fn ($s) => $s->where('is_rte', true))
                ->orWhereIn('student_id', array_keys($sums)))
            ->when($class, fn ($q) => $q->where('school_class_id', $class))
            ->when($section, fn ($q) => $q->where('section_id', $section))
            ->when($search !== '', fn ($q) => $q->whereHas('student', fn ($s) => $s->search($search)))
            ->with(['student', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->map(function (Enrollment $e) use ($sums, $ticked, $adjusted) {
                $sum = $sums[(int) $e->student_id] ?? ['claim' => 0.0, 'shortfall' => 0.0];
                $got = $adjusted[(int) $e->student_id] ?? 0.0;

                return [
                    'student_id' => (int) $e->student_id,
                    'name' => $e->student->fullName(),
                    'admission_no' => $e->student->admission_no,
                    'class' => (string) ($e->schoolClass?->name ?? ''),
                    'class_sequence' => (int) ($e->schoolClass?->sequence ?? PHP_INT_MAX),
                    'section' => (string) ($e->section?->name ?? ''),
                    'roll_no' => $e->roll_no !== null ? (string) $e->roll_no : null,
                    'is_rte' => (bool) $e->student->is_rte,
                    // Left without a TC: on the student, or on this session's roll.
                    'is_lwtc' => $e->student->status === LwtcService::STATUS || $e->status === LwtcService::STATUS,
                    'instalments' => (int) ($ticked[(int) $e->student_id] ?? 0),
                    'covered' => Money::paise($sum['claim'] + $sum['shortfall']),
                    'claim' => $sum['claim'],
                    'shortfall' => $sum['shortfall'],
                    'adjusted' => $got,
                    'pending' => Money::paise(max(0.0, $sum['claim'] - $got)),
                    'tag' => RteClaimAdjustment::tagFor($sum['claim'], $got),
                ];
            })
            ->when($state, fn (Collection $rows) => $rows->filter(fn (array $r) => $r['tag'] === $state))
            // Half a paisa either way, as RteClaimAdjustment::tagFor reads a claim.
            ->when($only, fn (Collection $rows) => $rows->filter(fn (array $r) => match ($only) {
                self::ONLY_CLAIM => $r['claim'] > 0.004,
                self::ONLY_SHORTFALL => $r['shortfall'] > 0.004,
                default => $r['pending'] > 0.004,
            }))
            ->sort(fn (array $a, array $b) => self::registerKey($a) <=> self::registerKey($b))
            ->values();
    }

    /**
     * The register's order: class, section, roll no (numbers as numbers, no
     * roll no last), name. The proposal on Adjust to students follows it.
     *
     * @param  array<string, mixed>  $row
     * @return list<int|string>
     */
    private static function registerKey(array $row): array
    {
        $roll = $row['roll_no'];

        return [
            $row['class_sequence'],
            $row['section'],
            $roll === null || $roll === '' ? 1 : 0,
            is_numeric($roll) ? (int) $roll : PHP_INT_MAX,
            (string) $roll,
            $row['name'],
            $row['student_id'],
        ];
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    public function totals(Collection $rows): array
    {
        return [
            'students' => $rows->count(),
            'instalments' => (int) $rows->sum('instalments'),
            'covered' => Money::paise((float) $rows->sum('covered')),
            'claim' => Money::paise((float) $rows->sum('claim')),
            'shortfall' => Money::paise((float) $rows->sum('shortfall')),
        ];
    }

    /**
     * @param  array{class?: int|null, section?: int|null, state?: string|null, only?: string|null, search?: string|null}  $filters
     * @param  string|null  $status  the status line the page shows (RteAdjustmentService::summary); the claim's own status when null
     */
    public function download(int $sessionId, array $filters, string $fileName, ?string $status = null): StreamedResponse
    {
        $status ??= RteClaim::query()->where('academic_session_id', $sessionId)->first()?->statusLine() ?? __('Draft');
        $rate = $this->rte->rate($sessionId);

        $rows = $this->rows($sessionId, $filters)->map(fn (array $r) => [
            $r['admission_no'],
            $r['name'],
            $r['class'],
            $r['section'],
            $r['roll_no'],
            $r['is_rte'] ? __('Yes') : __('No'),
            $r['is_lwtc'] ? __('Yes') : __('No'),
            $r['instalments'],
            $r['covered'],
            $rate,
            $r['claim'],
            $r['shortfall'],
            $r['adjusted'],
            RteClaimAdjustment::tagLabel($r['tag']),
            $status,
        ]);

        return Sheet::download($fileName, __('RTE claim'), [
            __('Admission no'), __('Student'), __('Class'), __('Section'), __('Roll no'), __('RTE'), __('LWTC'), __('Instalments'),
            __('Covered fee billed'), __('Government rate per child'), __('Claim'), __('Shortfall (school)'),
            __('Received'), __('Adjusted / Part / Pending'), __('Status'),
        ], $rows->all(), letterhead: true);
    }

    /**
     * Each student's standing claim and shortfall this session, in one query.
     * A reversed entry does not stand (its reversal nets it to nothing).
     *
     * @return array<int, array{claim: float, shortfall: float}>
     */
    private function sums(int $sessionId): array
    {
        return FeeLedgerEntry::query()
            ->where('academic_session_id', $sessionId)
            ->where(fn ($q) => $q
                ->where('type', FeeLedgerEntry::RTE_TRANSFER)
                ->orWhere(fn ($c) => $c->where('type', FeeLedgerEntry::CONCESSION)->where('reference_type', FeeLedgerEntry::REF_RTE_SHORTFALL)))
            ->whereDoesntHave('reversedBy')
            ->selectRaw(
                'student_id, '
                .'SUM(CASE WHEN type = ? THEN -amount ELSE 0 END) AS claim, '
                .'SUM(CASE WHEN type = ? THEN -amount ELSE 0 END) AS shortfall',
                [FeeLedgerEntry::RTE_TRANSFER, FeeLedgerEntry::CONCESSION],
            )
            ->groupBy('student_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->student_id => [
                'claim' => Money::paise((float) $row->claim),
                'shortfall' => Money::paise((float) $row->shortfall),
            ]])
            ->all();
    }
}
