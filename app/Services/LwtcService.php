<?php

namespace App\Services;

use App\Events\LwtcPaymentRecorded;
use App\Events\LwtcReceiptCancelled;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\LwtcPoster;
use App\Models\Accounts\Ledger;
use App\Models\Enrollment;
use App\Models\LwtcReceipt;
use App\Models\LwtcStudent;
use App\Models\Student;
use App\Services\Accounts\PostingService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Students who left without a TC - LWTC (owner, 2026-10-24).
 *
 * A student who took admission but neither pays nor attends is marked LWTC:
 *
 *   - their status becomes the student_status that maps to LWTC, and their
 *     enrolment's status becomes LWTC, so they leave every register, roll,
 *     marks list, ID card run and promotion - all of which read ACTIVE only;
 *   - what they owe is typed by hand (it starts at nothing) and posts
 *     nothing - the books are cash basis;
 *   - money received, part payments too, gets its own receipt in the LWTC
 *     series (LWTC/2026-27/0001) and a Receipt voucher in Accounts:
 *     Dr cash/bank, Cr "LWTC fees recovered" (LwtcPoster);
 *   - a wrong receipt is cancelled with a reason, and its voucher reversed;
 *   - "Make active again" puts back the status and enrolment status they
 *     had. The due and the receipts stay.
 *
 * The normal fee module is not touched: dues raised there stay as they are.
 *
 * The one door for the LWTC list, the Students list and any API.
 */
class LwtcService
{
    /** The receipt series (DocumentNumberService), one per session. */
    public const SERIES = 'LWTC';

    /** The behaviour (lookups.maps_to) and the enrolment status. */
    public const STATUS = 'LWTC';

    /**
     * True while mark() or reactivate() is changing a student itself, so the
     * Student / Enrollment hooks (follow()) leave the row to them.
     */
    private static bool $busy = false;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly DocumentNumberService $numbers,
        private readonly PostingService $posting,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Mark students LWTC. One already on the open list is skipped, and so is
     * one who has a TC (their status works as Transferred) - they left with
     * one. A student made active again before reopens their old row.
     *
     * @param  list<int>  $studentIds
     * @return int how many were marked
     *
     * @throws DomainRefusal
     */
    public function mark(array $studentIds, string $markedOn, ?string $note, int $userId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));

        if ($ids === []) {
            throw DomainRefusal::forField('students', __('Tick the students to mark as LWTC.'));
        }

        $on = $this->date($markedOn, 'marked_on');
        $note = filled($note) ? trim((string) $note) : null;
        $lwtc = $this->lwtcStatusCode();
        $sessionId = $this->context->sessionId();

        return self::quietly(fn () => DB::transaction(function () use ($ids, $on, $note, $userId, $lwtc, $sessionId) {
            $marked = 0;

            $students = Student::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            foreach ($students as $student) {
                if ($student->status === 'TRANSFERRED') {
                    continue;
                }

                $row = LwtcStudent::query()->where('student_id', $student->id)->lockForUpdate()->first();

                if ($row !== null && $row->isOpen()) {
                    continue;
                }

                $enrollment = $this->enrollmentOf($student, $sessionId);
                // A student already LWTC by hand (Edit student) has nothing else to go back to.
                $previous = $student->status === self::STATUS ? null : $student->status_id;

                $values = [
                    'marked_on' => $on->toDateString(),
                    'marked_by' => $userId,
                    'previous_status_id' => $previous,
                    'enrollment_id' => $enrollment?->id,
                    'previous_enrollment_status' => $enrollment !== null && $enrollment->status !== self::STATUS ? $enrollment->status : null,
                    'note' => $note,
                    'reactivated_at' => null,
                    'reactivated_by' => null,
                ];

                $reopened = $row !== null;
                $row = $reopened
                    ? tap($row)->update($values)
                    : LwtcStudent::create($values + ['school_id' => $student->school_id, 'student_id' => $student->id]);

                $student->update(['status_code' => $lwtc]);
                $enrollment?->update(['status' => self::STATUS]);

                $this->activity->log(
                    'student.lwtc',
                    sprintf(
                        '%s %s as LWTC (left without TC) from %s%s',
                        $reopened ? 'Marked again' : 'Marked',
                        $student->fullName(),
                        $on->format('d/m/Y'),
                        $note !== null ? ' - '.$note : '',
                    ),
                    $row,
                    subjectLabel: $student->fullName(),
                );

                $marked++;
            }

            return $marked;
        }));
    }

    /**
     * Type what the student owes. Never below nothing, and never below what
     * has already been received. Posts nothing.
     *
     * @throws DomainRefusal
     */
    public function setDue(LwtcStudent $row, string|int|float $amount, int $userId): void
    {
        $due = $this->amount($amount, 'due_amount');

        if (bccomp($due, '0', 2) < 0) {
            throw DomainRefusal::forField('due_amount', __('The amount due cannot be less than nothing.'));
        }

        DB::transaction(function () use ($row, $due) {
            /** @var LwtcStudent $locked */
            $locked = LwtcStudent::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $received = $locked->received();

            if (bccomp($due, $received, 2) < 0) {
                throw DomainRefusal::forField('due_amount', __(':received has already been received. The amount due cannot be less than that.', [
                    'received' => Money::rupees((float) $received),
                ]));
            }

            $before = bcadd((string) $locked->due_amount, '0', 2);

            if (bccomp($before, $due, 2) === 0) {
                return;
            }

            $locked->update(['due_amount' => $due]);

            $this->activity->log(
                'lwtc.due',
                sprintf('LWTC due for %s changed from %s to %s', $this->nameOf($locked), Money::rupees((float) $before), Money::rupees((float) $due)),
                $locked,
                ['due_amount' => ['from' => $before, 'to' => $due]],
                $this->nameOf($locked),
            );

            $row->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Record money received: amount, received_at ('Y-m-d H:i', the school's
     * time), mode_code, and optionally deposit_ledger_id, reference, note.
     * Refused when nothing or more than the balance is received.
     *
     * The receipt, its number and its voucher are one transaction: a refusal
     * from the books (a locked month) refuses the receive and gives the
     * number back.
     *
     * @param  array{amount?: mixed, received_at?: ?string, mode_code?: ?string, deposit_ledger_id?: int|string|null, reference?: ?string, note?: ?string}  $data
     *
     * @throws DomainRefusal
     */
    public function receive(LwtcStudent $row, array $data, int $userId): LwtcReceipt
    {
        $amount = $this->amount($data['amount'] ?? null, 'amount');

        if (bccomp($amount, '0', 2) <= 0) {
            throw DomainRefusal::forField('amount', __('Enter how much was received.'));
        }

        $at = $this->dateTime($data['received_at'] ?? null);

        $modeCode = strtoupper(trim((string) ($data['mode_code'] ?? '')));

        if ($modeCode === '' || ! array_key_exists($modeCode, $this->paymentModes())) {
            throw DomainRefusal::forField('mode_code', __('Pick how the money was paid.'));
        }

        // One of the school's own bank accounts in use - never on cash,
        // which lands in the cash ledger.
        $depositId = $modeCode !== 'CASH' && filled($data['deposit_ledger_id'] ?? null) ? (int) $data['deposit_ledger_id'] : null;

        // Multi-company (plan §4.3, §5.6): a bank account of the student's
        // own company, and a student this cashier may take money for.
        $companies = app(FeeCompanyService::class);
        $companies->assertMayCollectFor((int) $row->student_id);

        if ($depositId !== null && ! array_key_exists($depositId, $this->bankAccounts((int) $row->student_id))) {
            throw DomainRefusal::forField('deposit_ledger_id', $companies->isMulti()
                ? __('Pick one of the bank accounts of this student’s school.')
                : __('Pick one of the school’s bank accounts.'));
        }

        $session = $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('Pick an academic session first.'));
        }

        $reference = filled($data['reference'] ?? null) ? mb_substr(trim((string) $data['reference']), 0, 100) : null;
        $note = filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 500) : null;

        return DB::transaction(function () use ($row, $amount, $at, $modeCode, $depositId, $session, $reference, $note, $userId) {
            // Two people receiving for the same student queue here, so the
            // balance each one checks is the balance after the other.
            /** @var LwtcStudent $locked */
            $locked = LwtcStudent::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $balance = $locked->balance();

            if (bccomp($amount, $balance, 2) > 0) {
                throw DomainRefusal::forField('amount', bccomp($balance, '0', 2) > 0
                    ? __('Only :balance is left to pay. Enter that much or less, or change the amount due first.', ['balance' => Money::rupees((float) $balance)])
                    : __('Nothing is left to pay. Change the amount due first.'));
            }

            $receipt = LwtcReceipt::create([
                'school_id' => $locked->school_id,
                'lwtc_student_id' => $locked->id,
                'student_id' => $locked->student_id,
                'academic_session_id' => $session->id,
                'receipt_no' => app(ReceiptSeries::class)->nextLwtcNumber((int) $locked->student_id, $session, (int) $locked->school_id),
                'received_at' => $at->format('Y-m-d H:i:s'),
                'amount' => $amount,
                'mode_code' => $modeCode,
                'deposit_ledger_id' => $depositId,
                'reference' => $reference,
                'note' => $note,
                'received_by' => $userId,
            ]);

            // Accounts posts it here and now (PostLwtcToAccounts); a refusal
            // from the books rolls all of this back.
            try {
                event(LwtcPaymentRecorded::fromReceipt($receipt));
            } catch (DomainRefusal $refusal) {
                throw new DomainRefusal(__('Accounts did not take this receipt: :why', ['why' => $refusal->getMessage()]), $refusal->field === 'voucher_date' ? 'received_at' : null);
            }

            // In the student's company, whichever company is current here.
            $voucher = $this->posting->bySourceKeyInAnyCompany(LwtcPoster::receiptKey($receipt->id));
            $receipt->update(['voucher_id' => $voucher?->id]);

            $this->activity->log(
                'lwtc.received',
                sprintf(
                    'Received %s from %s (LWTC) - receipt %s, %s, %s',
                    Money::rupees((float) $amount),
                    $this->nameOf($locked),
                    $receipt->receipt_no,
                    $modeCode,
                    $at->format('d/m/Y H:i'),
                ),
                $receipt,
                subjectLabel: $receipt->receipt_no,
            );

            return $receipt->refresh();
        });
    }

    /**
     * Cancel a wrong receipt. It keeps its number and row; who and when and
     * why are kept on it, and its voucher is reversed in Accounts.
     *
     * @throws DomainRefusal
     */
    public function cancel(LwtcReceipt $receipt, string $reason, int $userId): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why this receipt is being cancelled.'));
        }

        DB::transaction(function () use ($receipt, $reason, $userId) {
            /** @var LwtcReceipt $locked */
            $locked = LwtcReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new DomainRefusal(__('Receipt :no is already cancelled.', ['no' => $locked->receipt_no]));
            }

            $locked->update([
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => mb_substr($reason, 0, 300),
            ]);

            try {
                event(LwtcReceiptCancelled::fromReceipt($locked));
            } catch (DomainRefusal $refusal) {
                throw new DomainRefusal(__('Accounts did not take the cancellation: :why', ['why' => $refusal->getMessage()]));
            }

            $this->activity->log(
                'lwtc.receipt.cancelled',
                sprintf(
                    'Cancelled LWTC receipt %s for %s (%s) - %s',
                    $locked->receipt_no,
                    $locked->student?->fullName() ?? __('a student'),
                    Money::rupees((float) $locked->amount),
                    $reason,
                ),
                $locked,
                subjectLabel: $locked->receipt_no,
            );

            $receipt->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Make the student active again: back to the status and enrolment status
     * they had before (Active when nothing was kept). The due and the
     * receipts stay on the row.
     *
     * @throws DomainRefusal
     */
    public function reactivate(LwtcStudent $row, int $userId): void
    {
        self::quietly(fn () => DB::transaction(function () use ($row, $userId) {
            /** @var LwtcStudent $locked */
            $locked = LwtcStudent::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new DomainRefusal(__(':name is already active again.', ['name' => $this->nameOf($locked)]));
            }

            $student = Student::withTrashed()->lockForUpdate()->find($locked->student_id);

            // Only while they are still LWTC: a status somebody has changed
            // since is theirs to keep.
            if ($student !== null && $student->status === self::STATUS) {
                $back = $this->lookups->code($locked->previous_status_id);

                if ($back === null || $this->lookups->mapsTo('student_status', $back) === self::STATUS) {
                    $back = $this->lookups->firstMappedTo('student_status', 'ACTIVE');
                }

                $student->update(['status_code' => $back]);
            }

            $enrollment = $locked->enrollment_id !== null ? Enrollment::query()->lockForUpdate()->find($locked->enrollment_id) : null;

            if ($enrollment !== null && $enrollment->status === self::STATUS) {
                $enrollment->update(['status' => $locked->previous_enrollment_status ?: 'ACTIVE']);
            }

            $locked->update(['reactivated_at' => now(), 'reactivated_by' => $userId]);

            $this->activity->log(
                'student.lwtc.reactivated',
                sprintf('Made %s active again (was LWTC)', $this->nameOf($locked)),
                $locked,
                subjectLabel: $this->nameOf($locked),
            );

            $row->setRawAttributes($locked->getAttributes(), true);
        }));
    }

    /**
     * Keep the LWTC list in step with the student's status, whichever way it
     * changed - an import, an Edit student save, a script (owner 2026-11-12:
     * "jab student ko LWTC mark ho jaye tabhi wo fees ke LWTC list main").
     *
     *   - status LWTC, no open row: the row is opened (or reopened), dated
     *     today, and the enrolment goes off the roll as Mark as LWTC does;
     *   - status LWTC, open row with no enrolment yet (an import writes the
     *     student before the enrolment): the enrolment is taken off the roll;
     *   - any other status, open row: the row is closed as made active again,
     *     and the enrolment gets back the status it had.
     *
     * Called by the Student and Enrollment hooks; mark() and reactivate()
     * do this themselves and are left alone.
     */
    public function follow(Student $student, ?int $statusBefore = null): void
    {
        if (self::$busy || ! $student->exists || $student->trashed()) {
            return;
        }

        self::quietly(fn () => DB::transaction(function () use ($student, $statusBefore) {
            // scope-exempt: the student's own school, whatever the context.
            $row = LwtcStudent::withoutGlobalScopes()
                ->where('school_id', $student->school_id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            $userId = auth()->id();

            if ($student->status === self::STATUS) {
                if ($row !== null && $row->isOpen()) {
                    if ($row->enrollment_id === null && ($enrollment = $this->enrollmentOf($student, $this->context->sessionId())) !== null) {
                        $row->update([
                            'enrollment_id' => $enrollment->id,
                            'previous_enrollment_status' => $enrollment->status !== self::STATUS ? $enrollment->status : null,
                        ]);
                        $enrollment->status === self::STATUS || $enrollment->update(['status' => self::STATUS]);
                    }

                    return;
                }

                $enrollment = $this->enrollmentOf($student, $this->context->sessionId());
                $previous = $statusBefore !== null && $this->lookups->mapsTo('student_status', (string) $this->lookups->code($statusBefore)) !== self::STATUS
                    ? $statusBefore
                    : null;

                $values = [
                    'marked_on' => now()->toDateString(),
                    'marked_by' => $userId,
                    'previous_status_id' => $previous,
                    'enrollment_id' => $enrollment?->id,
                    'previous_enrollment_status' => $enrollment !== null && $enrollment->status !== self::STATUS ? $enrollment->status : null,
                    'note' => null,
                    'reactivated_at' => null,
                    'reactivated_by' => null,
                ];

                $reopened = $row !== null;
                $row = $reopened
                    ? tap($row)->update($values)
                    : LwtcStudent::create($values + ['school_id' => $student->school_id, 'student_id' => $student->id]);

                if ($enrollment !== null && $enrollment->status !== self::STATUS) {
                    $enrollment->update(['status' => self::STATUS]);
                }

                $this->activity->log(
                    'student.lwtc',
                    sprintf('%s %s as LWTC (left without TC) - status changed to LWTC', $reopened ? 'Marked again' : 'Marked', $student->fullName()),
                    $row,
                    subjectLabel: $student->fullName(),
                );

                return;
            }

            if ($row === null || ! $row->isOpen()) {
                return;
            }

            $enrollment = $row->enrollment_id !== null ? Enrollment::query()->lockForUpdate()->find($row->enrollment_id) : null;

            if ($enrollment !== null && $enrollment->status === self::STATUS) {
                $enrollment->update(['status' => $row->previous_enrollment_status ?: 'ACTIVE']);
            }

            $row->update(['reactivated_at' => now(), 'reactivated_by' => $userId]);

            $this->activity->log(
                'student.lwtc.reactivated',
                sprintf('Made %s active again (was LWTC) - status changed', $student->fullName()),
                $row,
                subjectLabel: $student->fullName(),
            );
        }));
    }

    /**
     * Run with the Student / Enrollment hooks quiet: this service is the one
     * changing the student.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private static function quietly(callable $work): mixed
    {
        $was = self::$busy;
        self::$busy = true;

        try {
            return $work();
        } finally {
            self::$busy = $was;
        }
    }

    /**
     * How money can be paid - the school's payment modes, as Collect fees
     * offers them.
     *
     * @return array<string, string> code => label
     */
    public function paymentModes(): array
    {
        return $this->lookups->options('payment_mode');
    }

    /**
     * The bank accounts in use, as Collect fees offers them:
     * "School Fees A/c · State Bank of India · A/c 30123456789" - those of
     * the student's accounts company (multi-company plan §4.3); with no
     * student, the default company's.
     *
     * @return array<int, string> ledger id => label
     */
    public function bankAccounts(?int $studentId = null): array
    {
        return app(FeeCompanyService::class)->bankAccountsFor($studentId);
    }

    /** "LWTC/2026-27/0001" */
    public static function formatNumber(string $sessionName, int $serial): string
    {
        return self::SERIES.'/'.$sessionName.'/'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
    }

    /** The code of the student status that works as LWTC, or a refusal saying where to add one. */
    private function lwtcStatusCode(): string
    {
        return $this->lookups->firstMappedTo('student_status', self::STATUS)
            ?? throw new DomainRefusal(__('There is no student status for “LWTC”. First add one in Master lists → Student statuses.'));
    }

    /** This session's enrolment, else the latest one. */
    private function enrollmentOf(Student $student, ?int $sessionId): ?Enrollment
    {
        $query = Enrollment::query()->where('student_id', $student->id)->lockForUpdate();

        return ($sessionId !== null ? (clone $query)->where('academic_session_id', $sessionId)->first() : null)
            ?? $query->orderByDesc('academic_session_id')->orderByDesc('id')->first();
    }

    private function nameOf(LwtcStudent $row): string
    {
        return $row->student?->fullName() ?? __('a student');
    }

    /** @throws DomainRefusal */
    private function amount(mixed $value, string $field): string
    {
        if (is_string($value)) {
            $value = str_replace([',', '₹', ' '], '', $value);
        }

        if ($value === null || $value === '') {
            throw DomainRefusal::forField($field, __('Enter an amount.'));
        }

        try {
            return PostingService::amount($value);
        } catch (DomainRefusal $refusal) {
            throw DomainRefusal::forField($field, $refusal->getMessage());
        }
    }

    /** @throws DomainRefusal */
    private function date(string $value, string $field): Carbon
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d', trim($value));
        } catch (Throwable) {
            $date = false;
        }

        if (! $date instanceof Carbon || $date->format('Y-m-d') !== trim($value)) {
            throw DomainRefusal::forField($field, __('Enter a real date.'));
        }

        return $date;
    }

    /**
     * 'Y-m-d H:i' (seconds, or the T of a datetime-local box, allowed) - the
     * school's own time, kept as typed.
     *
     * @throws DomainRefusal
     */
    private function dateTime(?string $value): Carbon
    {
        $value = trim((string) $value);
        $at = null;

        foreach (['Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\TH:i'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $value);
            } catch (Throwable) {
                $parsed = false;
            }

            if ($parsed instanceof Carbon && $parsed->format($format) === $value) {
                $at = $parsed;
                break;
            }
        }

        if ($at === null) {
            throw DomainRefusal::forField('received_at', __('Enter the date and time the money was received.'));
        }

        return $at;
    }
}
