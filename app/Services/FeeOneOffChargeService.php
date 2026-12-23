<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The Fees module's door for bill lines another module raises on a
 * student's fee account (ADR-008) - first used by inventory: a sale "added to
 * the fees" (inventory-module.md §5.3, M19-11), and the check whether a kit's
 * fee head is paid (§5.9, M19-34). The caller passes and gets back plain
 * values - ids and two-decimal strings - and never touches a fee table.
 *
 * A one-off line is made exactly the way a library fine is
 * (LibraryFineService::raiseDemand, L-20): a FeeDemand with no fee
 * assignment, on a system fee head found by its `system_key` (made the first
 * time it is needed, kept off the pricing screens by FeeHead::chargeable()),
 * due the day it is raised, with one `charge` entry in the fee ledger naming
 * the caller's row (`reference_type`, `reference_id`). It shows on Collect
 * fees and Fee dues like any other line; no concession or late fee reaches
 * it (FeeDemand::isOneOff).
 *
 *   systemHead($key, $code, $name)       the head's id, made when missing
 *   raise(...)                           a one-off line; returns its demand id
 *   withdraw($demandId, $reason)         take it back - refused once paid
 *   standing($demandId)                  charged / paid / outstanding
 *   headOutstanding($student, $head)     what is still owed on a head, or null
 *   headStanding($student, $head)        billed and still owed on a head, or null
 *   headOptions()                        the heads a school prices, id => name
 *
 * Everything here runs inside the caller's transaction when there is one.
 */
class FeeOneOffChargeService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeLedgerService $ledger,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * The id of the system head with this key, made the first time. A head
     * the school already made with this code becomes the system's own. The
     * school may rename it; it is always found by its key.
     */
    public function systemHead(string $systemKey, string $code, string $name): int
    {
        $head = FeeHead::query()->where('system_key', $systemKey)->value('id');

        if ($head !== null) {
            return (int) $head;
        }

        $own = FeeHead::query()->where('code', $code)->first();

        if ($own !== null) {
            $own->update(['system_key' => $systemKey]);

            return (int) $own->id;
        }

        try {
            return (int) FeeHead::create([
                'code' => $code,
                'system_key' => $systemKey,
                'name' => $name,
                'kind_id' => $this->lookups->id('fee_head_kind', 'OTHER'),
                'applies_to_code' => $this->lookups->firstMappedTo('fee_applies_to', FeeHead::FOR_EVERYONE),
                'is_refundable' => false,
                'charge_once' => false,
                'sort_order' => 900,
                'is_active' => true,
            ])->id;
        } catch (UniqueConstraintViolationException) {
            // Made at another counter a moment ago.
            return (int) FeeHead::query()->where('system_key', $systemKey)->valueOrFail('id');
        }
    }

    /**
     * Raise a one-off bill line for a student in the current session, due
     * today (or $on), with its charge in the fee ledger.
     *
     * @param  string  $amount  rupees, "1250.00"; more than zero
     * @param  string  $reason  what the parent reads on the statement, up to 200 letters
     * @return int the fee demand's id - keep it to withdraw the line later
     *
     * @throws DomainRefusal
     */
    public function raise(
        int $studentId,
        string $systemKey,
        string $headCode,
        string $headName,
        string $amount,
        string $reason,
        string $referenceType,
        int $referenceId,
        ?string $on = null,
    ): int {
        if (bccomp($amount, '0', 2) <= 0) {
            throw DomainRefusal::forField('amount', __('Nothing to add to the fees: the total is ₹0.'));
        }

        $sessionId = $this->context->sessionId()
            ?? throw new DomainRefusal(__('There is no current session, so nothing can be added to the fees.'));

        $student = Student::query()->find($studentId)
            ?? throw DomainRefusal::forField('student_id', __('Choose the student from the list.'));

        return DB::transaction(function () use ($student, $sessionId, $systemKey, $headCode, $headName, $amount, $reason, $referenceType, $referenceId, $on) {
            $day = $on ?? today()->toDateString();

            $demand = FeeDemand::create([
                'school_id' => $student->school_id,
                'academic_session_id' => $sessionId,
                'student_id' => $student->id,
                'fee_assignment_id' => null,
                'fee_head_id' => $this->systemHead($systemKey, $headCode, $headName),
                'instalment_seq' => 1,
                'fee_plan_instalment_id' => null,
                'due_date' => $day,
                'grace_days' => 0,
                'gross_amount' => $amount,
                'status' => FeeDemand::OPEN,
            ]);

            $this->ledger->post(FeeLedgerEntry::CHARGE, $demand, (float) $amount, $day, mb_substr($reason, 0, 200), $referenceType, $referenceId);

            return (int) $demand->id;
        });
    }

    /**
     * Take a one-off line back: every entry on it is reversed (not deleted)
     * and the line cancelled - the same unwinding as cancelling a fee
     * assignment. **Refused while any payment on it stands**: that money was
     * taken at Collect fees, and giving it back is the receipt's cancellation
     * or a refund there. A line already cancelled is left as it is.
     *
     * @throws DomainRefusal
     */
    public function withdraw(int $demandId, string $reason): void
    {
        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', __('Say why this is being taken off the fees.'));
        }

        DB::transaction(function () use ($demandId, $reason) {
            $demand = FeeDemand::query()
                ->whereKey($demandId)->lockForUpdate()->first()
                ?? throw new DomainRefusal(__('That bill line is not in the fees any more.'));

            if (! $demand->isOneOff()) {
                throw new DomainRefusal(__('Only a line added from outside the fees can be taken back here.'));
            }

            if ($demand->status === FeeDemand::CANCELLED) {
                return;
            }

            $paid = -1 * (float) $demand->entries()->ofType(FeeLedgerEntry::PAYMENT)->whereDoesntHave('reversedBy')->sum('amount');

            if ($paid > 0.004) {
                throw new DomainRefusal(__(':amount of it has already been paid at Collect fees. Cancel that fee receipt first, then try again.', ['amount' => Money::rupees($paid)]));
            }

            foreach ($demand->entries()->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get() as $entry) {
                $this->ledger->reverse($entry, mb_substr($reason, 0, 200));
            }

            $demand->update(['status' => FeeDemand::CANCELLED]);
        });
    }

    /**
     * Where a one-off line stands.
     *
     * @return array{charged: string, paid: string, outstanding: string, cancelled: bool}
     */
    public function standing(int $demandId): array
    {
        $demand = FeeDemand::query()
            ->whereKey($demandId)->first();

        if ($demand === null) {
            return ['charged' => '0.00', 'paid' => '0.00', 'outstanding' => '0.00', 'cancelled' => true];
        }

        $paid = -1 * (float) $demand->entries()->ofType(FeeLedgerEntry::PAYMENT)->whereDoesntHave('reversedBy')->sum('amount');

        return [
            'charged' => number_format((float) $demand->gross_amount, 2, '.', ''),
            'paid' => number_format(max(0.0, $paid), 2, '.', ''),
            'outstanding' => number_format(max(0.0, $demand->balance()), 2, '.', ''),
            'cancelled' => $demand->status === FeeDemand::CANCELLED,
        ];
    }

    /**
     * What a student still owes on one fee head this session (or the one
     * given), over every open bill line of it - "0.00" once concessions,
     * waivers and payments have cleared it. Null when the student has no
     * bill line on that head at all.
     */
    public function headOutstanding(int $studentId, int $feeHeadId, ?int $sessionId = null): ?string
    {
        return $this->headStanding($studentId, $feeHeadId, $sessionId)['outstanding'] ?? null;
    }

    /**
     * A student's position on one fee head this session (or the one given):
     * what was billed on it (gross, every bill line not cancelled) and what
     * is still owed. Null when the student has no bill line on that head.
     *
     * @return array{billed: string, outstanding: string}|null
     */
    public function headStanding(int $studentId, int $feeHeadId, ?int $sessionId = null): ?array
    {
        $sessionId ??= $this->context->sessionId();

        $demands = FeeDemand::query()
            ->where('student_id', $studentId)
            ->where('fee_head_id', $feeHeadId)
            ->when($sessionId !== null, fn ($q) => $q->where('academic_session_id', $sessionId))
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->withSum('entries as balance', 'amount')
            ->get();

        if ($demands->isEmpty()) {
            return null;
        }

        $owed = $demands->where('status', FeeDemand::OPEN)->sum(fn (FeeDemand $d) => max(0.0, (float) $d->getAttribute('balance')));

        return [
            'billed' => number_format(Money::paise((float) $demands->sum(fn (FeeDemand $d) => (float) $d->gross_amount)), 2, '.', ''),
            'outstanding' => number_format(Money::paise($owed), 2, '.', ''),
        ];
    }

    /**
     * The fee heads a school prices - every active head but the system's
     * own - id => name, for a dropdown that links something to a head.
     *
     * @return array<int, string>
     */
    public function headOptions(): array
    {
        return FeeHead::query()->where('is_active', true)->chargeable()
            ->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /** The name of a fee head, or null when there is no such head. */
    public function headName(int $feeHeadId): ?string
    {
        $name = FeeHead::query()->withTrashed()->whereKey($feeHeadId)->value('name');

        return $name === null ? null : (string) $name;
    }
}
