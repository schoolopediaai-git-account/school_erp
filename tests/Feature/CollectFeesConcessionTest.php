<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\FeeReliefRequest;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionService;
use App\Services\FeeCounterConcessionService;
use App\Services\FeeInstalmentSplitService;
use App\Services\FeeLedgerService;
use App\Services\FeeReliefApprovalService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\RteService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| A concession given at the counter (owner 2026-10-14): from the school's
| list - the Concessions page's grant, with its approval - or typed on the
| spot. On the screen a typed one is inline in "Take the payment", beside
| Waive off, in rupees, and is given with the payment in one go; the service
| also takes a percentage.
|
| The fixture: Class V, quarterly (20 Apr, 20 Jul, 20 Oct, 20 Jan), Tuition
| 40,000 a year (10,000 a quarter) and Transport 8,000 (2,000 a quarter).
| Today is 10 Apr 2026 - nothing is late, so no fine muddies the figures.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();
    $this->schoolId = $this->school->id;

    $this->session = AcademicSession::query()->firstOrFail();
    $this->fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);
    $this->calc = app(FeeCalculationService::class);
    $this->counter = app(FeeCounterConcessionService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->transport = $this->fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);

    $plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $this->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $this->version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($this->version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'TRN', 'amount' => 8000],
    ]);
    $this->fees->setScopes($this->version, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($this->version);

    $this->student = ccEnrol('Aarav');

    $this->accountant = $this->userWithRole('accountant');
    $this->accountant->update(['name' => 'Ravi Accountant']);
    // Taking money and giving a concession are page actions an admin ticks
    // on Settings -> Permissions; the accountant starts at View.
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.collect:add', 'fees.concession:add'], true);
    $this->clerk = $this->userWithRole('clerk');
});

/** A Class V student, enrolled and billed. */
function ccEnrol(string $name, array $attributes = []): Student
{
    $t = test();
    $student = Student::factory()->create(array_merge([
        'school_id' => $t->schoolId, 'first_name' => $name, 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ], $attributes));

    Enrollment::create([
        'school_id' => $t->schoolId, 'academic_session_id' => $t->session->id,
        'student_id' => $student->id, 'school_class_id' => $t->five->id, 'status' => 'ACTIVE',
    ]);

    $t->feeLedger->raiseDemands($t->feeLedger->assign($student, $t->version), '2026-04-01');

    return $student;
}

/** One bill line by head and instalment. */
function ccLine(Student $student, string $head, int $seq): FeeDemand
{
    $t = test();

    return FeeDemand::query()
        ->where('student_id', $student->id)
        ->where('fee_head_id', $head === 'TUI' ? $t->tuition->id : $t->transport->id)
        ->where('instalment_seq', $seq)
        ->where('split_part', 0)
        ->firstOrFail();
}

/** A rule on the school's list. */
function ccRule(string $code, float $amount, bool $needsApproval = false, array $headIds = []): FeeConcession
{
    return app(FeeConcessionService::class)->save([
        'code' => $code, 'name' => ucfirst(strtolower($code)).' discount', 'amount' => $amount,
        'reason_code' => 'SIBLING', 'requires_approval' => $needsApproval, 'head_ids' => $headIds,
    ]);
}

/** Standing counter concession entries of a student. */
function ccGiven(Student $student): float
{
    return round(-1 * (float) FeeLedgerEntry::query()
        ->where('student_id', $student->id)
        ->where('type', FeeLedgerEntry::CONCESSION)
        ->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)
        ->whereDoesntHave('reversedBy')
        ->sum('amount'), 2);
}

function ccScreen(): Testable
{
    return Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-10')
        ->call('collectFor', test()->student->id);
}

// ------------------------------------------------------------ typed: rupees

it('gives a rupee concession on all unpaid fees, oldest first, as counter concession entries', function () {
    $given = $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 3000, 'Hardship', null, null, '2026-04-10');

    expect($given)->toBe(['total' => 3000.0, 'lines' => 1]);

    $entry = FeeLedgerEntry::query()->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)->sole();
    expect((float) $entry->amount)->toBe(-3000.0)
        ->and($entry->type)->toBe(FeeLedgerEntry::CONCESSION)
        ->and($entry->reason)->toBe('Hardship')
        ->and((int) $entry->created_by)->toBe($this->admin->id)
        ->and((int) $entry->fee_demand_id)->toBe(ccLine($this->student, 'TUI', 1)->id);

    expect($this->calc->quote($this->student, '2026-04-10')['total'])->toBe(45000.0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(45000.0);

    // Recorded who, when and why.
    expect(ActivityLog::query()->where('action', 'fee.concession.counter')->sole()->summary)
        ->toContain('₹3,000.00')->toContain('Hardship');
});

it('spreads a rupee concession over several lines when one is not enough', function () {
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 11000, 'Flood relief', null, null, '2026-04-10');

    expect($this->calc->counterConcession(ccLine($this->student, 'TUI', 1)))->toBe(10000.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TRN', 1)))->toBe(1000.0);
});

it('keeps a typed concession to one head when asked', function () {
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 3000, 'Bus not used in April', null, $this->transport->id, '2026-04-10');

    expect($this->calc->counterConcession(ccLine($this->student, 'TUI', 1)))->toBe(0.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TRN', 1)))->toBe(2000.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TRN', 2)))->toBe(1000.0);
});

// ----------------------------------------------------------- typed: percent

it('gives a percentage of what is still owed on just the ticked lines', function () {
    $ids = [ccLine($this->student, 'TUI', 2)->id, ccLine($this->student, 'TRN', 2)->id];

    $given = $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 10, 'Staff relative', $ids, null, '2026-04-10');

    expect($given['total'])->toBe(1200.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TUI', 2)))->toBe(1000.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TRN', 2)))->toBe(200.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TUI', 1)))->toBe(0.0);
});

it('gives a percentage on every unpaid line', function () {
    $given = $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 25, 'Covid year', null, null, '2026-04-10');

    expect($given)->toBe(['total' => 12000.0, 'lines' => 8])
        ->and($this->calc->quote($this->student, '2026-04-10')['total'])->toBe(36000.0);
});

// ------------------------------------------------------------------ limits

it('never takes a line below nothing, and refuses more than is owed', function () {
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 48000.01, 'Too much', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'more than the fees still owed');

    $q1 = ccLine($this->student, 'TUI', 1);
    $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 100, 'Full first quarter', [$q1->id], null, '2026-04-10');
    expect($q1->balance())->toBe(0.0);

    // Nothing left on it to give.
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 50, 'Again', [$q1->id], null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'Nothing is left');

    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 101, 'x', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'up to 100');

    expect($q1->balance())->toBe(0.0);
});

it('never touches what was paid, and never the late fee', function () {
    // Q1 paid in full; it is not on the list any more.
    app(FeeCollectionService::class)->collect($this->student, 12000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $paid = (float) FeeLedgerEntry::query()->where('type', FeeLedgerEntry::PAYMENT)->sum('amount');

    $given = $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 100, 'Scholarship', null, null, '2026-04-10');

    expect($given['total'])->toBe(36000.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TUI', 1)))->toBe(0.0)
        ->and((float) FeeLedgerEntry::query()->where('type', FeeLedgerEntry::PAYMENT)->sum('amount'))->toBe($paid)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(0.0);

    // A late fee is not a fee: on 7 May Q1 of a fresh student is ten days
    // past its grace and carries a fine; half the fee off leaves the fine owed.
    $late = ccEnrol('Meera');
    $this->travelTo(Carbon::parse('2026-05-07 10:00:00'));
    $q1 = ccLine($late, 'TUI', 1);
    $this->counter->give($late, FeeCounterConcessionService::PERCENT, 50, 'Orphan', [$q1->id], null, '2026-05-07');

    $line = collect($this->calc->quote($late, '2026-05-07')['lines'])->first(fn ($l) => $l['demand']->id === $q1->id);
    expect($this->calc->counterConcession($q1))->toBe(5000.0)
        ->and($line['fine'])->toBeGreaterThan(0.0)
        ->and($line['balance'])->toBe(5000.0 + $line['fine']);
});

it('needs a reason, and a figure above nothing', function () {
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 100, '  ', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'Say why');
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 0, 'x', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class);

    expect(ccGiven($this->student))->toBe(0.0);
});

it('above the limit, needs the principal - counted over the session', function () {
    expect(FeeRules::COUNTER_CONCESSION_LIMIT)->toBe(5000.0)
        ->and(FeeRules::counterConcessionLimit())->toBe(5000.0);

    $this->actingAs($this->accountant);

    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 6000, 'Big', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'needs the principal’s permission');

    // Not split to slip under it either.
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 3000, 'First', null, null, '2026-04-10');
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 3000, 'Second', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'You can give up to ₹5,000.00 concession to one student this session. This makes it ₹6,000.00.');
    expect(ccGiven($this->student))->toBe(3000.0);

    // The admin can approve, so may give it.
    $this->actingAs($this->admin);
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 6000, 'Principal agreed', null, null, '2026-04-10');
    expect(ccGiven($this->student))->toBe(9000.0);
});

it('uses the limit the admin or principal set on Fee settings', function () {
    // The accountant cannot change it.
    $this->actingAs($this->accountant);
    expect(fn () => $this->counter->saveLimit(20000))
        ->toThrow(DomainRefusal::class, 'Only the admin or the principal');
    expect(FeeRules::counterConcessionLimit())->toBe(5000.0);

    $this->actingAs($this->admin);
    $this->counter->saveLimit(20000);
    expect(FeeRules::counterConcessionLimit())->toBe(20000.0)
        ->and(ActivityLog::query()->where('action', 'fee.counter_concession_limit')->exists())->toBeTrue();

    // Now the accountant may give up to 20,000 without the principal.
    $this->actingAs($this->accountant);
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 18000, 'Hardship', null, null, '2026-04-10');
    expect(ccGiven($this->student))->toBe(18000.0);
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 3000, 'More', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'You can give up to ₹20,000.00');

    // 0: every typed concession needs the principal.
    $this->actingAs($this->admin);
    $this->counter->saveLimit(0);
    $this->actingAs($this->accountant);
    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 1, 'Tiny', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'needs the principal’s permission');
});

// ------------------------------------------------- the screen: inline

it('takes the concession typed under + Concession, and gives nothing until the yes', function () {
    $q1 = ccLine($this->student, 'TUI', 1);

    $page = ccScreen()
        ->set('selected', [$q1->id])
        ->assertSeeHtml('dusk="show-concession"')
        ->set('concessionAmount', '2500')
        ->set('concessionReason', 'Father lost job')
        ->assertSet('amount', '0')
        ->call('collect')
        ->assertHasNoErrors()
        ->assertSet('collectConfirm', true);

    // Asked is not given.
    expect(ccGiven($this->student))->toBe(0.0);

    $page->call('confirmCollect')
        ->assertHasNoErrors();

    expect(ccGiven($this->student))->toBe(2500.0);
});

it('gives the concession and takes the payment in one go', function () {
    // Every month at once: this is about the concession, not the order
    // (Collect fees in order is switched off here; CollectInOrderTest has it).
    app(FeeCollectionOrderService::class)->save(false);
    ccScreen()
        ->call('selectAll', true)
        ->set('concessionAmount', '2500')
        ->set('concessionReason', 'Father lost job')
        ->set('amount', '45500')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors()
        ->assertSet('concessionAmount', '')
        ->assertSet('concessionReason', '')
        ->assertSee('Father lost job')
        ->assertSee('by '.$this->admin->name);

    $entry = FeeLedgerEntry::query()->where('reference_type', FeeLedgerEntry::REF_COUNTER_CONCESSION)->sole();
    expect((float) $entry->amount)->toBe(-2500.0)
        ->and($entry->reason)->toBe('Father lost job')
        ->and((int) $entry->fee_demand_id)->toBe(ccLine($this->student, 'TUI', 1)->id);

    expect((float) FeeReceipt::query()->sole()->total_amount)->toBe(45500.0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(0.0);

    // The receipt names it.
    $on = $this->counter->onReceipt(FeeReceipt::query()->with('lines')->sole());
    expect($on['parts'])->toBe(['₹2,500.00']);
});

it('gives the concession, then takes the payment - on the ticked months', function () {
    // Ticks months out of order on purpose: this is about the ticks, not the
    // order (Collect fees in order is switched off here; CollectInOrderTest has it).
    app(FeeCollectionOrderService::class)->save(false);
    $q2 = ccLine($this->student, 'TUI', 2);
    $t2 = ccLine($this->student, 'TRN', 2);

    ccScreen()
        ->set('selected', [$q2->id, $t2->id])
        ->set('concessionAmount', '3000')
        ->set('concessionReason', 'Sports quota')
        ->set('amount', '9000')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    // The concession on the ticked months only, oldest first.
    expect($this->calc->counterConcession($q2))->toBe(3000.0)
        ->and($this->calc->counterConcession(ccLine($this->student, 'TUI', 1)))->toBe(0.0)
        ->and(ccGiven($this->student))->toBe(3000.0);

    // No fee is waived here - a waiver is of a late fee only.
    expect(FeeLedgerEntry::query()->where('type', FeeLedgerEntry::WAIVER)->count())->toBe(0);

    // And the payment cleared them.
    expect((float) FeeReceipt::query()->sole()->total_amount)->toBe(9000.0)
        ->and($q2->balance())->toBe(0.0)
        ->and($t2->balance())->toBe(0.0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(36000.0);
});

it('gives a concession with nothing left to pay, and issues no receipt', function () {
    $q1 = ccLine($this->student, 'TUI', 1);
    $t1 = ccLine($this->student, 'TRN', 1);

    ccScreen()
        ->set('selected', [$q1->id, $t1->id])
        ->set('concessionAmount', '12000')
        ->set('concessionReason', 'Scholarship')
        ->assertSet('amount', '0')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors()
        ->assertSet('lastReceiptId', null);

    expect(ccGiven($this->student))->toBe(12000.0)
        ->and(FeeReceipt::query()->count())->toBe(0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(36000.0);
});

it('needs a reason for the concession, and takes nothing without one', function () {
    ccScreen()
        ->call('selectAll', true)
        ->set('concessionAmount', '500')
        ->call('collect')
        ->assertHasErrors(['concessionReason' => 'required'])
        ->assertSet('collectConfirm', false);

    expect(ccGiven($this->student))->toBe(0.0)
        ->and(FeeReceipt::query()->count())->toBe(0);
});

it('refuses a concession above what is owed, plainly, before trying it', function () {
    $q1 = ccLine($this->student, 'TUI', 1);

    $screen = ccScreen()
        ->set('selected', [$q1->id])
        ->set('concessionAmount', '11000')
        ->set('concessionReason', 'Hardship')
        ->assertSet('amount', '0')
        ->call('collect')->call('confirmCollect')
        ->assertHasErrors('concessionAmount');

    expect($screen->errors()->first('concessionAmount'))->toStartWith('The concession and the waiver come to ₹11,000.00, but only ₹10,000.00 is owed on these fees.');

    expect(ccGiven($this->student))->toBe(0.0)
        ->and(FeeLedgerEntry::query()->where('type', FeeLedgerEntry::WAIVER)->count())->toBe(0)
        ->and(FeeReceipt::query()->count())->toBe(0);
});

it('above the limit, sends the accountant’s concession to the principal and takes no payment either', function () {
    // Every month at once: this is about the concession, not the order
    // (Collect fees in order is switched off here; CollectInOrderTest has it).
    app(FeeCollectionOrderService::class)->save(false);
    $this->actingAs($this->accountant);

    ccScreen()
        ->call('selectAll', true)
        ->set('concessionAmount', '6000')
        ->set('concessionReason', 'Hardship')
        ->set('amount', '42000')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    // Sent to the principal (owner, 2026-12-07; FeeReliefApprovalTest has the rest).
    $request = FeeReliefRequest::query()->sole();
    expect((float) $request->concession_amount)->toBe(6000.0);

    // All or nothing: no concession, no receipt, no money.
    expect(ccGiven($this->student))->toBe(0.0)
        ->and(FeeLedgerEntry::query()->where('type', FeeLedgerEntry::WAIVER)->count())->toBe(0)
        ->and(FeeLedgerEntry::query()->where('type', FeeLedgerEntry::PAYMENT)->count())->toBe(0)
        ->and(FeeReceipt::query()->count())->toBe(0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(48000.0);

    // What waits counts toward the limit; refused, it no longer does.
    app(FeeReliefApprovalService::class)->refuse($request, $this->userWithRole('principal'), 'Not this time');

    // Under the limit, the same accountant may.
    ccScreen()
        ->call('selectAll', true)
        ->set('concessionAmount', '4000')
        ->set('concessionReason', 'Hardship')
        ->set('amount', '44000')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    expect(ccGiven($this->student))->toBe(4000.0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(0.0);
});

it('leaves out RTE lines inline too, and a refusal there takes no payment', function () {
    $rte = ccEnrol('Kabir', ['is_rte' => true]);
    $tuition = FeeDemand::query()->where('student_id', $rte->id)->where('fee_head_id', $this->tuition->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    app(RteService::class)->setCoverage($rte, $tuition, $this->session->id);

    $q1Tuition = FeeDemand::query()->where('student_id', $rte->id)->where('fee_head_id', $this->tuition->id)->where('instalment_seq', 1)->value('id');
    $q1Transport = FeeDemand::query()->where('student_id', $rte->id)->where('fee_head_id', $this->transport->id)->where('instalment_seq', 1)->value('id');

    $screen = Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-10')
        ->call('collectFor', $rte->id)
        ->set('selected', [(int) $q1Tuition, (int) $q1Transport]);

    $owed = (float) collect($this->calc->quote($rte->fresh(), '2026-04-10')['lines'])
        ->filter(fn (array $l) => in_array((int) $l['demand']->id, [(int) $q1Tuition, (int) $q1Transport], true))
        ->sum('balance');

    // More than the transport line, the one the concession may touch.
    $screen->set('concessionAmount', '2500')
        ->set('concessionReason', 'Uniform help')
        ->set('amount', (string) max(0, $owed - 2500))
        ->call('collect')->call('confirmCollect')
        ->assertHasErrors('concessionAmount');

    expect(ccGiven($rte))->toBe(0.0)
        ->and(FeeReceipt::query()->count())->toBe(0);

    // Within it, given on transport only.
    $screen->set('concessionAmount', '2000')->call('collect')->call('confirmCollect')->assertHasNoErrors();

    expect(ccGiven($rte))->toBe(2000.0)
        ->and($this->calc->counterConcession(FeeDemand::findOrFail($q1Tuition)))->toBe(0.0);
});

// ------------------------------------------------ the screen: from the list

it('grants a concession from the list at the counter, and it keeps applying like a grant', function () {
    $sibling = ccRule('SIB', 4000);

    $screen = ccScreen()
        ->call('openConcession')
        ->assertSee('Sib discount — ₹4,000.00 a year · every fee')
        ->set('concessionId', (string) $sibling->id)
        ->assertSee('Saves ₹4,000.00 on the unpaid instalments')
        ->call('askConcession')
        ->call('confirmConcession')
        ->assertHasNoErrors()
        ->assertSet('amount', '0')
        ->assertSee('In force');

    $grant = FeeConcessionGrant::query()->sole();
    expect($grant->status)->toBe(FeeConcessionGrant::ACTIVE)
        ->and((int) $grant->fee_concession_id)->toBe($sibling->id)
        ->and((int) $grant->granted_by)->toBe($this->admin->id);

    // A rule's entries, posted by the calculation service - not counter ones.
    expect(ccGiven($this->student))->toBe(0.0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(44000.0);

    // Already held: no longer offered.
    expect($this->counter->options($this->student))->not->toHaveKey($sibling->id);
});

it('records a list concession that needs approval as waiting, and nothing comes off', function () {
    $staff = ccRule('STAFF', 20000, needsApproval: true);

    ccScreen()
        ->call('openConcession')
        ->set('concessionId', (string) $staff->id)
        ->assertSee('Waiting for approval — nothing comes off until it is approved.')
        ->call('askConcession')
        ->assertSee('waits for approval')
        ->call('confirmConcession')
        ->assertHasNoErrors()
        ->assertSet('amount', '0')
        ->assertSee('Waiting for approval')
        ->assertSee('Nothing comes off until it is approved.');

    $grant = FeeConcessionGrant::query()->sole();
    expect($grant->status)->toBe(FeeConcessionGrant::PENDING)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(48000.0);

    // Approved on Concessions, it comes off.
    app(FeeConcessionService::class)->approve($grant);
    expect($this->feeLedger->balanceOf($this->student))->toBe(28000.0);
});

it('is not undone when a rule is later granted, revoked or refreshed', function () {
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 1000, 'Hardship', null, null, '2026-04-10');

    $rule = ccRule('SIB', 4000);
    $grant = app(FeeConcessionService::class)->grant($this->student, $rule);
    app(FeeConcessionService::class)->revoke($grant, 'Sibling left');
    $this->calc->refresh($this->student, '2026-04-10');

    expect(ccGiven($this->student))->toBe(1000.0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(47000.0);
});

it('does not let a later rule take a line into credit after a counter concession', function () {
    $q1 = ccLine($this->student, 'TUI', 1);
    $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 90, 'Hardship', [$q1->id], null, '2026-04-10');

    // 40,000 a year is 10,000 a quarter: only 1,000 of Q1 tuition is left.
    app(FeeConcessionService::class)->grant($this->student, ccRule('BIG', 40000, headIds: [$this->tuition->id]));

    expect($q1->balance())->toBe(0.0);
});

// --------------------------------------------------- what is never touched

it('leaves out lines the government pays (RTE)', function () {
    $rte = ccEnrol('Kabir', ['is_rte' => true]);
    $tuition = FeeDemand::query()->where('student_id', $rte->id)->where('fee_head_id', $this->tuition->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    app(RteService::class)->setCoverage($rte, $tuition, $this->session->id);

    $given = $this->counter->give($rte, FeeCounterConcessionService::PERCENT, 50, 'Uniform help', null, null, '2026-04-10');

    expect($given)->toBe(['total' => 4000.0, 'lines' => 4]);

    foreach ($tuition as $id) {
        expect($this->calc->counterConcession(FeeDemand::findOrFail($id)))->toBe(0.0);
    }
});

it('leaves out a quarter made monthly, and gives on its months', function () {
    $this->actingAs($this->accountant);
    app(FeeInstalmentSplitService::class)->split($this->session, $this->student, 2, false, 'Pays monthly');

    $quarter = ccLine($this->student, 'TUI', 2);
    expect($quarter->refresh()->isSplit())->toBeTrue();

    $months = FeeDemand::query()->where('split_from_id', $quarter->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    expect($months)->not->toBeEmpty();

    $given = $this->counter->give($this->student, FeeCounterConcessionService::PERCENT, 10, 'Monthly help', [$quarter->id, ...$months], null, '2026-04-10');

    expect($this->calc->counterConcession($quarter))->toBe(0.0)
        ->and($given['lines'])->toBe(count($months))
        // 10% of each month, rounded per line as every fee figure is.
        ->and($given['total'])->toBeGreaterThanOrEqual(999.0)->toBeLessThanOrEqual(1000.0);
});

// -------------------------------------------------------- abilities, books

it('hides the action and refuses it without fees.concession', function () {
    $this->actingAs($this->clerk);

    // The clerk cannot open the counter at all.
    $this->get(route('fees.collect'))->assertForbidden();

    // An accountant without the concession ability.
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.concession'], false);
    $this->actingAs($this->accountant->fresh());

    $q1 = ccLine($this->student, 'TUI', 1);

    ccScreen()
        ->assertDontSeeHtml('dusk="open-concession"')
        ->set('selected', [$q1->id])
        ->assertDontSeeHtml('dusk="row-concession-'.$q1->id.'"')
        ->call('openConcession')
        ->assertForbidden();

    // Typed past the hidden box, Collect refuses it - and takes nothing.
    ccScreen()
        ->set('concessionAmount', '500')
        ->set('concessionReason', 'x')
        ->call('collect')
        ->assertForbidden();

    expect(ccGiven($this->student))->toBe(0.0)
        ->and(FeeReceipt::query()->count())->toBe(0);
});

it('needs the Add action on Concessions as well, as granting there does', function () {
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.concession:add'], false);
    $this->actingAs($this->accountant->fresh());

    $q1 = ccLine($this->student, 'TUI', 1);

    ccScreen()
        ->assertDontSeeHtml('dusk="open-concession"')
        ->set('selected', [$q1->id])
        ->assertDontSeeHtml('dusk="row-concession-'.$q1->id.'"')
        ->call('openConcession')
        ->assertForbidden();
});

it('shows + Concession and the list link to somebody who has fees.concession', function () {
    ccRule('SIB', 4000);
    $this->actingAs($this->accountant);
    $q1 = ccLine($this->student, 'TUI', 1);

    ccScreen()
        ->assertSeeHtml('dusk="open-concession"')
        ->assertSee('Give one from the list')
        ->assertDontSeeHtml('dusk="setup-concessions"')
        ->set('selected', [$q1->id])
        ->assertSeeHtml('dusk="show-concession"');
});

it('offers a shortcut to the Concessions page while none is set up', function () {
    $this->actingAs($this->accountant);

    ccScreen()
        ->assertSee('None yet.')
        ->assertSeeHtml('dusk="setup-concessions"')
        ->assertSeeHtml('href="'.route('fees.concessions').'"')
        ->assertDontSeeHtml('dusk="open-concession"');

    // One set up: the list link is back, the shortcut gone.
    ccRule('SIB', 4000);

    ccScreen()
        ->assertSeeHtml('dusk="open-concession"')
        ->assertDontSeeHtml('dusk="setup-concessions"');
});

it('refuses in a closed session', function () {
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    expect(fn () => $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 100, 'x', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class, 'closed');
    expect(fn () => $this->counter->grant($this->student, ccRule('SIB', 4000)))
        ->toThrow(DomainRefusal::class, 'closed');

    ccScreen()
        ->assertDontSeeHtml('dusk="open-concession"')
        ->call('selectAll', true)
        ->set('concessionAmount', '500')
        ->set('concessionReason', 'x')
        ->call('collect')->call('confirmCollect');

    expect(ccGiven($this->student))->toBe(0.0)
        ->and(FeeReceipt::query()->count())->toBe(0);
});

it('posts nothing to Accounts - the books are cash-basis', function () {
    $before = Voucher::query()->count();

    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 2000, 'Hardship', null, null, '2026-04-10');
    $this->counter->grant($this->student, ccRule('SIB', 4000));

    expect(Voucher::query()->count())->toBe($before);

    // The receipt that follows posts as always - for what was paid.
    app(FeeCollectionService::class)->collect($this->student, 1000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    expect(Voucher::query()->count())->toBe($before + 1);
});

it('names the concession on the receipt', function () {
    $this->counter->give($this->student, FeeCounterConcessionService::AMOUNT, 500, 'Hardship', null, null, '2026-04-10');
    app(FeeConcessionService::class)->grant($this->student, ccRule('SIB', 4000));

    $receipt = app(FeeCollectionService::class)->collect($this->student, 2000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $on = $this->counter->onReceipt($receipt->fresh(['lines']));

    // Q1 tuition: 1,000 by rule, 500 at the counter.
    expect($on['total'])->toBe(1500.0)
        ->and($on['parts'])->toContain('Sib discount ₹1,000.00')
        ->and($on['parts'])->toContain('₹500.00');

    $html = view('pdf.fee-receipt', [
        'receipt' => $receipt->fresh(['lines', 'student', 'mode', 'bank', 'collectedBy']),
        'school' => $this->school,
        'letterhead' => [],
        'concession' => $on,
    ])->render();

    // The amount only: not why it was given, and not who gave it.
    expect($html)->toContain('Concession on these fees')->toContain('₹500.00')
        ->not->toContain('Hardship')
        ->not->toContain($this->admin->name);

    // The PDF itself still renders.
    $this->get(route('fees.receipt', $receipt))->assertOk();
});

it('never reaches another school\'s student or concession', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $outsider = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Zed', 'last_name' => 'Out']);
    $theirs = FeeConcession::query()->create([
        'school_id' => $other->id, 'code' => 'THEIRS', 'name' => 'Their discount', 'amount' => 5000,
        'requires_approval' => false, 'is_active' => true,
        'reason_id' => app(LookupCatalogue::class)->id('concession_reason', 'SIBLING'),
    ]);

    expect($this->counter->options($this->student))->not->toHaveKey($theirs->id);

    ccScreen()
        ->call('openConcession')
        ->assertDontSee('Their discount')
        ->set('concessionId', (string) $theirs->id)
        ->call('askConcession')
        ->call('confirmConcession')
        ->assertHasErrors('concessionId');

    // The outsider is not this school's: no panel, nothing to give on.
    Livewire::test(CollectFees::class)->set('studentId', $outsider->id)
        ->assertDontSee('Zed Out')
        ->assertDontSee('Give a concession');
    expect(fn () => $this->counter->give(Student::query()->find($outsider->id) ?? $outsider, FeeCounterConcessionService::AMOUNT, 100, 'x', null, null, '2026-04-10'))
        ->toThrow(DomainRefusal::class);

    expect(FeeConcessionGrant::query()->withoutGlobalScopes()->count())->toBe(0); // scope-exempt: counting across schools
});

it('shows the limit on Fee settings, where only the admin or principal can save it', function () {
    $this->actingAs($this->admin);

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSet('concessionLimit', '5000')
        ->set('concessionLimit', '15000')
        ->assertSeeHtml('dusk="concession-limit-unsaved"')
        ->call('saveConcessionLimit')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('dusk="concession-limit-unsaved"');

    FeeBillingRule::forget();
    expect(FeeRules::counterConcessionLimit())->toBe(15000.0);

    // The accountant sees it, but cannot save it.
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.setup'], true);
    $this->actingAs($this->accountant->fresh());

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSet('concessionLimit', '15000')
        ->assertSeeHtml('dusk="concession-limit-locked"')
        ->assertDontSeeHtml('dusk="save-concession-limit"')
        ->set('concessionLimit', '99999')
        ->call('saveConcessionLimit')
        ->assertForbidden();

    FeeBillingRule::forget();
    expect(FeeRules::counterConcessionLimit())->toBe(15000.0);
});
