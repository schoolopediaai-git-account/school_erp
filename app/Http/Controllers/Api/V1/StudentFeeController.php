<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ReadsOneStudent;
use App\Http\Controllers\Controller;
use App\Http\Controllers\FeeReceiptController;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpFoundation\Response;

/**
 * One child's fees, read only - the parent app's Fees page. Nothing here
 * takes money: paying stays at the school's counter.
 *
 * What is owed is FeeCalculationService::quote(), the very read the Collect
 * fees counter opens a student with - concession and late fee worked out to
 * today, read-only, so opening the app never posts a fine. The receipts are
 * the stored ones, and the PDF is the counter's own (FeeReceiptController),
 * printed from what was frozen when the money was taken.
 *
 * Amounts are two-decimal strings, never floats, as on every money endpoint
 * (VoucherResource), so a client adds them exactly.
 */
class StudentFeeController extends Controller
{
    use ReadsOneStudent;

    private const STAFF = ['fees.collect', 'fees.dues'];

    /**
     * GET /students/{student}/fees - every fee assigned this session (paid
     * or not, `fees`), what is still owed (`dues`), and what was paid
     * this session (`receipts`). "This session" is the caller's selected
     * session (POST /sessions/switch), never a mix of years.
     *
     * A parent without fees.child-receipts (owner, 2026-12-21) gets no
     * receipts at all - `receipts` and each fee's `receipts` are empty and
     * `receipts_shown` is false - so only what was paid and what is due.
     */
    public function index(Request $request, Student $student, FeeCalculationService $fees): JsonResponse
    {
        $user = $this->authorizeStudentRead($request, $student, __('Fees'), self::STAFF, Abilities::CHILD_FEES);
        $receiptsShown = self::showsReceipts($user);

        $quote = $fees->quote($student);

        // Only the selected session's receipts (the top-bar session switch,
        // SchoolContext), the same session the quote and the fee sheet read.
        // Last year's receipts are one switch away, not mixed into this list.
        $receipts = FeeReceipt::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->with(['lines.demand', 'mode', 'academicSession'])
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->get();

        // Paid figures still come from the fee sheet; only the receipts go.
        if (! $receiptsShown) {
            $receipts = $receipts->take(0);
        }

        // "Pay by": the due date of the first instalment still owing that
        // is not yet past due (days_overdue 0, the quote's own reading);
        // null when everything owed is overdue, or nothing is.
        // Every fee assigned this session, paid ones too - the counter's
        // "fees assigned" (FeeCalculationService::sheet), with the receipts
        // that paid each one.
        $sheet = $fees->sheet($student);
        $paidBy = [];
        foreach ($receipts as $r) {
            if ($r->isCancelled()) {
                continue;
            }
            foreach ($r->lines as $l) {
                if ($l->fee_demand_id !== null) {
                    $paidBy[(int) $l->fee_demand_id][$r->id] = ['id' => $r->id, 'receipt_no' => $r->receipt_no, 'date' => $r->receipt_date->toDateString(), 'amount' => self::money((float) $l->principal_amount + (float) $l->fine_amount)];
                }
            }
        }

        $next = collect($quote['lines'])->first(fn (array $line) => $line['due_date'] !== null && $line['days_overdue'] <= 0);

        return response()->json([
            'data' => [
                'student' => ['id' => $student->id, 'name' => $student->fullName(), 'admission_no' => $student->admission_no],
                'pay_by' => $next ? $next['due_date']->toDateString() : null,
                // False for a parent without fees.child-receipts: no Receipts tab.
                'receipts_shown' => $receiptsShown,
                'fees' => array_map(fn (array $line) => [
                    'demand_id' => $line['demand']->id,
                    'head' => $line['head'],
                    'instalment' => $line['instalment'],
                    'label' => $line['label'],
                    'period' => $line['due_date']?->format('F Y'),
                    'due_date' => $line['due_date']?->toDateString(),
                    'days_overdue' => $line['days_overdue'],
                    'amount' => self::money($line['gross']),
                    'concession' => self::money($line['concession']),
                    'fine' => self::money($line['fine']),
                    'paid' => self::money($line['paid']),
                    'waived' => self::money($line['relief']),
                    'balance' => self::money($line['balance']),
                    // PAID, PART_PAID, DUE, OVERDUE, RTE, WRITTEN_OFF, TC_TAKEN or CARRIED.
                    'status' => $line['status'],
                    'status_label' => match ($line['status']) {
                        'PAID' => __('Paid'),
                        'PART_PAID' => __('Part paid'),
                        'OVERDUE' => __('Overdue'),
                        'RTE' => __('Paid by RTE'),
                        'WRITTEN_OFF' => __('Written off'),
                        'TC_TAKEN' => __('TC taken'),
                        'CARRIED' => __('Moved to next year'),
                        default => __('Due'),
                    },
                    'receipts' => array_values($paidBy[(int) $line['demand']->id] ?? []),
                ], $sheet['lines']),
                'fees_totals' => [
                    'amount' => self::money($sheet['totals']['gross']),
                    'concession' => self::money($sheet['totals']['concession']),
                    'fine' => self::money($sheet['totals']['fine']),
                    'paid' => self::money($sheet['totals']['paid']),
                    'waived' => self::money($sheet['totals']['relief']),
                    'balance' => self::money($sheet['totals']['balance']),
                ],
                'dues' => array_map(fn (array $line) => [
                    'demand_id' => $line['demand']->id,
                    'head' => $line['head'],
                    'instalment' => $line['instalment'],
                    // "Instalment 2", or "August (from Jul-Sep)" for a month
                    // of a quarter the school lets this parent pay monthly.
                    // The quarter itself is never listed then - its months are.
                    'label' => $line['label'],
                    'split' => $line['demand']->isSplitPart() ? [
                        'from' => $line['demand']->splitRange(),
                        'part' => (int) $line['demand']->split_part,
                    ] : null,
                    // The month the instalment falls due in - what a parent
                    // calls it ("the July fee").
                    'period' => $line['due_date']?->format('F Y'),
                    'due_date' => $line['due_date']?->toDateString(),
                    'days_overdue' => $line['days_overdue'],
                    'overdue' => $line['days_overdue'] > 0,
                    'amount' => self::money($line['gross']),
                    'concession' => self::money($line['concession']),
                    'fine' => self::money($line['fine']),
                    'paid' => self::money($line['paid']),
                    // Waived or corrected by the school.
                    'waived' => self::money($line['relief']),
                    'balance' => self::money($line['balance']),
                ], $quote['lines']),
                'totals' => [
                    'due' => self::money($quote['total']),
                    'overdue' => self::money($quote['overdue']),
                    // Paid ahead and held against the next instalment.
                    'advance' => self::money($quote['advance']),
                ],
                'receipts' => $receipts->map(fn (FeeReceipt $r) => [
                    'id' => $r->id,
                    'receipt_no' => $r->receipt_no,
                    'date' => $r->receipt_date->toDateString(),
                    'session' => $r->academicSession?->name,
                    'amount' => self::money((float) $r->total_amount),
                    'fine' => self::money((float) $r->fine_amount),
                    'advance' => self::money((float) $r->advance_amount),
                    'mode' => $r->mode ? ['code' => $r->mode->code, 'name' => $r->mode->name] : null,
                    'status' => $r->status,
                    'status_label' => match ($r->status) {
                        FeeReceipt::CANCELLED => __('Cancelled'),
                        FeeReceipt::ISSUED => __('Issued'),
                        default => null,
                    },
                    'cancelled' => $r->isCancelled(),
                    'lines' => $r->lines->map(fn (FeeReceiptLine $l) => [
                        'head' => $l->head_name,
                        'instalment' => $l->instalment_seq,
                        'label' => $l->demand?->isSplitPart() || $l->demand?->isOneTimeFee() ? $l->demand->instalmentLabel() : ($l->instalment_seq ? __('Instalment :n', ['n' => $l->instalment_seq]) : null),
                        'due_date' => $l->due_date?->toDateString(),
                        'amount' => self::money((float) $l->principal_amount),
                        'fine' => self::money((float) $l->fine_amount),
                    ])->values()->all(),
                    'pdf_url' => route('api.students.fees.receipt', ['student' => $student->id, 'receipt' => $r->id]),
                ])->values()->all(),
            ],
        ]);
    }

    /** GET /students/{student}/fees/receipts/{receipt}/pdf - the printed receipt. */
    public function receipt(Request $request, Student $student, FeeReceipt $receipt): Response
    {
        $user = $this->authorizeStudentRead($request, $student, __('Fees'), self::STAFF, Abilities::CHILD_FEES);

        if (! self::showsReceipts($user)) {
            throw new MissingAbilityException([Abilities::CHILD_FEE_RECEIPTS]);
        }

        // Another child's receipt under this child's address is not theirs.
        abort_unless((int) $receipt->student_id === (int) $student->id, 404);

        return app(FeeReceiptController::class)->pdf($receipt);
    }

    /** Staff always see receipts; a parent only with fees.child-receipts. */
    private static function showsReceipts(User $user): bool
    {
        return ! app(TeachingScope::class)->isParent($user) || $user->tokenCan(Abilities::CHILD_FEE_RECEIPTS);
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
