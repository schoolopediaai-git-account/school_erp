<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;

/*
| Working out what is owed, and taking it (M08-06, M08-07, M08-08, M08-09).
|
| Every figure here comes from FeeRules, which holds the proposed defaults
| until the accountant signs docs/rules/fees.md. These tests are therefore also
| the record of what those defaults currently do.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->sums = app(FeeCalculationService::class);
    $this->counter = app(FeeCollectionService::class);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Yashvi', 'last_name' => 'Lalwani',
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id,
        'school_class_id' => $this->five->id,
        'status' => 'ACTIVE',
    ]);
});

/** A published price list, billed to the student: 45,496 over four quarters. */
function billedStudent(float $yearly = 45496): FeeAssignment
{
    $structure = test()->fees->saveStructure([
        'code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => test()->plan->id,
    ]);

    $version = test()->fees->draftVersion($structure, '2026-04-01');
    test()->fees->setLines($version, [['head_code' => 'TUI', 'amount' => $yearly]]);
    test()->fees->setScopes($version, [['school_class_id' => test()->five->id]]);
    test()->fees->publish($version);

    $assignment = test()->ledger->assign(test()->student, $version);
    test()->ledger->raiseDemands($assignment, '2026-04-01');

    return $assignment->refresh();
}

/** A flat concession, granted and in force. */
function grantConcession(float $amount, string $reason = 'STAFF_WARD'): FeeConcessionGrant
{
    $concession = FeeConcession::create([
        'school_id' => test()->school->id,
        'code' => 'STAFF',
        'name' => 'Staff ward',
        'amount' => $amount,
        'reason_id' => app(LookupCatalogue::class)->id('concession_reason', $reason),
        'requires_approval' => false,
    ]);

    return FeeConcessionGrant::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => test()->student->id,
        'fee_concession_id' => $concession->id,
        'valid_from' => '2026-04-01',
        'status' => FeeConcessionGrant::ACTIVE,
    ]);
}

// ------------------------------------------------------------------ money

it('writes rupees the way an Indian reader expects', function () {
    expect(Money::rupees(1234567.5))->toBe('₹12,34,567.50');
    expect(Money::rupees(11374))->toBe('₹11,374.00');
    expect(Money::round(2843.50))->toBe(2844.0);
    expect(Money::split(10000, 3))->toBe([1 => 3333.34, 2 => 3333.33, 3 => 3333.33]);
});

// ----------------------------------------------------------- concessions

it('spreads a flat concession across the instalments rather than the first one', function () {
    billedStudent();
    grantConcession(10000);

    $posted = $this->sums->refresh($this->student, '2026-04-01');

    expect($posted['concession'])->toBe(10000.0);
    expect($this->ledger->balanceOf($this->student))->toBe(35496.0);

    // 10,000 over four quarters: 2,500 each, the odd paisa on the first.
    $quote = $this->sums->quote($this->student, '2026-04-01');
    expect($quote['lines'][0]['concession'])->toBe(2500.0);
    expect($quote['lines'][3]['concession'])->toBe(2500.0);
});

it('never lets a concession take a line below zero', function () {
    billedStudent(4000);            // 1,000 a quarter
    grantConcession(40000);         // far more than the fee

    $this->sums->refresh($this->student, '2026-04-01');

    expect($this->ledger->balanceOf($this->student))->toBe(0.0);
    expect($this->sums->quote($this->student, '2026-04-01')['total'])->toBe(0.0);
});

it('posts a concession once, however often it is refreshed', function () {
    billedStudent();
    grantConcession(10000);

    $this->sums->refresh($this->student, '2026-04-01');
    $second = $this->sums->refresh($this->student, '2026-04-01');

    expect($second['concession'])->toBe(0.0);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CONCESSION)->count())->toBe(4);
});

it('ignores a concession that has not been approved yet', function () {
    billedStudent();
    grantConcession(10000)->update(['status' => FeeConcessionGrant::PENDING]);

    $this->sums->refresh($this->student, '2026-04-01');

    expect($this->ledger->balanceOf($this->student))->toBe(45496.0);
});

// ----------------------------------------------------------------- fines

it('charges nothing while the grace period is running', function () {
    billedStudent();

    // Due 20 April, seven days' grace.
    expect($this->sums->quote($this->student, '2026-04-25')['lines'][0]['fine'])->toBe(0.0);
    expect($this->sums->quote($this->student, '2026-04-27')['lines'][0]['fine'])->toBe(0.0);
});

it('charges the daily fine once the grace is past, capped at a tenth', function () {
    billedStudent();

    // 7 May is 10 days past a 20 April due date plus 7 days' grace.
    expect($this->sums->quote($this->student, '2026-05-07')['lines'][0]['fine'])->toBe(500.0);

    // 11,374 x 10% = 1,137. At 50 a day that cap binds after 23 days.
    expect($this->sums->quote($this->student, '2026-08-01')['lines'][0]['fine'])->toBe(1137.0);
});

it('posts the fine, and does not post it twice', function () {
    billedStudent();

    $first = $this->sums->refresh($this->student, '2026-05-07');
    $again = $this->sums->refresh($this->student, '2026-05-07');

    expect($first['fine'])->toBe(500.0);
    expect($again['fine'])->toBe(0.0);
    expect($this->ledger->balanceOf($this->student))->toBe(45996.0);
});

it('tops the fine up as more days pass, rather than starting it again', function () {
    billedStudent();

    $this->sums->refresh($this->student, '2026-05-07');            // 10 days past grace → 500
    $later = $this->sums->refresh($this->student, '2026-05-17');   // 20 days past grace → 1,000

    // The second run posts the gap, not the whole figure again.
    expect($later['fine'])->toBe(500.0);

    $q1 = FeeDemand::where('student_id', $this->student->id)->orderBy('due_date')->first();

    expect($this->sums->postedFine($q1))->toBe(1000.0);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::FINE)->where('fee_demand_id', $q1->id)->count())->toBe(2);
});

it('works the fine out on the unpaid fee, never on the fine itself', function () {
    expect(FeeRules::FINE_ON_FINE)->toBeFalse();

    billedStudent();
    $this->sums->refresh($this->student, '2026-05-07');

    // 11,374 + 500 fine. Pay it all off; nothing further accrues on the fine.
    $this->counter->collect($this->student, 11874, ['on' => '2026-05-07']);

    expect($this->sums->quote($this->student, '2026-06-07')['lines'][0]['due_date']->toDateString())
        ->toBe('2026-07-20');
});

// ------------------------------------------------------------ allocation

it('clears the oldest instalment first, and the fee before the fine', function () {
    billedStudent();
    $this->sums->refresh($this->student, '2026-05-07');   // Q1 fine 500

    // A part payment goes to the fee; the late fee is not touched (owner, 2026-11-17).
    $plan = $this->sums->allocate($this->student, 5000, '2026-05-07');

    expect($plan['allocations'])->toHaveCount(1);
    expect($plan['allocations'][0]['fine'])->toBe(0.0);
    expect($plan['allocations'][0]['principal'])->toBe(5000.0);
    expect($plan['unallocated'])->toBe(0.0);

    // The whole of it: the fee, then the fine.
    $full = $this->sums->allocate($this->student, 11874, '2026-05-07');

    expect($full['allocations'][0]['principal'])->toBe(11374.0)
        ->and($full['allocations'][0]['fine'])->toBe(500.0);
});

it('never part pays a late fee: short of a whole line, the rest goes to the next line\'s fee', function () {
    billedStudent();
    $this->sums->refresh($this->student, '2026-05-07');   // Q1: 11,374 + 500 fine

    $plan = $this->sums->allocate($this->student, 11500, '2026-05-07');

    expect($plan['allocations'][0]['principal'])->toBe(11374.0)
        ->and($plan['allocations'][0]['fine'])->toBe(0.0)
        ->and($plan['allocations'][1]['amount'])->toBe(126.0)
        ->and($plan['allocations'][1]['fine'])->toBe(0.0);
});

it('keeps the late fee owed after a part payment, until it is paid or waived', function () {
    billedStudent();

    $this->counter->collect($this->student, 5000, ['on' => '2026-05-07']);

    $line = fn (string $on) => collect($this->sums->quote($this->student, $on)['lines'])->first();

    // ₹5,000 all fee: ₹6,374 of fee and the ₹500 fine still owed.
    expect($line('2026-05-07')['fine_paid'])->toBe(0.0)
        ->and($line('2026-05-07')['fine_owing'])->toBe(500.0)
        ->and($line('2026-05-07')['balance'])->toBe(6874.0);

    // The rest, fine and all: the fine is now paid.
    $receipt = $this->counter->collect($this->student, 6874, ['on' => '2026-05-07']);

    expect((float) $receipt->fine_amount)->toBe(500.0)
        ->and($this->sums->finePaidSoFar(\App\Models\FeeDemand::query()->where('student_id', $this->student->id)->orderBy('due_date')->first()))->toBe(500.0);
});

it('spills over into the next instalment when the first is cleared', function () {
    billedStudent();

    $plan = $this->sums->allocate($this->student, 15000, '2026-04-21');

    expect($plan['allocations'])->toHaveCount(2);
    expect($plan['allocations'][0]['amount'])->toBe(11374.0);
    expect($plan['allocations'][1]['amount'])->toBe(3626.0);
});

// ------------------------------------------------------------ collection

it('takes a payment, numbers the receipt and posts the money', function () {
    billedStudent();

    $receipt = $this->counter->collect($this->student, 11374, [
        'mode_code' => 'CASH', 'on' => '2026-04-20', 'remark' => 'Q1',
    ]);

    expect($receipt->receipt_no)->toBe('2026-27/00001');
    expect((float) $receipt->total_amount)->toBe(11374.0);
    expect($receipt->lines)->toHaveCount(1);
    expect($receipt->lines->first()->head_name)->toBe('Tuition');
    expect((float) $receipt->lines->first()->principal_amount)->toBe(11374.0);

    expect($this->ledger->balanceOf($this->student))->toBe(34122.0);
});

it('numbers receipts in one series that restarts each session', function () {
    billedStudent();

    $first = $this->counter->collect($this->student, 1000, ['on' => '2026-04-20']);
    $second = $this->counter->collect($this->student, 1000, ['on' => '2026-04-20']);

    expect([$first->receipt_no, $second->receipt_no])->toBe(['2026-27/00001', '2026-27/00002']);
});

it('freezes what the receipt says, so a rename does not rewrite it', function () {
    billedStudent();

    $receipt = $this->counter->collect($this->student, 11374, ['on' => '2026-04-20']);

    $this->tuition->update(['name' => 'Academic fee']);

    expect($receipt->refresh()->lines->first()->head_name)->toBe('Tuition');
});

it('holds an over-payment as an advance instead of refusing it', function () {
    expect(FeeRules::HOLD_ADVANCE)->toBeTrue();

    billedStudent();

    $receipt = $this->counter->collect($this->student, 46000, ['on' => '2026-04-20']);

    expect((float) $receipt->advance_amount)->toBe(504.0);
    expect($this->sums->advanceHeld($this->student))->toBe(504.0);
    expect($this->sums->quote($this->student, '2026-04-20')['total'])->toBe(0.0);
});

it('records the fine separately on the receipt, for the day-book', function () {
    billedStudent();

    $receipt = $this->counter->collect($this->student, 11874, ['on' => '2026-05-07']);

    expect((float) $receipt->fine_amount)->toBe(500.0);
    expect($receipt->principalAmount())->toBe(11374.0);
});

it('refuses an amount of nothing and a mode it does not take', function () {
    billedStudent();

    expect(fn () => $this->counter->collect($this->student, 0))->toThrow(DomainRefusal::class);
    expect(fn () => $this->counter->collect($this->student, 500, ['mode_code' => 'BITCOIN']))
        ->toThrow(DomainRefusal::class);
});

it('writes the collection into the activity log', function () {
    billedStudent();

    $this->counter->collect($this->student, 11374, ['on' => '2026-04-20']);

    $row = ActivityLog::where('action', 'fee.collected')->latest('id')->first();

    expect($row)->not->toBeNull();
    expect($row->summary)->toContain('₹11,374.00');
    expect($row->summary)->toContain('Yashvi Lalwani');
    expect($row->summary)->toContain('2026-27/00001');
});

// ---------------------------------------------------------- cancellation

it('cancels a receipt by reversing it, and keeps the number', function () {
    billedStudent();

    $receipt = $this->counter->collect($this->student, 11374, ['on' => '2026-04-20']);
    $this->counter->cancel($receipt, 'Cheque bounced');

    expect($receipt->refresh()->status)->toBe(FeeReceipt::CANCELLED);
    expect($receipt->receipt_no)->toBe('2026-27/00001');
    expect($this->ledger->balanceOf($this->student))->toBe(45496.0);

    // The payment is still there, with its reversal beside it.
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::PAYMENT)->count())->toBe(1);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::REVERSAL)->count())->toBe(1);

    // And the next receipt takes the next number, not the cancelled one.
    expect($this->counter->collect($this->student, 500, ['on' => '2026-04-21'])->receipt_no)
        ->toBe('2026-27/00002');
});

it('needs a reason to cancel, and will not delete a receipt at all', function () {
    billedStudent();
    $receipt = $this->counter->collect($this->student, 1000, ['on' => '2026-04-20']);

    expect(fn () => $this->counter->cancel($receipt, ' '))->toThrow(DomainRefusal::class);
    expect(fn () => $receipt->delete())->toThrow(LedgerIsAppendOnly::class);
});

// -------------------------------------------------------------- day book

it('adds the day up by payment mode', function () {
    billedStudent();

    $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-20']);
    $this->counter->collect($this->student, 6374, ['mode_code' => 'UPI', 'on' => '2026-04-20']);

    $book = $this->counter->dayBook('2026-04-20');

    expect($book['total'])->toBe(11374.0);
    expect($book['by_mode']['Cash']['total'])->toBe(5000.0);
    expect($book['by_mode']['UPI']['total'])->toBe(6374.0);
    expect($book['receipts'])->toHaveCount(2);
});
