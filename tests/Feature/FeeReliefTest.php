<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\StudentLedger;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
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
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Waive · adjust · write off · refund (M08-26).
|
| The four ways a balance changes without money arriving. Each one is its own
| ability, each one needs a reason, and none of them deletes anything.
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

    $this->principal = User::factory()->create([
        'name' => 'Principal', 'role_id' => Role::where('code', 'principal')->value('id'),
    ]);
    $this->accountant = User::factory()->create([
        'name' => 'Ravi Accountant', 'role_id' => Role::where('code', 'accountant')->value('id'),
    ]);

    $this->actingAs($this->principal);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Aarav', 'last_name' => 'Sharma',
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id,
        'school_class_id' => $this->five->id,
        'status' => 'ACTIVE',
    ]);

    $this->ledger = app(FeeLedgerService::class);
    $this->ledger->raiseDemands($this->ledger->assignByScope($this->student, '2026-04-01'), '2026-04-01');

    $this->q1 = FeeDemand::where('student_id', $this->student->id)->orderBy('due_date')->first();
});

// ------------------------------------------------------------- write-off

it('writes every open balance off as a set of reversible waivers', function () {
    $result = $this->ledger->writeOff($this->student, 'Left on a TC, family unable to pay');

    expect($result['lines'])->toBe(4);
    expect($result['amount'])->toBe(40000.0);
    expect($this->ledger->balanceOf($this->student))->toBe(0.0);

    // Waivers, not deletions - the charges are all still there.
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CHARGE)->count())->toBe(4);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::WAIVER)->count())->toBe(4);

    expect(FeeDemand::where('student_id', $this->student->id)->pluck('status')->unique()->all())
        ->toBe([FeeDemand::WRITTEN_OFF]);
});

it('needs a reason to write anything off, and refuses when nothing is owed', function () {
    expect(fn () => $this->ledger->writeOff($this->student, '  '))->toThrow(DomainRefusal::class);

    $this->ledger->writeOff($this->student, 'TC issued');

    expect(fn () => $this->ledger->writeOff($this->student, 'again'))
        ->toThrow(DomainRefusal::class);
});

it('records a write-off in the activity log, with the amount and the reason', function () {
    $this->ledger->writeOff($this->student, 'Left on a TC');

    $row = ActivityLog::where('action', 'fee.written_off')->latest('id')->first();

    expect($row)->not->toBeNull();
    expect($row->summary)->toContain('₹40,000.00');
    expect($row->summary)->toContain('Aarav Sharma');
    expect($row->summary)->toContain('Left on a TC');
    expect($row->user_name)->toBe('Principal');
});

// ---------------------------------------------------------------- refund

it('hands money back as a positive entry, so it is owed again', function () {
    app(FeeCollectionService::class)->collect($this->student, 10000, ['on' => '2026-04-20']);

    expect($this->ledger->balanceOf($this->student))->toBe(30000.0);

    $this->ledger->refund($this->student, 10000, 'Paid twice by mistake');

    expect($this->ledger->balanceOf($this->student))->toBe(40000.0);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::REFUND)->count())->toBe(1);
});

it('needs a reason to refund', function () {
    expect(fn () => $this->ledger->refund($this->student, 100, ''))
        ->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------ the screen

it('shows the record, the outstanding lines and the statement', function () {
    // The page brings the ledger up to today on open (owner, 2026-11-24):
    // a day before any late fee keeps the figures this test expects.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-04-21 10:00:00'));

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->assertSee('Aarav Sharma')
        ->assertSee('Tuition')
        ->assertSee('40,000.00')
        ->assertSee('Statement')
        ->assertSee('charge');
});

it('waives a fine from the screen, with a reason', function () {
    // The page brings the ledger up to today on open (owner, 2026-11-24):
    // a fixed day keeps the late fee this test expects.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-05-07 10:00:00'));

    // Put a fine on the first quarter.
    app(FeeCalculationService::class)->refresh($this->student, '2026-05-07');

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'waive', $this->q1->id)
        ->assertSet('amount', '500')
        ->set('reason', 'Fee committee, 12 May')
        ->call('confirm')
        ->assertHasNoErrors();

    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::WAIVER)->count())->toBe(1);
    expect($this->ledger->balanceOf($this->student))->toBe(40000.0);
});

it('will not waive or adjust without a reason', function () {
    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'adjust', $this->q1->id)
        ->set('amount', '-500')
        ->set('reason', '')
        ->call('confirm')
        ->assertHasErrors('reason');

    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::ADJUSTMENT)->count())->toBe(0);
});

it('adjusts a line either way from the screen', function () {
    // The page brings the ledger up to today on open (owner, 2026-11-24):
    // a day before any late fee keeps the figures this test expects.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-04-21 10:00:00'));

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'adjust', $this->q1->id)
        ->set('amount', '-1000')
        ->set('reason', 'Billed twice in April')
        ->call('confirm')
        ->assertHasNoErrors();

    expect($this->ledger->balanceOf($this->student))->toBe(39000.0);
});

it('refuses an adjustment of nothing', function () {
    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'adjust', $this->q1->id)
        ->set('amount', '0')
        ->set('reason', 'nothing at all')
        ->call('confirm')
        ->assertHasErrors('amount');
});

it('writes the whole balance off from the screen', function () {
    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'writeoff')
        ->set('reason', 'TC issued, approved by the principal')
        ->call('confirm')
        ->assertHasNoErrors();

    expect($this->ledger->balanceOf($this->student))->toBe(0.0);
});

it('warns that a large write-off needs a second approval', function () {
    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'writeoff')
        // 40,000 is well over the 5,000 threshold in FeeRules.
        ->assertSee('needs a second approval');
});

it('cancels a receipt from the screen', function () {
    // The page brings the ledger up to today on open (owner, 2026-11-24):
    // a day before any late fee keeps the figures this test expects.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-04-21 10:00:00'));

    $receipt = app(FeeCollectionService::class)->collect($this->student, 10000, ['on' => '2026-04-20']);

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'cancel', $receipt->id)
        // A dialog over the page, naming the receipt (owner 2026-11-16).
        ->assertSeeHtml('role="dialog"')
        ->assertSeeHtml('dusk="cancelling-receipt"')
        ->assertSee($receipt->receipt_no)
        ->assertSee('Cancel receipt')
        ->set('reason', 'Cheque bounced')
        ->call('confirm')
        ->assertHasNoErrors();

    expect($receipt->refresh()->status)->toBe(FeeReceipt::CANCELLED);
    expect($this->ledger->balanceOf($this->student))->toBe(40000.0);
});

it('keeps a row action shut when it comes from the address alone', function () {
    // The page brings the ledger up to today on open (owner, 2026-11-24):
    // a day before any late fee keeps the figures this test expects.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-04-21 10:00:00'));

    Livewire::withQueryParams(['doing' => 'cancel'])
        ->test(StudentLedger::class, ['student' => $this->student])
        ->assertSet('doing', '')
        ->assertDontSeeHtml('data-guide="action-box"');

    // Write off is about the whole account, so it still opens. The old
    // whole-amount Refund is gone from this page (owner, 2026-11-19).
    Livewire::withQueryParams(['doing' => 'writeoff'])
        ->test(StudentLedger::class, ['student' => $this->student])
        ->assertSet('doing', 'writeoff');

    Livewire::withQueryParams(['doing' => 'refund'])
        ->test(StudentLedger::class, ['student' => $this->student])
        ->assertSet('doing', '');
});

// ------------------------------------------------------------- abilities

it('lets the accountant waive and adjust but not write off or refund', function () {
    $this->actingAs($this->accountant);

    expect($this->accountant->can('fees.waive'))->toBeTrue();
    expect($this->accountant->can('fees.adjust'))->toBeTrue();
    expect($this->accountant->can('fees.receipt.cancel'))->toBeTrue();
    expect($this->accountant->can('fees.writeoff'))->toBeFalse();
    expect($this->accountant->can('fees.refund'))->toBeFalse();
});

it('refuses a write-off to somebody without the ability', function () {
    // The page brings the ledger up to today on open (owner, 2026-11-24):
    // a day before any late fee keeps the figures this test expects.
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-04-21 10:00:00'));

    $this->actingAs($this->accountant);

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('start', 'writeoff')
        ->set('reason', 'trying it on')
        ->call('confirm')
        ->assertForbidden();

    expect($this->ledger->balanceOf($this->student))->toBe(40000.0);
});

it('does not offer write-off or refund to the accountant at all', function () {
    $this->actingAs($this->accountant);

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->assertDontSee('Write off')
        ->assertDontSee('Refund')
        ->assertSee('Adjust');
});

// ------------------------------------------------------------ figures as links

it('links the balance, what is outstanding and the class onwards', function () {
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->assertSeeHtml('href="'.e(route('fees.collect', ['student' => $this->student->id, 'view' => 'details'])).'"')
        ->assertSeeHtml('href="'.e(route('fees.collect', ['student' => $this->student->id, 'view' => 'collect'])).'"')
        ->assertSeeHtml('href="'.e(route('students.index', ['class' => $this->five->id])).'"')
        // With a reason half typed, the figures stay put.
        ->call('start', 'writeoff')
        ->assertDontSeeHtml('href="'.e(route('students.index', ['class' => $this->five->id])).'"');
});

it('leaves a figure plain for somebody who may not open the page behind it', function () {
    // Fee records and nothing else: no counter, no student list.
    $role = Role::where('code', 'security')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['fees.dues'], true);
    app(RoleAbilities::class)->forget();
    $this->actingAs(User::factory()->create(['role_id' => $role->id]));

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->assertSee('Aarav Sharma')
        ->assertDontSeeHtml('href="'.e(route('fees.collect', ['student' => $this->student->id, 'view' => 'details'])).'"')
        ->assertDontSeeHtml('href="'.e(route('fees.collect', ['student' => $this->student->id, 'view' => 'collect'])).'"')
        ->assertDontSeeHtml('href="'.e(route('students.index', ['class' => $this->five->id])).'"');
});
