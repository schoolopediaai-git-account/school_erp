<?php

use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeeRefundPoster;
use App\Livewire\Fees\StudentLedger;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\FeeRefund;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeRefundService;
use App\Services\FeeStructureService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Refunding paid instalments from the student's fee record (owner, 2026-11-19).
|
| Only the fee paid goes back, never the late fee; the school may keep a
| percentage or an amount. One Payment voucher: Dr Fees refund (Indirect
| Expenses), Cr the bank / cash it went out of, Cr Fee refund deduction
| (Indirect Incomes). The instalment is closed - not owed again - and its
| receipts cannot be cancelled while the refund stands.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    // Before the first instalment falls due: no late fee anywhere.
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);
    $this->counter = app(FeeCollectionService::class);
    $this->refunds = app(FeeRefundService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Yashvi', 'last_name' => 'Lalwani', 'category_code' => 'GEN']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
    ]);
    $this->feeLedger->raiseDemands($this->feeLedger->assign($this->student, $version), '2026-04-01');

    $this->q1 = FeeDemand::query()->where('student_id', $this->student->id)->orderBy('due_date')->firstOrFail();
    $this->sbi = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Fees A/c', 'kind' => 'bank', 'account_no' => '30123456789', 'is_active' => true]);

    // The first quarter, 10,000, paid into the school's bank account.
    $this->receipt = $this->counter->collect($this->student, 10000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);

    $this->refundData = fn (array $over = []) => array_merge([
        'refunded_on' => '2026-04-10', 'mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id,
        'reason' => 'Left the school', 'deduction_type' => FeeRefund::DEDUCT_NONE, 'deduction_value' => 0,
    ], $over);
});

it('offers a fully paid instalment for refund, starting with the receipt\'s mode and bank account', function () {
    $rows = $this->refunds->refundable($this->student);

    expect($rows[$this->q1->id]['can'])->toBeTrue()
        ->and($rows[$this->q1->id]['paid'])->toEqual(10000.0)
        ->and($rows[$this->q1->id]['mode_code'])->toBe('UPI')
        ->and($rows[$this->q1->id]['deposit_ledger_id'])->toBe($this->sbi->id);
});

it('refunds with a percentage kept, posting Dr Fees refund, Cr bank and Cr Fee refund deduction', function () {
    $refund = $this->refunds->refund($this->student, [$this->q1->id], ($this->refundData)([
        'deduction_type' => FeeRefund::DEDUCT_PERCENT, 'deduction_value' => 10,
    ]), $this->admin->id);

    expect($refund->refund_no)->toBe('REFUND/2026-27/0001')
        ->and($refund->gross_amount)->toBe('10000.00')
        ->and($refund->deduction_amount)->toBe('1000.00')
        ->and($refund->net_amount)->toBe('9000.00')
        ->and($refund->voucher_id)->not->toBeNull();

    $voucher = $this->posting->bySourceKeyInAnyCompany(FeeRefundPoster::refundKey($refund->id));
    expect($voucher->type)->toBe(Voucher::PAYMENT);

    $refundLedger = $this->chart->ledger('fee_refund');
    $deductionLedger = $this->chart->ledger('fee_refund_deduction');
    expect($refundLedger->group->system_key)->toBe('tally_indirect_expenses')
        ->and($deductionLedger->group->system_key)->toBe('other_income');

    $lines = $voucher->lines;
    expect((float) $lines->where('ledger_id', $refundLedger->id)->sum('debit_amount'))->toEqual(10000.0)
        ->and((float) $lines->where('ledger_id', $this->sbi->id)->sum('credit_amount'))->toEqual(9000.0)
        ->and((float) $lines->where('ledger_id', $deductionLedger->id)->sum('credit_amount'))->toEqual(1000.0);

    // In and out of the same account: 10,000 in, 9,000 back.
    expect($this->balances->balance($this->sbi->id))->toBe('1000.00');
});

it('keeps a typed amount, and closes the instalment - not owed again, not refundable twice', function () {
    $this->refunds->refund($this->student, [$this->q1->id], ($this->refundData)([
        'deduction_type' => FeeRefund::DEDUCT_AMOUNT, 'deduction_value' => 500,
    ]), $this->admin->id);

    $line = collect(app(FeeCalculationService::class)->sheet($this->student)['lines'])->firstWhere('demand.id', $this->q1->id);
    expect($line['balance'])->toEqual(0.0);

    $rows = $this->refunds->refundable($this->student);
    expect($rows[$this->q1->id]['refunded'])->toBeTrue()->and($rows[$this->q1->id]['can'])->toBeFalse();

    expect(fn () => $this->refunds->refund($this->student, [$this->q1->id], ($this->refundData)(), $this->admin->id))
        ->toThrow(DomainRefusal::class, 'already refunded');
});

it('refuses an instalment still owing, and a deduction that leaves nothing to give back', function () {
    $q2 = FeeDemand::query()->where('student_id', $this->student->id)->orderBy('due_date')->skip(1)->firstOrFail();

    expect(fn () => $this->refunds->refund($this->student, [$q2->id], ($this->refundData)(), $this->admin->id))
        ->toThrow(DomainRefusal::class);

    expect(fn () => $this->refunds->refund($this->student, [$this->q1->id], ($this->refundData)([
        'deduction_type' => FeeRefund::DEDUCT_PERCENT, 'deduction_value' => 100,
    ]), $this->admin->id))->toThrow(DomainRefusal::class, 'Nothing would be given back');

    expect(FeeRefund::query()->count())->toBe(0);
});

it('stops the receipt being cancelled while the refund stands, and cancelling the refund reverses its voucher', function () {
    $refund = $this->refunds->refund($this->student, [$this->q1->id], ($this->refundData)(), $this->admin->id);

    expect(fn () => $this->counter->cancel($this->receipt, 'Wrong student'))
        ->toThrow(DomainRefusal::class, 'Cancel the refund first');

    $this->refunds->cancel($refund, 'Made by mistake', $this->admin->id);

    expect($refund->fresh()->isCancelled())->toBeTrue()
        ->and(Voucher::query()->withoutGlobalScope('company')->find($refund->voucher_id)->status)->toBe(Voucher::CANCELLED)
        ->and($this->balances->balance($this->sbi->id))->toBe('10000.00')
        ->and($this->refunds->refundable($this->student)[$this->q1->id]['can'])->toBeTrue();
});

it('refunds from the fee record: tick, open the drawer, confirm', function () {
    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->set('refundPick', [(string) $this->q1->id])
        ->call('openRefund')
        ->assertSet('refunding', true)
        ->assertSet('refundMode', 'UPI')
        ->assertSet('refundBank', (string) $this->sbi->id)
        ->set('deductType', FeeRefund::DEDUCT_PERCENT)
        ->set('deductValue', '20')
        ->assertSee('8,000.00')
        ->set('refundReason', 'Left the school')
        ->call('askRefund')
        ->assertSet('refundConfirming', true)
        ->call('confirmRefund')
        ->assertHasNoErrors()
        ->assertSet('refunding', false)
        ->assertSee('REFUND/2026-27/0001')
        ->assertSee('Refunded');

    expect(FeeRefund::query()->sole()->net_amount)->toBe('8000.00');
});

it('hides the refund tick boxes from a role without Refund instalments', function () {
    $this->actingAs($this->userWithRole('accountant'));

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->assertDontSee('Refund instalments')
        ->call('openRefund')
        ->assertForbidden();
});
