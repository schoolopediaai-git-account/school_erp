<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePreviousYearDue;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Previous year pending fees (owner, 2026-10-24): what a student did not pay
 * in an earlier year, put on this year's fees as one line, so the cashier
 * collects it at Collect fees with the normal flow - it gets a fee receipt,
 * and FeePoster credits the ledger "Previous year fees" (previous_year_fees,
 * ChartOfAccountsService::FEE_HEAD_LEDGERS). Raising the line posts nothing
 * to Accounts (cash basis).
 *
 * The line is a one-off fee demand (FeeOneOffChargeService::raise) on the
 * system head previous_year_dues, due the day it is added: no concession and
 * no late fee reaches it. A FeePreviousYearDue row beside it says which year
 * it is for, and what it carried.
 *
 * **Carry forward.** When the previous session in this ERP still has unpaid
 * lines for the student, they can be brought forward so the money is owed
 * once, not twice. Each such line gets a carry_forward entry of minus what it
 * owes (FeeLedgerService::carryOut, reference previous_year_due -> the row)
 * and the status CARRIED: it then owes nothing there - not paid, not waived -
 * leaves that year's Fee dues and defaulter lists, and gets no late fee. Its
 * charges and payments, and the old receipts, are untouched. Removing the new
 * line (only while nothing is paid on it) reverses those entries and opens
 * the old lines again.
 *
 *   suggestion($student)                  the previous session and what it still owes
 *   add($student, $data, $userId)         add the line; returns its fee demand id
 *   remove($demandId, $reason, $userId)   take it off again, undoing the carry
 *   lines($student)                       the student's lines this session
 */
class PreviousYearDuesService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeCalculationService $calculator,
        private readonly FeeLedgerService $ledger,
        private readonly FeeOneOffChargeService $oneOff,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * The session before the current one (by start date), and what the
     * student still owes there - each open line as the counter would charge
     * it today, late fee included (FeeCalculationService::quote). Read-only.
     * Amount "0.00" and nulls when there is no previous session or nothing
     * is owed in it.
     *
     * @return array{session_id: ?int, session_name: ?string, amount: string, demand_ids: list<int>}
     */
    public function suggestion(Student $student): array
    {
        $none = ['session_id' => null, 'session_name' => null, 'amount' => '0.00', 'demand_ids' => []];

        $previous = $this->previousSession();

        if ($previous === null) {
            return $none;
        }

        $lines = $this->calculator->quote($student, today(), (int) $previous->id)['lines'];
        $owed = Money::paise(array_sum(array_column($lines, 'balance')));

        if ($owed <= 0.004) {
            return $none;
        }

        return [
            'session_id' => (int) $previous->id,
            'session_name' => (string) $previous->name,
            'amount' => number_format($owed, 2, '.', ''),
            'demand_ids' => array_map(fn (array $line) => (int) $line['demand']->id, $lines),
        ];
    }

    /**
     * Put a Previous year pending fees line on the student's fees this
     * session.
     *
     *   amount    rupees, more than zero ("4500" or "4500.50")
     *   for_year  the year it is for, as the parent knows it ("2025-26")
     *   note      optional, up to 500 letters
     *   carry     bring the previous session's unpaid lines forward
     *
     * The amount may differ from what is brought forward (the owner wanted
     * it editable); the activity log keeps both figures.
     *
     * @param  array{amount?: mixed, for_year?: mixed, note?: mixed, carry?: mixed}  $data
     * @return int the new line's fee demand id
     *
     * @throws DomainRefusal
     */
    public function add(Student $student, array $data, int $userId): int
    {
        $amount = $this->amount($data['amount'] ?? null);
        $forYear = trim((string) ($data['for_year'] ?? ''));
        $note = trim((string) ($data['note'] ?? ''));
        $carry = filter_var($data['carry'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($forYear === '') {
            throw DomainRefusal::forField('for_year', __('Say which year these fees are for, like 2025-26.'));
        }

        if (mb_strlen($forYear) > 40) {
            throw DomainRefusal::forField('for_year', __('The year can be up to 40 letters long.'));
        }

        if (mb_strlen($note) > 500) {
            throw DomainRefusal::forField('note', __('The note can be up to 500 letters long.'));
        }

        $session = $this->context->session()
            ?? throw new DomainRefusal(__('There is no current session, so nothing can be added to the fees.'));

        if ((int) $student->school_id !== (int) $this->context->schoolId()) {
            throw DomainRefusal::forField('student_id', __('Choose the student from the list.'));
        }

        $previous = $carry ? $this->previousSession() : null;

        if ($carry && $previous === null) {
            throw DomainRefusal::forField('carry', __('There is no earlier year in this system to bring fees from. Untick “Bring this forward” and type the amount.'));
        }

        return DB::transaction(function () use ($student, $session, $previous, $amount, $forYear, $note, $userId) {
            // Two people adding for the same child at once: the second waits
            // here, then sees the first one's line.
            Student::query()->whereKey($student->id)->lockForUpdate()->first();

            $this->refuseSameYear($student, (int) $session->id, $forYear);

            $carried = [];

            if ($previous !== null) {
                // What is carried is exactly what suggestion() showed: the
                // ledger is brought fully up to the rules first - concessions,
                // the late fee to today, a late fee cut on a line cleared by
                // a concession or waiver - so each line's ledger balance is
                // its quote() balance (owner, 2026-11-24: one figure on
                // every page).
                $this->calculator->refresh($student, today(), (int) $previous->id);

                $carried = FeeDemand::query()
                    ->where('student_id', $student->id)
                    ->where('academic_session_id', $previous->id)
                    ->open()
                    ->orderBy('due_date')->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->map(fn (FeeDemand $d) => [$d, $d->balance()])
                    ->filter(fn (array $pair) => $pair[1] > 0.004)
                    ->values()
                    ->all();

                if ($carried === []) {
                    throw DomainRefusal::forField('carry', __('Nothing is owed for :year any more, so there is nothing to bring forward.', ['year' => $previous->name]));
                }
            }

            $row = FeePreviousYearDue::create([
                'school_id' => $student->school_id,
                'academic_session_id' => $session->id,
                'student_id' => $student->id,
                'for_year' => $forYear,
                'from_session_id' => $previous?->id,
                'amount' => $amount,
                'carried_amount' => 0,
                'note' => $note === '' ? null : $note,
                'created_by' => $userId,
            ]);

            $demandId = $this->oneOff->raise(
                (int) $student->id,
                FeePreviousYearDue::HEAD_KEY,
                FeePreviousYearDue::HEAD_CODE,
                FeePreviousYearDue::HEAD_NAME,
                $amount,
                self::label($forYear),
                FeePreviousYearDue::LEDGER_REF,
                (int) $row->id,
            );

            $total = 0.0;

            foreach ($carried as [$demand, $balance]) {
                $this->ledger->carryOut(
                    $demand,
                    $balance,
                    mb_substr(__('Brought forward to :session as Previous year pending fees', ['session' => $session->name]), 0, 200),
                    FeePreviousYearDue::LEDGER_REF,
                    (int) $row->id,
                    today(),
                );
                $total = Money::paise($total + $balance);
            }

            $row->update(['fee_demand_id' => $demandId, 'carried_amount' => $total]);

            $this->activity->log(
                'fee.previous_dues.added',
                $total > 0.004
                    ? sprintf('Added previous year pending fees of %s (%s) for %s, bringing forward %s owed on %d bill lines of %s', Money::rupees((float) $amount), $forYear, $student->fullName(), Money::rupees($total), count($carried), $previous?->name)
                    : sprintf('Added previous year pending fees of %s (%s) for %s', Money::rupees((float) $amount), $forYear, $student->fullName()),
                $row,
                subjectLabel: $student->fullName(),
            );

            return $demandId;
        });
    }

    /**
     * Take a Previous year pending fees line off - only while nothing is
     * paid on it. Its entries are reversed (never deleted), the line is
     * cancelled, and whatever it brought forward owes again in its own year.
     * A line already removed is left as it is.
     *
     * @throws DomainRefusal
     */
    public function remove(int $demandId, string $reason, int $userId): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why this line is being removed.'));
        }

        DB::transaction(function () use ($demandId, $reason, $userId) {
            $row = FeePreviousYearDue::query()->where('fee_demand_id', $demandId)->lockForUpdate()->first()
                ?? throw new DomainRefusal(__('That is not a previous year pending fees line.'));

            if ($row->isRemoved()) {
                return;
            }

            $standing = $this->oneOff->standing($demandId);

            if (bccomp($standing['paid'], '0', 2) > 0) {
                throw new DomainRefusal(__(':amount of it has already been paid, so it cannot be removed. Cancel that fee receipt first, then try again.', ['amount' => Money::rupees((float) $standing['paid'])]));
            }

            $this->oneOff->withdraw($demandId, mb_substr($reason, 0, 200));

            $carries = FeeLedgerEntry::query()
                ->where('reference_type', FeePreviousYearDue::LEDGER_REF)
                ->where('reference_id', $row->id)
                ->ofType(FeeLedgerEntry::CARRY_FORWARD)
                ->whereDoesntHave('reversedBy')
                ->with('demand')
                ->get();

            foreach ($carries as $entry) {
                $this->ledger->reverse($entry, mb_substr(__('Previous year pending fees line removed: :reason', ['reason' => $reason]), 0, 200));

                if ($entry->demand !== null && $entry->demand->status === FeeDemand::CARRIED) {
                    $entry->demand->update(['status' => FeeDemand::OPEN]);
                }
            }

            $row->update(['removed_at' => now(), 'removed_by' => $userId, 'removed_reason' => mb_substr($reason, 0, 300)]);

            $student = $row->student;

            $this->activity->log(
                'fee.previous_dues.removed',
                sprintf(
                    'Removed previous year pending fees of %s (%s) for %s%s — %s',
                    Money::rupees((float) $row->amount),
                    $row->for_year,
                    $student?->fullName() ?? 'a student',
                    $carries->isNotEmpty() ? sprintf('; %d bill lines of the earlier year owe again', $carries->count()) : '',
                    $reason,
                ),
                $row,
                subjectLabel: $student?->fullName(),
            );
        });
    }

    /**
     * The student's Previous year pending fees lines this session, oldest
     * first; removed ones left out. `id` is the fee demand id - the line on
     * Collect fees, and what remove() takes.
     *
     * @return list<array{id: int, row_id: int, for_year: string, label: string, amount: string, carried: string, paid: string, outstanding: string, removable: bool, added_by: ?string, added_at: ?Carbon, note: ?string}>
     */
    public function lines(Student $student): array
    {
        $sessionId = $this->context->sessionId();

        if ($sessionId === null) {
            return [];
        }

        return FeePreviousYearDue::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNull('removed_at')
            ->whereNotNull('fee_demand_id')
            ->with('creator:id,name')
            ->orderBy('id')
            ->get()
            ->map(function (FeePreviousYearDue $row) {
                $standing = $this->oneOff->standing((int) $row->fee_demand_id);

                return [
                    'id' => (int) $row->fee_demand_id,
                    'row_id' => (int) $row->id,
                    'for_year' => $row->for_year,
                    'label' => self::label($row->for_year),
                    'amount' => number_format((float) $row->amount, 2, '.', ''),
                    'carried' => number_format((float) $row->carried_amount, 2, '.', ''),
                    'paid' => $standing['paid'],
                    'outstanding' => $standing['outstanding'],
                    'removable' => bccomp($standing['paid'], '0', 2) <= 0,
                    'added_by' => $row->creator?->name,
                    'added_at' => $row->created_at,
                    'note' => $row->note,
                ];
            })
            ->values()
            ->all();
    }

    /** "Previous year pending fees (2025-26)" - how the line reads everywhere. */
    public static function label(string $forYear): string
    {
        return __('Previous year pending fees (:year)', ['year' => $forYear]);
    }

    /** The session before the one being worked in, by start date; null when there is none. */
    public function previousSession(): ?AcademicSession
    {
        $current = $this->context->session();

        if ($current === null) {
            return null;
        }

        return AcademicSession::query()
            ->where('starts_on', '<', $current->starts_on)
            ->orderByDesc('starts_on')
            ->first();
    }

    /** "4500", "4,500.50", 4500 -> "4500.00"; refused unless more than zero. */
    private function amount(mixed $value): string
    {
        $text = str_replace([',', '₹', ' '], '', trim((string) (is_scalar($value) ? $value : '')));

        if ($text === '' || preg_match('/^\d{1,10}(\.\d{1,2})?$/', $text) !== 1) {
            throw DomainRefusal::forField('amount', __('Type the amount in rupees, like 4500 or 4500.50.'));
        }

        if (bccomp($text, '0', 2) <= 0) {
            throw DomainRefusal::forField('amount', __('The amount must be more than ₹0.'));
        }

        return bcadd($text, '0', 2);
    }

    /**
     * One line per year at a time: a second one for the same year is refused
     * while the first still owes anything. Once it is paid, or removed, the
     * year can be added again.
     */
    private function refuseSameYear(Student $student, int $sessionId, string $forYear): void
    {
        $same = FeePreviousYearDue::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNull('removed_at')
            ->whereNotNull('fee_demand_id')
            ->get()
            ->filter(fn (FeePreviousYearDue $row) => mb_strtolower(trim($row->for_year)) === mb_strtolower($forYear));

        foreach ($same as $row) {
            if (bccomp($this->oneOff->standing((int) $row->fee_demand_id)['outstanding'], '0', 2) > 0) {
                throw DomainRefusal::forField('for_year', __('Previous year pending fees for :year are already on this student’s fees. Collect or remove that line first.', ['year' => $row->for_year]));
            }
        }
    }
}
