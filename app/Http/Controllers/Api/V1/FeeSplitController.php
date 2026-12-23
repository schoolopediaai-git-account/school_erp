<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\FeeSplitRequest;
use App\Http\Requests\Api\FeeSplitUndoRequest;
use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\FeeInstalmentSplit;
use App\Models\Student;
use App\Services\FeeInstalmentSplitService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Pay monthly instead of quarterly" for staff over the API - the same
 * service as the fee record and Collect fees screens (ADR-002): preview,
 * make monthly, list, and put back. Needs fees.split, checked here as well
 * as on the route: a token's abilities are not the person's.
 *
 * Amounts are two-decimal strings, as on every money endpoint.
 */
class FeeSplitController extends Controller
{
    public function __construct(private readonly FeeInstalmentSplitService $splits) {}

    /** GET /students/{student}/fees/split?from_instalment=2&with_siblings=1 - what it would do. */
    public function preview(FeeSplitRequest $request, Student $student): JsonResponse
    {
        $this->allow($request);

        $preview = $this->splits->preview($this->session(), $student, (int) $request->validated('from_instalment'), $request->boolean('with_siblings'));

        return response()->json(['data' => [
            'students' => array_map(fn (array $who) => [
                'student' => ['id' => $who['student']->id, 'name' => $who['student']->fullName()],
                'lines' => array_map(fn (array $line) => [
                    'demand_id' => $line['demand']->id,
                    'head' => $line['head'],
                    'instalment' => $line['instalment'],
                    'range' => $line['range'],
                    'due_date' => $line['due_date']->toDateString(),
                    'balance' => self::money($line['balance']),
                    'months' => array_map(fn (array $m) => [
                        'month' => $m['month'],
                        'due_date' => $m['due_date']->toDateString(),
                        'amount' => self::money($m['amount']),
                    ], $line['months']),
                ], $who['lines']),
                'skipped' => $who['skipped'],
            ], $preview['students']),
            'total' => self::money($preview['total']),
            'lines' => $preview['lines'],
        ]]);
    }

    /** POST /students/{student}/fees/split - make it monthly. 201 with one split per student. */
    public function store(FeeSplitRequest $request, Student $student): JsonResponse
    {
        $this->allow($request);

        $made = $this->splits->split($this->session(), $student, (int) $request->validated('from_instalment'), $request->boolean('with_siblings'), (string) $request->validated('note'));

        return response()->json(['data' => array_map(fn (FeeInstalmentSplit $s) => $this->present($s), $made)], 201);
    }

    /** GET /students/{student}/fees/splits - what this student pays monthly now. */
    public function index(Request $request, Student $student): JsonResponse
    {
        $this->allow($request);

        return response()->json(['data' => array_map(
            fn (array $row) => $this->present($row['split']) + ['undoable' => $row['undoable']],
            $this->splits->activeSplits($this->session(), $student),
        )]);
    }

    /** POST /fees/splits/{split}/undo - back to the quarter. */
    public function undo(FeeSplitUndoRequest $request, FeeInstalmentSplit $split): JsonResponse
    {
        $this->allow($request);

        return response()->json(['data' => $this->present($this->splits->undo($split, (string) $request->validated('reason')))]);
    }

    /** @return array<string, mixed> */
    private function present(FeeInstalmentSplit $split): array
    {
        return [
            'id' => $split->id,
            'student_id' => $split->student_id,
            'from_instalment' => $split->from_seq,
            'note' => $split->note,
            'made_at' => $split->created_at?->toIso8601String(),
            'undone_at' => $split->undone_at?->toIso8601String(),
            'months' => $split->demands()->with('head')->orderBy('due_date')->orderBy('fee_head_id')->get()->map(fn (FeeDemand $d) => [
                'demand_id' => $d->id,
                'head' => $d->head?->name,
                'instalment' => $d->instalment_seq,
                'label' => $d->instalmentLabel(),
                'due_date' => $d->due_date?->toDateString(),
                'amount' => self::money((float) $d->gross_amount),
                'cancelled' => $d->status === FeeDemand::CANCELLED,
            ])->values()->all(),
        ];
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()?->can('fees.split'), 403, __('You do not have permission to change how this student pays.'));
    }

    private function session(): AcademicSession
    {
        return AcademicSession::query()->findOrFail(app(SchoolContext::class)->sessionId());
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
