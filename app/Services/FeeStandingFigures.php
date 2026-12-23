<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Models\FeeTcAdjustment;
use App\Models\LwtcReceipt;
use App\Models\Student;
use App\Support\Content\Words;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place a student's fee standing is worked out (owner, 2026-12-15):
 * Payable, Concession, Waive off, Adjusted on TC, RTE claim, Paid and
 * Balance. Fee collection summary and Fee collection head-wise both read it,
 * and every other fee page that shows a total to pay should too, so no two
 * pages can ever show a different figure for the same students and dates.
 *
 * From the posted ledger of the session's bill lines (fee_demands,
 * CANCELLED ones left out; an entry that was reversed and its reversal both
 * count nothing) - always the whole session:
 *
 *   - fee         the bill lines' gross_amount
 *   - fine        late fee charged on them
 *   - concession  concessions - fee let off by concession
 *   - waiver      waive offs (a waived late fee too). Neither includes the
 *                 dues closed on TC or the RTE claim (owner: never one
 *                 combined "Waived" figure)
 *   - payable     fee + fine - concession - waiver, never below 0. Dues
 *                 closed on TC and RTE fees moved to the government claim are
 *                 NOT taken off
 *   - tc          dues closed on "TC taken" (waivers with reference_type
 *                 tc_adjustment, FeeTcAdjustmentService) - its own figure
 *   - rte         fees moved to the RTE government claim - its own figure
 *
 * From the receipts between two dates (Fee collection head-wise's rule,
 * owner 2026-12-15: "Head-wise's calculation was right; other pages follow
 * it") - issued fee receipts of the session, cancelled ones never count, in
 * one payment mode when one is picked, and LWTC receipts not cancelled:
 *
 *   - received_fee   fees received (the receipt lines' principal)
 *   - received_fine  late fee received (the receipt lines' late fee)
 *   - advance        paid over what was owed
 *   - lwtc           money taken on LWTC receipts
 *   - paid           received_fee + received_fine + advance + lwtc - the
 *                    receipts' total, which is what Head-wise always showed
 *   - balance        payable - received_fee - received_fine. Advance and LWTC
 *                    money are not taken off. Below zero when more came in
 *                    than was payable.
 *
 * Who is counted is the Students filter (STUDENTS): Active (on the roll this
 * session, Enrollment::onRoll), TC taken, or LWTC. A removed student is never
 * counted. A fixed number of queries per 1,000 students.
 */
class FeeStandingFigures
{
    public const ACTIVE = 'active';

    public const TC = 'tc';

    public const LWTC = 'lwtc';

    /** The Students filter. Labels are English source strings - pass them through __(). */
    #[Words]
    public const STUDENTS = [
        self::ACTIVE => 'Active',
        self::TC => 'TC taken',
        self::LWTC => 'LWTC',
    ];

    /**
     * The note printed on a figure card (and under a table), the same words
     * for the same figure on every page. English source strings.
     */
    public const NOTES = [
        'payable' => 'Fees + late fee − concession − waive off.',
        'concession' => 'All concessions on this session’s fees (list, counter, RTE shortfall). Not money received.',
        'waiver' => 'Fee waived off + late fee waived off, this session. Not money received.',
        'tc' => 'Unpaid fees closed when a TC was given. Not taken off Payable.',
        'rte' => 'RTE fees moved to the government claim. Not taken off Payable.',
        'paid' => 'Fees + late fee + advance on receipts between these dates, LWTC receipts too. Cancelled not counted.',
        'balance' => 'Payable − fees and late fee received in these dates.',
        'students' => 'Count of students who match the filters.',
        'share' => '(Fees + late fee received in these dates) ÷ Payable × 100.',
    ];

    /** One student's figures when nothing is billed or received. */
    public const ZERO = [
        'fee' => 0.0, 'fine' => 0.0, 'concession' => 0.0, 'waiver' => 0.0, 'tc' => 0.0, 'rte' => 0.0, 'payable' => 0.0,
        'received_fee' => 0.0, 'received_fine' => 0.0, 'advance' => 0.0, 'lwtc' => 0.0, 'paid' => 0.0, 'balance' => 0.0,
    ];

    public function __construct(private readonly LookupCatalogue $lookups) {}

    /** A Students filter key, or Active when it is not one. */
    public function validStudents(?string $students): string
    {
        return array_key_exists((string) $students, self::STUDENTS) ? (string) $students : self::ACTIVE;
    }

    /** The note for a figure, translated. */
    public static function note(string $figure): string
    {
        return __(self::NOTES[$figure] ?? '');
    }

    /** Payable from its parts: fee + late fee − concession − waive off, never below 0. */
    public static function payableOf(float $fee, float $fine, float $concession, float $waiver): float
    {
        return Money::paise(max(0.0, $fee + $fine - $concession - $waiver));
    }

    /** Balance from its parts: Payable − fees received − late fee received. */
    public static function balanceOf(float $payable, float $receivedFee, float $receivedFine): float
    {
        return Money::paise($payable - $receivedFee - $receivedFine);
    }

    /**
     * The session's enrolments the Students filter counts, narrowed by
     * class(es), section, school (accounts company) and a name or admission
     * number. Removed students are left out.
     *
     * @param  list<int>  $classIds  empty is every class
     * @return Builder<Enrollment>
     */
    public function roll(int $sessionId, string $students = self::ACTIVE, array $classIds = [], ?int $sectionId = null, ?int $companyId = null, string $search = ''): Builder
    {
        $students = $this->validStudents($students);
        $search = trim($search);
        $lwtc = $this->lookups->idsMappedTo('student_status', 'LWTC') ?: [0];
        $tc = $this->lookups->idsMappedTo('student_status', 'TRANSFERRED') ?: [0];

        $query = Enrollment::query()->where('enrollments.academic_session_id', $sessionId);

        match ($students) {
            self::ACTIVE => $query->onRoll($sessionId),
            // LWTC wins over TC taken, so a student is never in both.
            self::LWTC => $query->whereHas('student')->where(fn ($q) => $q
                ->where('enrollments.status', LwtcService::STATUS)
                ->orWhereHas('student', fn ($s) => $s->whereIn('status_id', $lwtc))),
            self::TC => $query->where('enrollments.status', '!=', LwtcService::STATUS)
                ->whereHas('student', fn ($s) => $s->where(fn ($w) => $w->whereNull('status_id')->orWhereNotIn('status_id', $lwtc)))
                ->where(fn ($q) => $q
                    ->where('enrollments.status', 'LEFT')
                    ->orWhereHas('student', fn ($s) => $s->whereIn('status_id', $tc))),
        };

        return $query
            ->when($classIds !== [], fn ($q) => $q->whereIn('enrollments.school_class_id', $classIds))
            // A section means something only under one class.
            ->when(count($classIds) === 1 && $sectionId, fn ($q) => $q->where('enrollments.section_id', $sectionId))
            ->when($search !== '', fn ($q) => $q->whereIn('enrollments.student_id', Student::query()->search($search)->select('id')))
            ->when($companyId !== null, fn ($q) => app(FeeCompanyService::class)->constrainStudents($q, 'enrollments.student_id', [(int) $companyId]));
    }

    /**
     * The session's bill lines of these students (cancelled ones left out),
     * each with its charge and relief from the ledger - for a page that
     * splits the figures line by line (the summary's instalment columns).
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, array{demand: FeeDemand, fee: float, fine: float, concession: float, waiver: float, tc: float, rte: float}>
     */
    public function lines(int $sessionId, array $studentIds): Collection
    {
        $out = collect();

        foreach (array_chunk(array_values(array_unique(array_map('intval', $studentIds))), 1000) as $ids) {
            $demands = FeeDemand::query()
                ->where('academic_session_id', $sessionId)
                ->whereIn('student_id', $ids)
                ->where('status', '!=', FeeDemand::CANCELLED)
                ->get(['id', 'student_id', 'fee_head_id', 'fee_plan_instalment_id', 'instalment_seq', 'gross_amount', 'status', 'due_date']);

            $money = $this->ledger($demands->modelKeys());

            foreach ($demands as $demand) {
                $m = $money[$demand->id] ?? ['concession' => 0.0, 'waiver' => 0.0, 'fine' => 0.0, 'tc' => 0.0, 'rte' => 0.0];
                $out->push(['demand' => $demand, 'fee' => Money::paise((float) $demand->gross_amount), ...$m]);
            }
        }

        return $out;
    }

    /**
     * Receipt lines between the dates, added up per student, bill line and
     * head (issued fee receipts of the session; cancelled ones never count):
     * student_id, fee_demand_id, fee_head_id (null when the bill line is gone),
     * head_name (the name frozen on the line), fee, fine.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, object{student_id: int, fee_demand_id: ?int, fee_head_id: ?int, head_name: ?string, fee: string, fine: string}>
     */
    public function receiptLines(int $sessionId, array $studentIds, string $from, string $to, ?string $modeCode = null): Collection
    {
        $out = collect();

        foreach (array_chunk(array_values(array_unique(array_map('intval', $studentIds))), 1000) as $ids) {
            $out = $out->concat(DB::table('fee_receipt_lines')
                ->join('fee_receipts', 'fee_receipts.id', '=', 'fee_receipt_lines.fee_receipt_id')
                ->leftJoin('fee_demands', 'fee_demands.id', '=', 'fee_receipt_lines.fee_demand_id')
                ->whereNull('fee_receipt_lines.removed_at')
                ->whereIn('fee_receipt_lines.fee_receipt_id', $this->receipts($sessionId, $ids, $from, $to, $modeCode)->select('fee_receipts.id'))
                ->select('fee_receipts.student_id', 'fee_receipt_lines.fee_demand_id', 'fee_demands.fee_head_id', 'fee_receipt_lines.head_name')
                ->selectRaw('COALESCE(SUM(fee_receipt_lines.principal_amount), 0) AS fee, COALESCE(SUM(fee_receipt_lines.fine_amount), 0) AS fine')
                ->groupBy('fee_receipts.student_id', 'fee_receipt_lines.fee_demand_id', 'fee_demands.fee_head_id', 'fee_receipt_lines.head_name')
                ->get());
        }

        return $out;
    }

    /**
     * Each student's ledger figures for the whole session - fee, fine,
     * concession, waiver, tc, rte and payable - with no receipts read: for a
     * page that shows Payable but not the dated Paid (Fee dues overview,
     * Student history, TC fee adjustments). Student id => figures; a student
     * with no bill line gets zeros.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{fee: float, fine: float, concession: float, waiver: float, tc: float, rte: float, payable: float}>
     */
    public function charged(int $sessionId, array $studentIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $studentIds)));
        $byStudent = $this->lines($sessionId, $ids)->groupBy(fn (array $l) => (int) $l['demand']->student_id);
        $out = [];

        foreach ($ids as $id) {
            $t = ['fee' => 0.0, 'fine' => 0.0, 'concession' => 0.0, 'waiver' => 0.0, 'tc' => 0.0, 'rte' => 0.0];

            foreach ($byStudent->get($id, []) as $line) {
                foreach (array_keys($t) as $part) {
                    $t[$part] += $line[$part];
                }
            }

            $t = array_map(fn (float $v) => Money::paise($v), $t);
            $t['payable'] = self::payableOf($t['fee'], $t['fine'], $t['concession'], $t['waiver']);
            $out[$id] = $t;
        }

        return $out;
    }

    /**
     * Each student's figures: student id => figures (ZERO's keys, plus
     * receipts - how many fee and LWTC receipts). The ledger figures are the
     * whole session's; Paid and Balance follow the dates (and the mode).
     *
     * @param  list<int>  $studentIds
     * @return array<int, array<string, float|int>>
     */
    public function perStudent(int $sessionId, array $studentIds, string $from, string $to, ?string $modeCode = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $studentIds)));
        $charged = $this->charged($sessionId, $ids);
        $received = $this->receiptLines($sessionId, $ids, $from, $to, $modeCode)->groupBy(fn (object $l) => (int) $l->student_id);
        $totals = $this->receiptTotals($sessionId, $ids, $from, $to, $modeCode);
        $lwtc = $this->lwtcReceived($sessionId, $ids, $from, $to, $modeCode);
        $out = [];

        foreach ($ids as $id) {
            $t = [...self::ZERO, ...$charged[$id]];

            foreach ($received->get($id, []) as $line) {
                $t['received_fee'] += (float) $line->fee;
                $t['received_fine'] += (float) $line->fine;
            }

            $t['advance'] = (float) ($totals[$id]['advance'] ?? 0);
            $t['lwtc'] = (float) ($lwtc[$id]['amount'] ?? 0);
            $t = array_map(fn (float $v) => Money::paise($v), $t);

            // Heads + late fee + advance = a receipt's total, by the way a receipt is written.
            $t['paid'] = Money::paise((float) ($totals[$id]['total'] ?? 0) + $t['lwtc']);
            $t['balance'] = self::balanceOf($t['payable'], $t['received_fee'], $t['received_fine']);
            $t['receipts'] = (int) ($totals[$id]['receipts'] ?? 0) + (int) ($lwtc[$id]['receipts'] ?? 0);

            $out[$id] = $t;
        }

        return $out;
    }

    /**
     * Figures of many students added up. Payable is the sum of each
     * student's own Payable (each never below 0), so a total always equals
     * the rows above it.
     *
     * @param  iterable<array<string, float|int>>  $figures
     * @return array<string, float>
     */
    public static function sum(iterable $figures): array
    {
        $t = self::ZERO;

        foreach ($figures as $one) {
            foreach (array_keys(self::ZERO) as $part) {
                $t[$part] += (float) ($one[$part] ?? 0);
            }
        }

        return array_map(fn (float $v) => Money::paise($v), $t);
    }

    // -------------------------------------------------------------- internal

    /**
     * Issued fee receipts of these students in the session between the dates
     * (in one payment mode when given). A mode the school does not have
     * matches nothing, as on the Fee collection report.
     *
     * @param  list<int>  $studentIds
     * @return Builder<FeeReceipt>
     */
    private function receipts(int $sessionId, array $studentIds, string $from, string $to, ?string $modeCode): Builder
    {
        $query = FeeReceipt::query()
            ->where('fee_receipts.academic_session_id', $sessionId)
            ->where('fee_receipts.status', FeeReceipt::ISSUED)
            ->whereIn('fee_receipts.student_id', $studentIds)
            ->whereBetween('fee_receipts.receipt_date', [$from, $to]);

        if ($modeCode !== null && $modeCode !== '') {
            $modeId = $this->lookups->find('payment_mode', strtoupper($modeCode));
            $modeId === null ? $query->whereRaw('1 = 0') : $query->where('fee_receipts.mode_id', $modeId);
        }

        return $query;
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<int, array{receipts: int, total: float, advance: float}>
     */
    private function receiptTotals(int $sessionId, array $studentIds, string $from, string $to, ?string $modeCode): array
    {
        $out = [];

        foreach (array_chunk($studentIds, 1000) as $ids) {
            $rows = $this->receipts($sessionId, $ids, $from, $to, $modeCode)->toBase()
                ->select('fee_receipts.student_id')
                ->selectRaw('COUNT(*) AS receipts, COALESCE(SUM(fee_receipts.total_amount), 0) AS total, COALESCE(SUM(fee_receipts.advance_amount), 0) AS advance')
                ->groupBy('fee_receipts.student_id')
                ->get();

            foreach ($rows as $r) {
                $out[(int) $r->student_id] = ['receipts' => (int) $r->receipts, 'total' => (float) $r->total, 'advance' => (float) $r->advance];
            }
        }

        return $out;
    }

    /**
     * LWTC receipts of these students between the dates, not cancelled:
     * student id => amount, receipts.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{amount: float, receipts: int}>
     */
    private function lwtcReceived(int $sessionId, array $studentIds, string $from, string $to, ?string $modeCode): array
    {
        $out = [];

        foreach (array_chunk($studentIds, 1000) as $ids) {
            $rows = LwtcReceipt::query()->toBase()
                ->where('lwtc_receipts.academic_session_id', $sessionId)
                ->whereNull('lwtc_receipts.cancelled_at')
                ->whereIn('lwtc_receipts.student_id', $ids)
                ->whereBetween(DB::raw('DATE(lwtc_receipts.received_at)'), [$from, $to])
                ->when($modeCode !== null && $modeCode !== '', fn ($q) => $q->where('lwtc_receipts.mode_code', strtoupper((string) $modeCode)))
                ->select('lwtc_receipts.student_id')
                ->selectRaw('COALESCE(SUM(lwtc_receipts.amount), 0) AS amount, COUNT(*) AS receipts')
                ->groupBy('lwtc_receipts.student_id')
                ->get();

            foreach ($rows as $r) {
                $out[(int) $r->student_id] = ['amount' => (float) $r->amount, 'receipts' => (int) $r->receipts];
            }
        }

        return $out;
    }

    /**
     * Per bill line, in one query: relief, late fee, TC and RTE that still
     * stand (a reversed entry and its reversal both left out).
     *
     * @param  list<int>  $demandIds
     * @return array<int, array{concession: float, waiver: float, fine: float, tc: float, rte: float}>
     */
    private function ledger(array $demandIds): array
    {
        if ($demandIds === []) {
            return [];
        }

        $standing = 'NOT EXISTS (SELECT 1 FROM fee_ledger_entries AS r WHERE r.reversal_of_id = fee_ledger_entries.id)';
        // Dues closed on TC are their own figure, not a waive off.
        $notTc = '(reference_type IS NULL OR reference_type <> ?)';

        return FeeLedgerEntry::query()
            ->whereIn('fee_demand_id', $demandIds)
            ->selectRaw(
                'fee_demand_id, '
                ."SUM(CASE WHEN type = ? AND $standing THEN amount ELSE 0 END) AS concession, "
                ."SUM(CASE WHEN type = ? AND $notTc AND $standing THEN amount ELSE 0 END) AS waiver, "
                ."SUM(CASE WHEN type = ? AND reference_type = ? AND $standing THEN amount ELSE 0 END) AS tc, "
                ."SUM(CASE WHEN type = ? AND $standing THEN amount ELSE 0 END) AS rte, "
                ."SUM(CASE WHEN type = ? AND $standing THEN amount ELSE 0 END) AS fine",
                [
                    FeeLedgerEntry::CONCESSION,
                    FeeLedgerEntry::WAIVER, FeeTcAdjustment::LEDGER_REF,
                    FeeLedgerEntry::WAIVER, FeeTcAdjustment::LEDGER_REF,
                    FeeLedgerEntry::RTE_TRANSFER,
                    FeeLedgerEntry::FINE,
                ],
            )
            ->groupBy('fee_demand_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $r) => [(int) $r->fee_demand_id => [
                'concession' => Money::paise(abs((float) $r->concession)),
                'waiver' => Money::paise(abs((float) $r->waiver)),
                'fine' => Money::paise((float) $r->fine),
                'tc' => Money::paise(abs((float) $r->tc)),
                'rte' => Money::paise(abs((float) $r->rte)),
            ]])
            ->all();
    }
}
