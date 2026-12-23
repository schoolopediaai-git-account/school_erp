<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\DB;

/**
 * A student's own transport fee (owner, 2026-11-16): ONE bill line a year, the
 * total, on the system head "Transport fees" - a one-off line made by
 * FeeOneOffChargeService, the same way previous year fees are. A receipt on it
 * posts to the head's own income ledger, "Transport fees" under Fee income
 * (ChartOfAccountsService::FEE_HEAD_LEDGERS).
 *
 * Used by Collect fees -> Transport fees (AssignsTransportFees, typed as a
 * monthly figure × months) and by the fee payments import (owner, 2026-11-18:
 * "Transport Fee yea student wise add hoga like previous year fees"), which
 * enters the line from the sheet's Transport Fee rows.
 */
class TransportFeeService
{
    /** `fee_heads.system_key` of the head every transport line is billed on. */
    public const HEAD_KEY = 'transport_fees';

    public const HEAD_CODE = 'TRANSPORT_FEES';

    public const HEAD_NAME = 'Transport fees';

    /** `fee_ledger_entries.reference_type` of a transport line's charge. */
    public const REF = 'transport_fee';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeOneOffChargeService $oneOff,
    ) {}

    /**
     * The student's live transport lines this session, keyed by bill line.
     *
     * @return array<int, array{id: int, amount: float, paid: float, outstanding: float, detail: string}>
     */
    public function lines(Student $student, ?int $sessionId = null): array
    {
        $sessionId ??= $this->context->sessionId();
        $headId = FeeHead::query()->where('system_key', self::HEAD_KEY)->value('id');

        if ($sessionId === null || $headId === null) {
            return [];
        }

        $demands = FeeDemand::query()
            ->where('academic_session_id', $sessionId)
            ->where('student_id', $student->id)
            ->where('fee_head_id', $headId)
            ->whereNull('fee_assignment_id')
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->with('entries')
            ->orderBy('id')
            ->get();

        $out = [];
        foreach ($demands as $demand) {
            $live = $demand->entries->filter(fn (FeeLedgerEntry $e) => $e->reversal_of_id === null
                && ! $demand->entries->contains('reversal_of_id', $e->id));
            $charge = $live->firstWhere('type', FeeLedgerEntry::CHARGE);
            $paid = -1 * (float) $live->where('type', FeeLedgerEntry::PAYMENT)->sum('amount');

            $out[(int) $demand->id] = [
                'id' => (int) $demand->id,
                'amount' => (float) $demand->gross_amount,
                'paid' => max(0.0, Money::paise($paid)),
                'outstanding' => $demand->status === FeeDemand::OPEN ? max(0.0, Money::paise($demand->balance())) : 0.0,
                'detail' => (string) ($charge?->reason ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Give the student a transport fee of $total this session, due $on
     * (today when null). Refused when the student already has one - one line
     * a year; take it off first to change it.
     *
     * @param  string  $total  rupees, "9600.00"
     * @return int the bill line's id
     *
     * @throws DomainRefusal
     */
    public function add(Student $student, string $total, string $reason, ?string $on = null): int
    {
        return DB::transaction(function () use ($student, $total, $reason, $on) {
            // The student row is the lock: two desks cannot both pass the
            // "already has one" check.
            Student::query()->whereKey($student->id)->lockForUpdate()->first();

            $existing = $this->lines($student);
            if ($existing !== []) {
                $line = reset($existing);

                throw new DomainRefusal(__(':name already has a transport fee of :amount this year. Remove it first to change it.', [
                    'name' => $student->fullName(),
                    'amount' => Money::rupees((float) $line['amount']),
                ]));
            }

            return $this->oneOff->raise(
                (int) $student->id,
                self::HEAD_KEY,
                self::HEAD_CODE,
                self::HEAD_NAME,
                $total,
                $reason,
                self::REF,
                (int) $student->id,
                $on,
            );
        });
    }

    /** Take a transport line off (reversed, never deleted) - refused once anything is paid on it. */
    public function remove(int $demandId, string $reason): void
    {
        $this->oneOff->withdraw($demandId, $reason);
    }
}
