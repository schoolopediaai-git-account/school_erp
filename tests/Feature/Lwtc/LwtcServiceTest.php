<?php

use App\Events\LwtcPaymentRecorded;
use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Listeners\Accounts\LwtcPoster;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\LwtcReceipt;
use App\Models\LwtcStudent;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\Accounts\FinancialYearService;
use App\Services\AttendanceService;
use App\Services\FeeAssignmentService;
use App\Services\IdCardService;
use App\Services\LwtcService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpAccounts;

/*
| LWTC - students who left without a TC (owner, 2026-10-24). Marking takes
| them off every list that reads ACTIVE; the due is typed; money received is
| an LWTC receipt and an RV (Dr cash/bank, Cr LWTC fees recovered); a cancel
| reverses it; "Make active again" puts back what they had.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-24 11:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->service = app(LwtcService::class);
    $this->lookups = app(LookupCatalogue::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $this->enrol = function (string $first, array $extra = []): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Rao'] + $extra);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->six->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->asha = ($this->enrol)('Asha');
    $this->bina = ($this->enrol)('Bina');
    $this->chetan = ($this->enrol)('Chetan');

    $this->rowOf = fn (Student $s): LwtcStudent => LwtcStudent::query()->where('student_id', $s->id)->firstOrFail();
    $this->enrollmentOf = fn (Student $s): Enrollment => Enrollment::query()->where('student_id', $s->id)->firstOrFail();

    $this->markWithDue = function (Student $s, string $due): LwtcStudent {
        $this->service->mark([$s->id], '2026-10-20', null, $this->admin->id);
        $row = ($this->rowOf)($s);
        $this->service->setDue($row, $due, $this->admin->id);

        return $row->refresh();
    };

    $this->cash = fn (string $amount, string $at = '2026-10-24 10:30') => ['amount' => $amount, 'received_at' => $at, 'mode_code' => 'CASH'];
});

it('has the LWTC student status, working as LWTC', function () {
    expect($this->lookups->firstMappedTo('student_status', 'LWTC'))->toBe('LWTC')
        ->and($this->lookups->labelFor('student_status', 'LWTC'))->toBe('LWTC');
});

it('marks one student: status LWTC, enrolment off the roll, the status before kept', function () {
    $activeId = $this->asha->status_id;

    expect($this->service->mark([$this->asha->id], '2026-10-20', 'Not seen since August', $this->admin->id))->toBe(1);

    $row = ($this->rowOf)($this->asha);
    $this->asha->refresh();

    expect($this->asha->status)->toBe('LWTC')
        ->and($this->lookups->code($this->asha->status_id))->toBe('LWTC')
        ->and(($this->enrollmentOf)($this->asha)->status)->toBe('LWTC')
        ->and($row->previous_status_id)->toBe($activeId)
        ->and($row->previous_enrollment_status)->toBe('ACTIVE')
        ->and($row->marked_on->toDateString())->toBe('2026-10-20')
        ->and($row->marked_by)->toBe($this->admin->id)
        ->and($row->note)->toBe('Not seen since August')
        ->and($row->due_amount)->toBe('0.00')
        ->and($row->isOpen())->toBeTrue()
        ->and($row->balance())->toBe('0.00');

    expect(ActivityLog::query()->where('action', 'student.lwtc')->count())->toBe(1);
});

it('marks many at once and skips the ones already on the list and the ones with a TC', function () {
    $this->service->mark([$this->asha->id], '2026-10-20', null, $this->admin->id);

    $transferred = $this->lookups->firstMappedTo('student_status', 'TRANSFERRED');
    $this->chetan->update(['status_code' => $transferred]);

    expect($this->service->mark([$this->asha->id, $this->bina->id, $this->chetan->id, $this->bina->id], '2026-10-21', null, $this->admin->id))->toBe(1);

    expect(LwtcStudent::query()->count())->toBe(2)
        ->and($this->bina->refresh()->status)->toBe('LWTC')
        ->and($this->chetan->refresh()->status)->toBe('TRANSFERRED')
        // Asha's row was not touched by the second run.
        ->and(($this->rowOf)($this->asha)->marked_on->toDateString())->toBe('2026-10-20');
});

it('refuses an empty tick list and a date that is not a date', function () {
    expect(fn () => $this->service->mark([], '2026-10-20', null, $this->admin->id))->toThrow(DomainRefusal::class);
    expect(fn () => $this->service->mark([$this->asha->id], '20/10/2026', null, $this->admin->id))->toThrow(DomainRefusal::class);
    expect(LwtcStudent::query()->count())->toBe(0);
});

it('takes an LWTC student off the roll, the ID cards and the fee roster', function () {
    $attendance = app(AttendanceService::class);
    expect($attendance->rollSize())->toBe(3);

    $this->service->mark([$this->asha->id, $this->bina->id], '2026-10-20', null, $this->admin->id);

    expect($attendance->rollSize())->toBe(1);

    $cards = app(IdCardService::class)->rosterOfClass($this->six->id);
    $onCards = $cards['ready']->merge($cards['missing'])->pluck('id')->all();
    expect($onCards)->toBe([$this->chetan->id]);

    $roster = app(FeeAssignmentService::class)->roster($this->session, $this->six->id);
    expect($roster->pluck('student_id')->map(fn ($id) => (int) $id)->all())->not->toContain($this->asha->id)
        ->and(Student::query()->where('status', 'ACTIVE')->pluck('id')->all())->toBe([$this->chetan->id]);
});

it('makes a student active again with the status they had, and keeps the due and the money', function () {
    $inactive = $this->lookups->firstMappedTo('student_status', 'INACTIVE');
    $this->asha->update(['status_code' => $inactive]);

    $row = ($this->markWithDue)($this->asha, '5000');
    $this->service->receive($row, ($this->cash)('1000'), $this->admin->id);

    $this->service->reactivate($row, $this->admin->id);

    $row->refresh();
    expect($this->asha->refresh()->status)->toBe('INACTIVE')
        ->and(($this->enrollmentOf)($this->asha)->status)->toBe('ACTIVE')
        ->and($row->isOpen())->toBeFalse()
        ->and($row->reactivated_by)->toBe($this->admin->id)
        ->and($row->due_amount)->toBe('5000.00')
        ->and($row->received())->toBe('1000.00')
        ->and(ActivityLog::query()->where('action', 'student.lwtc.reactivated')->count())->toBe(1);

    expect(fn () => $this->service->reactivate($row, $this->admin->id))->toThrow(DomainRefusal::class);
});

it('reopens the same row when a student made active again is marked again', function () {
    $row = ($this->markWithDue)($this->asha, '3000');
    $this->service->reactivate($row, $this->admin->id);

    expect($this->asha->refresh()->status)->toBe('ACTIVE');

    expect($this->service->mark([$this->asha->id], '2026-10-23', 'Gone again', $this->admin->id))->toBe(1);

    $again = ($this->rowOf)($this->asha);
    expect($again->id)->toBe($row->id)
        ->and($again->isOpen())->toBeTrue()
        ->and($again->reactivated_by)->toBeNull()
        ->and($again->marked_on->toDateString())->toBe('2026-10-23')
        ->and($again->due_amount)->toBe('3000.00')
        ->and($this->asha->refresh()->status)->toBe('LWTC')
        ->and(LwtcStudent::query()->count())->toBe(1);
});

it('takes a due typed by hand, never below nothing or below what was received', function () {
    $row = ($this->markWithDue)($this->asha, '4,500');
    expect($row->due_amount)->toBe('4500.00');

    expect(fn () => $this->service->setDue($row, '-1', $this->admin->id))->toThrow(DomainRefusal::class);
    expect(fn () => $this->service->setDue($row, 'abc', $this->admin->id))->toThrow(DomainRefusal::class);

    $this->service->receive($row, ($this->cash)('2000'), $this->admin->id);

    try {
        $this->service->setDue($row, '1999.99', $this->admin->id);
        $this->fail('A due below what was received was taken.');
    } catch (DomainRefusal $refusal) {
        expect($refusal->field)->toBe('due_amount');
    }

    $this->service->setDue($row, 2000, $this->admin->id);
    expect($row->refresh()->due_amount)->toBe('2000.00')
        ->and($row->balance())->toBe('0.00')
        ->and(ActivityLog::query()->where('action', 'lwtc.due')->count())->toBe(2);

    // Typing the due posts nothing (cash basis): only the one receipt is in the books.
    expect(Voucher::query()->where('source_type', 'lwtc_receipt')->count())->toBe(1);
});

it('receives part payments, keeps who and when, and refuses more than the balance', function () {
    $row = ($this->markWithDue)($this->asha, '5000');

    $first = $this->service->receive($row, ($this->cash)('1500', '2026-10-22 09:15') + ['note' => 'Father came'], $this->admin->id);
    $second = $this->service->receive($row, ['amount' => '2000.50', 'received_at' => '2026-10-24 10:05', 'mode_code' => 'UPI', 'reference' => 'UTR 4455'], $this->admin->id);

    expect($first->receipt_no)->toBe('LWTC/2026-27/0001')
        ->and($second->receipt_no)->toBe('LWTC/2026-27/0002')
        ->and($first->received_at->format('Y-m-d H:i'))->toBe('2026-10-22 09:15')
        ->and($first->received_by)->toBe($this->admin->id)
        ->and($first->note)->toBe('Father came')
        ->and($second->reference)->toBe('UTR 4455')
        ->and($row->refresh()->received())->toBe('3500.50')
        ->and($row->balance())->toBe('1499.50');

    foreach (['1499.51', '0', '-5'] as $amount) {
        try {
            $this->service->receive($row, ($this->cash)($amount), $this->admin->id);
            $this->fail("{$amount} was taken.");
        } catch (DomainRefusal $refusal) {
            expect($refusal->field)->toBe('amount');
        }
    }

    expect(fn () => $this->service->receive($row, ['amount' => '10', 'received_at' => 'yesterday', 'mode_code' => 'CASH'], $this->admin->id))->toThrow(DomainRefusal::class);
    expect(fn () => $this->service->receive($row, ['amount' => '10', 'received_at' => '2026-10-24 10:00', 'mode_code' => 'BITCOIN'], $this->admin->id))->toThrow(DomainRefusal::class);

    // A refused receive took no number: the next one is 0003.
    expect($this->service->receive($row, ($this->cash)('1499.50'), $this->admin->id)->receipt_no)->toBe('LWTC/2026-27/0003')
        ->and($row->refresh()->balance())->toBe('0.00');

    expect(ActivityLog::query()->where('action', 'lwtc.received')->count())->toBe(3);

    // The list reads the sum once for a page.
    $listed = LwtcStudent::query()->withReceived()->findOrFail($row->id);
    expect($listed->received())->toBe('5000.00')->and($listed->balance())->toBe('0.00');
});

it('posts each receive as an RV: Dr cash, Cr LWTC fees recovered, keyed to the receipt', function () {
    $row = ($this->markWithDue)($this->asha, '5000');
    $receipt = $this->service->receive($row, ($this->cash)('1500', '2026-10-22 09:15'), $this->admin->id);

    $voucher = $this->posting->bySourceKey(LwtcPoster::receiptKey($receipt->id));

    expect($voucher)->not->toBeNull()
        ->and($receipt->voucher_id)->toBe($voucher->id)
        ->and($voucher->source_key)->toBe("lwtc_receipt:{$receipt->id}:paid")
        ->and($voucher->type)->toBe(Voucher::RECEIPT)
        ->and($voucher->voucher_date->toDateString())->toBe('2026-10-22')
        ->and($voucher->total_amount)->toBe('1500.00');

    $recovered = $this->ledger('lwtc_fees_recovered');
    expect($recovered->name)->toBe('LWTC fees recovered')
        ->and($recovered->account_group_id)->toBe($this->chart->group('fee_income')->id)
        ->and((float) $voucher->lines->where('ledger_id', $this->ledger('cash')->id)->sum('debit_amount'))->toEqual(1500.0)
        ->and((float) $voucher->lines->where('ledger_id', $recovered->id)->sum('credit_amount'))->toEqual(1500.0)
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('1500.00');

    // Posting the same receipt again writes nothing.
    $again = app(LwtcPoster::class)->receipt(LwtcPaymentRecorded::fromReceipt($receipt));
    expect($again->id)->toBe($voucher->id)
        ->and(Voucher::query()->where('source_key', LwtcPoster::receiptKey($receipt->id))->count())->toBe(1);
});

it('sends a UPI receive to the bank account picked, else to the payment mode ledger', function () {
    $fees = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Fees A/c', 'kind' => 'bank', 'account_no' => '30123456789', 'is_active' => true]);

    expect($this->service->bankAccounts())->toHaveKey($fees->id)
        ->and($this->service->paymentModes())->toHaveKeys(['CASH', 'UPI']);

    $row = ($this->markWithDue)($this->asha, '5000');
    $picked = $this->service->receive($row, ['amount' => '1000', 'received_at' => '2026-10-24 10:00', 'mode_code' => 'UPI', 'deposit_ledger_id' => $fees->id], $this->admin->id);
    $this->service->receive($row, ['amount' => '500', 'received_at' => '2026-10-24 10:10', 'mode_code' => 'UPI'], $this->admin->id);

    expect($picked->deposit_ledger_id)->toBe($fees->id)
        ->and($this->balances->balance($fees->id))->toBe('1000.00')
        ->and($this->balances->balance($this->chart->ledgerForPaymentMode('UPI')->id))->toBe('500.00');

    // Cash never goes to a bank account, and a ledger that is not a bank account is refused.
    $cash = $this->service->receive($row, ['amount' => '100', 'received_at' => '2026-10-24 10:20', 'mode_code' => 'CASH', 'deposit_ledger_id' => $fees->id], $this->admin->id);
    expect($cash->deposit_ledger_id)->toBeNull();
    expect(fn () => $this->service->receive($row, ['amount' => '100', 'received_at' => '2026-10-24 10:20', 'mode_code' => 'UPI', 'deposit_ledger_id' => $this->ledger('cash')->id], $this->admin->id))
        ->toThrow(DomainRefusal::class);
});

it('puts the LWTC ledger in place on first use for a chart laid down before it', function () {
    // scope-exempt: the test takes the ledger away as an older chart would not have it.
    DB::table('ledgers')->where('school_id', $this->school->id)->where('system_key', 'lwtc_fees_recovered')->delete();
    $this->chart->forget();

    $row = ($this->markWithDue)($this->asha, '800');
    $receipt = $this->service->receive($row, ($this->cash)('800'), $this->admin->id);

    expect($receipt->voucher_id)->not->toBeNull()
        ->and($this->ledger('lwtc_fees_recovered')->account_group_id)->toBe($this->chart->group('fee_income')->id);
});

it('cancels a wrong receive with a reason: reversal in Accounts, who and when kept, balance back', function () {
    $row = ($this->markWithDue)($this->asha, '5000');
    $receipt = $this->service->receive($row, ($this->cash)('1500'), $this->admin->id);

    expect(fn () => $this->service->cancel($receipt, '  ', $this->admin->id))->toThrow(DomainRefusal::class);

    $this->service->cancel($receipt, 'Typed against the wrong student', $this->admin->id);

    $receipt->refresh();
    $voucher = Voucher::query()->findOrFail($receipt->voucher_id);

    expect($receipt->isCancelled())->toBeTrue()
        ->and($receipt->cancelled_by)->toBe($this->admin->id)
        ->and($receipt->cancelled_at)->not->toBeNull()
        ->and($receipt->cancel_reason)->toBe('Typed against the wrong student')
        ->and($receipt->receipt_no)->toBe('LWTC/2026-27/0001')
        ->and($voucher->isCancelled())->toBeTrue()
        ->and($voucher->reversal()->exists())->toBeTrue()
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00')
        ->and($this->balances->balance($this->ledger('lwtc_fees_recovered')->id))->toBe('0.00')
        ->and($row->refresh()->received())->toBe('0.00')
        ->and($row->balance())->toBe('5000.00')
        ->and(ActivityLog::query()->where('action', 'lwtc.receipt.cancelled')->count())->toBe(1);

    expect(fn () => $this->service->cancel($receipt, 'Again', $this->admin->id))->toThrow(DomainRefusal::class);

    // The next receipt still takes the next number: a cancelled one keeps its own.
    expect($this->service->receive($row, ($this->cash)('100'), $this->admin->id)->receipt_no)->toBe('LWTC/2026-27/0002');
});

it('keeps a receipt append-only', function () {
    $row = ($this->markWithDue)($this->asha, '5000');
    $receipt = $this->service->receive($row, ($this->cash)('1500'), $this->admin->id);

    expect(fn () => $receipt->update(['amount' => '1400']))->toThrow(LedgerIsAppendOnly::class);
    expect(fn () => $receipt->delete())->toThrow(LedgerIsAppendOnly::class);
    expect(LwtcReceipt::query()->findOrFail($receipt->id)->amount)->toBe('1500.00');
});

it('refuses a receive dated in a locked month, and takes no number for it', function () {
    app(FinancialYearService::class)->lockMonth('2026-09-15');
    $row = ($this->markWithDue)($this->asha, '5000');

    try {
        $this->service->receive($row, ($this->cash)('1000', '2026-09-20 10:00'), $this->admin->id);
        $this->fail('A receive in a locked month was taken.');
    } catch (DomainRefusal $refusal) {
        expect($refusal->getMessage())->toContain('locked')
            ->and($refusal->field)->toBe('received_at');
    }

    expect(LwtcReceipt::query()->count())->toBe(0)
        ->and(Voucher::query()->where('source_type', 'lwtc_receipt')->count())->toBe(0)
        ->and($this->service->receive($row, ($this->cash)('1000'), $this->admin->id)->receipt_no)->toBe('LWTC/2026-27/0001');
});

it('keeps each school to its own LWTC students and its own receipt series', function () {
    $row = ($this->markWithDue)($this->asha, '5000');
    $this->service->receive($row, ($this->cash)('1000'), $this->admin->id);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    AcademicSession::create(['school_id' => $other->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
    $theirs = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Dev']);

    // Another school becomes the current one, as AccountsScopingTest does it.
    $session = AcademicSession::query()->withoutGlobalScopes()->where('school_id', $other->id)->firstOrFail(); // scope-exempt: the other school's session, picked by its school
    (function () use ($other, $session) {
        $this->school = $other;
        $this->session = $session;
        $this->sessionResolved = true;
    })->call(app(SchoolContext::class));
    app(LookupCatalogue::class)->forget();
    $this->chart->forget();

    expect(LwtcStudent::query()->count())->toBe(0)
        ->and(LwtcReceipt::query()->count())->toBe(0)
        // A student of the first school cannot be marked from here.
        ->and($this->service->mark([$this->bina->id], '2026-10-24', null, $this->admin->id))->toBe(0)
        ->and($this->bina->refresh()->status)->toBe('ACTIVE');

    $this->chart->install($other->id);
    expect($this->service->mark([$theirs->id], '2026-10-24', null, $this->admin->id))->toBe(1);
    $theirRow = LwtcStudent::query()->firstOrFail();
    $this->service->setDue($theirRow, '700', $this->admin->id);

    expect($this->service->receive($theirRow, ($this->cash)('700'), $this->admin->id)->receipt_no)->toBe('LWTC/2026-27/0001')
        ->and(LwtcStudent::query()->count())->toBe(1);
});
