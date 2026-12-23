<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\Concessions;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeConcessionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Concessions (M08-25): the rules, who has them, and what they cost.
|
| Granting never touches the ledger directly - it changes what the rules say,
| and the calculation service posts the difference. Revoking reverses what was
| already given, without deleting it.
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

    $this->principal = User::factory()->create(['name' => 'Principal', 'role_id' => Role::where('code', 'principal')->value('id')]);
    $this->clerk = User::factory()->create(['name' => 'Clerk', 'role_id' => Role::where('code', 'clerk')->value('id')]);
    $this->actingAs($this->principal);

    $fees = app(FeeStructureService::class);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->bus = $fees->saveHead(['code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'BUS', 'amount' => 12000],
    ]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Aarav', 'last_name' => 'Sharma', 'category_code' => 'GEN',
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

    $this->concessions = app(FeeConcessionService::class);

    // Inside the grace period of the first instalment, so no late fee muddies
    // the arithmetic. Concessions are what this file is about; fines have
    // their own tests in FeeCollectionTest.
    $this->travelTo('2026-04-20');
});

/** A rule, with or without approval. */
function rule(string $code, float $amount, bool $needsApproval = false, array $headIds = []): FeeConcession
{
    return test()->concessions->save([
        'code' => $code,
        'name' => ucfirst(strtolower($code)),
        'amount' => $amount,
        'reason_code' => 'SIBLING',
        'requires_approval' => $needsApproval,
        'head_ids' => $headIds,
    ]);
}

// --------------------------------------------------------------- the rules

it('refuses a concession of nothing, and an unknown reason', function () {
    expect(fn () => $this->concessions->save(['code' => 'X', 'name' => 'X', 'amount' => 0, 'reason_code' => 'SIBLING']))
        ->toThrow(DomainRefusal::class);

    expect(fn () => $this->concessions->save(['code' => 'X', 'name' => 'X', 'amount' => 100, 'reason_code' => 'NONSENSE']))
        ->toThrow(DomainRefusal::class);
});

it('comes off everything when no head is named', function () {
    $sibling = rule('SIB', 5200);

    $this->concessions->grant($this->student, $sibling, '2026-04-01');

    // 5,200 over four quarters, off a 52,000 bill.
    expect($this->ledger->balanceOf($this->student))->toBe(46800.0);
});

it('comes off only the heads it names', function () {
    $busOnly = rule('BUSC', 4000, headIds: [$this->bus->id]);

    $this->concessions->grant($this->student, $busOnly, '2026-04-01');

    expect($this->ledger->balanceOf($this->student))->toBe(48000.0);

    // And it landed on the bus lines, not the tuition ones.
    $onTuition = FeeLedgerEntry::ofType(FeeLedgerEntry::CONCESSION)
        ->whereHas('demand', fn ($q) => $q->where('fee_head_id', $this->tuition->id))
        ->count();

    expect($onTuition)->toBe(0);
});

// ------------------------------------------------------------------ grants

it('gives nobody anything until a grant that needs approval is approved', function () {
    $staff = rule('STF', 8000, needsApproval: true);

    $grant = $this->concessions->grant($this->student, $staff, '2026-04-01');

    expect($grant->status)->toBe(FeeConcessionGrant::PENDING);
    expect($this->ledger->balanceOf($this->student))->toBe(52000.0);

    $this->concessions->approve($grant);

    expect($grant->refresh()->status)->toBe(FeeConcessionGrant::ACTIVE);
    expect($grant->approved_by)->toBe($this->principal->id);
    expect($this->ledger->balanceOf($this->student))->toBe(44000.0);
});

it('will not grant the same concession twice in a session', function () {
    $sibling = rule('SIB', 4000);

    $this->concessions->grant($this->student, $sibling, '2026-04-01');

    expect(fn () => $this->concessions->grant($this->student, $sibling, '2026-04-01'))
        ->toThrow(DomainRefusal::class);
});

it('reverses what a revoked concession had already given, without deleting it', function () {
    $sibling = rule('SIB', 5200);
    $grant = $this->concessions->grant($this->student, $sibling, '2026-04-01');

    expect($this->ledger->balanceOf($this->student))->toBe(46800.0);

    // One entry per instalment, not one per head: the instalment's share is
    // divided between the heads, and tuition is big enough to take all of it.
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CONCESSION)->count())->toBe(4);

    $this->concessions->revoke($grant, 'Sibling left the school');

    expect($this->ledger->balanceOf($this->student))->toBe(52000.0);

    // The concessions are all still there, each with its reversal beside it.
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CONCESSION)->count())->toBe(4);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::REVERSAL)->count())->toBe(4);
});

it('needs a reason to revoke', function () {
    $grant = $this->concessions->grant($this->student, rule('SIB', 1000), '2026-04-01');

    expect(fn () => $this->concessions->revoke($grant, ' '))
        ->toThrow(DomainRefusal::class);
});

it('writes granting, approving and revoking into the activity log', function () {
    $staff = rule('STF', 8000, needsApproval: true);
    $grant = $this->concessions->grant($this->student, $staff, '2026-04-01');
    $this->concessions->approve($grant);
    $this->concessions->revoke($grant, 'No longer eligible');

    $actions = ActivityLog::whereIn('action', [
        'fee.concession.granted', 'fee.concession.approved', 'fee.concession.revoked',
    ])->pluck('action')->all();

    expect($actions)->toHaveCount(3);
    expect(ActivityLog::where('action', 'fee.concession.revoked')->value('summary'))
        ->toContain('No longer eligible');
});

// ---------------------------------------------------------------- register

it('adds up what the school gives away, by reason', function () {
    $this->concessions->grant($this->student, rule('SIB', 5200), '2026-04-01');

    $register = $this->concessions->register();

    expect($register['total'])->toBe(5200.0);
    expect($register['by_reason']['Sibling']['count'])->toBe(1);
    expect($register['pending'])->toBe(0);
});

it('leaves a revoked grant out of the total but keeps it on the list', function () {
    $grant = $this->concessions->grant($this->student, rule('SIB', 5200), '2026-04-01');
    $this->concessions->revoke($grant, 'Left');

    $register = $this->concessions->register();

    expect($register['total'])->toBe(0.0);
    expect($register['rows'])->toHaveCount(1);
});

// ------------------------------------------------------------------ screen

it('defines a concession from the screen', function () {
    Livewire::test(Concessions::class)
        ->set('tab', 'rules')
        ->call('newRule')
        ->set('form.name', 'Staff ward')
        ->set('form.code', 'STAFF')
        ->set('form.amount', '10000')
        ->set('form.reason_code', 'STAFF_WARD')
        ->call('saveRule')
        ->assertHasNoErrors();

    expect(FeeConcession::where('code', 'STAFF')->value('name'))->toBe('Staff ward');
});

it('refuses a nameless concession on the screen', function () {
    Livewire::test(Concessions::class)
        ->set('tab', 'rules')
        ->call('newRule')
        ->set('form.code', 'X')
        ->set('form.amount', '100')
        ->call('saveRule')
        ->assertHasErrors('form.name');
});

it('grants and approves from the screen', function () {
    $staff = rule('STF', 8000, needsApproval: true);

    Livewire::test(Concessions::class)
        ->call('openGrant')
        ->call('chooseStudent', $this->student->id)
        ->set('grantConcessionId', $staff->id)
        ->set('grantFrom', '2026-04-01')
        ->call('grant')
        ->assertHasNoErrors()
        ->assertSee('Aarav Sharma')
        ->assertSee('Waiting');

    $grant = FeeConcessionGrant::first();

    Livewire::test(Concessions::class)
        ->call('approve', $grant->id)
        ->assertSee('In force');

    expect($this->ledger->balanceOf($this->student))->toBe(44000.0);
});

it('lets a concession start only inside the current session', function () {
    $sibling = rule('SIB', 5200);
    $session = App\Support\Context\SchoolContext::class;
    $starts = app($session)->session()->starts_on->toDateString();

    Livewire::test(Concessions::class)
        ->call('openGrant')
        ->call('chooseStudent', $this->student->id)
        ->set('grantConcessionId', $sibling->id)
        ->set('grantFrom', Illuminate\Support\Carbon::parse($starts)->subDay()->toDateString())
        ->call('grant')
        ->assertHasErrors(['grantFrom' => 'after_or_equal'])
        ->set('grantFrom', $starts)
        ->call('grant')
        ->assertHasNoErrors();
});

it('asks who and which before it will grant anything', function () {
    Livewire::test(Concessions::class)
        ->call('openGrant')
        ->call('grant')
        ->assertHasErrors(['grantStudentId', 'grantConcessionId']);

    expect(FeeConcessionGrant::count())->toBe(0);
});

it('revokes from the screen, with a reason', function () {
    $grant = $this->concessions->grant($this->student, rule('SIB', 5200), '2026-04-01');

    Livewire::test(Concessions::class)
        ->call('startRevoke', $grant->id)
        ->set('revokeReason', '')
        ->call('revoke')
        ->assertHasErrors('revokeReason')
        ->set('revokeReason', 'Sibling has left')
        ->call('revoke')
        ->assertHasNoErrors();

    expect($grant->refresh()->status)->toBe(FeeConcessionGrant::REVOKED);
    expect($this->ledger->balanceOf($this->student))->toBe(52000.0);
});

it('is closed to somebody without the ability', function () {
    $this->actingAs($this->clerk)->get('/fees/concessions')->assertForbidden();
    $this->actingAs($this->principal)->get('/fees/concessions')->assertOk();
});

// ------------------------------------------------------------- pagination

/** Enough grants on the register to need more than one page. */
function grantsFor(int $count, FeeConcession $concession): void
{
    foreach (range(1, $count) as $i) {
        $student = Student::factory()->create([
            'school_id' => test()->school->id,
            'first_name' => 'Student'.$i, 'last_name' => 'Kumar', 'category_code' => 'GEN',
        ]);

        Enrollment::create([
            'school_id' => test()->school->id,
            'academic_session_id' => test()->session->id,
            'student_id' => $student->id,
            'school_class_id' => test()->five->id,
            'status' => 'ACTIVE',
        ]);

        test()->concessions->grant($student, $concession, '2026-04-01');
    }
}

it('hands the register out a page at a time', function () {
    grantsFor(30, rule('SIB', 5200));

    $register = $this->concessions->register(perPage: 25);

    expect($register['rows'])->toHaveCount(25);
    expect($register['rows']->total())->toBe(30);
    expect($register['rows']->lastPage())->toBe(2);
});

it('adds the figures up over everything, not over the page you are on', function () {
    grantsFor(30, rule('SIB', 5200));

    $register = $this->concessions->register(perPage: 10);

    // Ten rows in hand, thirty grants counted. A footer that changed as you
    // turned the page would be worse than no footer at all.
    expect($register['rows'])->toHaveCount(10);
    expect($register['live'])->toBe(30);
    expect($register['total'])->toBe(156000.0);
    expect($register['by_reason']['Sibling']['count'])->toBe(30);
    expect($register['by_reason']['Sibling']['total'])->toBe(156000.0);
});

it('counts what is waiting for approval across every page', function () {
    grantsFor(30, rule('STAFF', 1000, needsApproval: true));

    $register = $this->concessions->register(perPage: 5);

    expect($register['pending'])->toBe(30);
    expect($register['live'])->toBe(0);
    expect($register['total'])->toBe(0.0);
});

it('counts only what the filter matches', function () {
    $sibling = rule('SIB', 5200);
    grantsFor(4, $sibling);
    $this->concessions->grant($this->student, rule('STAFF', 1000, needsApproval: true), '2026-04-01');

    $filtered = $this->concessions->register(['status' => FeeConcessionGrant::PENDING], perPage: 25);

    expect($filtered['rows'])->toHaveCount(1);
    expect($filtered['pending'])->toBe(1);
    expect($filtered['live'])->toBe(0);
});

it('puts you back on page one when you search', function () {
    grantsFor(30, rule('SIB', 5200));

    // Without the reset, searching from page two asks for page two of one
    // result and the register goes blank - which reads as "no such student".
    Livewire::test(Concessions::class)
        ->call('gotoPage', 2)
        ->assertSet('paginators.page', 2)
        ->set('search', 'Student7')
        ->assertSet('paginators.page', 1)
        ->assertSee('Student7');
});

it('pages the register on the screen', function () {
    grantsFor(30, rule('SIB', 5200));

    Livewire::test(Concessions::class)
        ->assertSee('Student30')
        ->assertDontSee('Student1 ')
        ->call('gotoPage', 2)
        ->assertSee('Student5')
        ->assertDontSee('Student30');
});

// ------------------------------------------------------------ figures as links

it('opens the register on the grants behind each figure', function () {
    $register = fn (string $status) => e(route('fees.concessions', ['tab' => 'register', 'status' => $status]));
    rule('SIB', 5200);

    Livewire::test(Concessions::class)
        ->assertSeeHtml('href="'.$register(FeeConcessionGrant::PENDING).'"')
        ->assertSeeHtml('href="'.$register(FeeConcessionGrant::ACTIVE).'"')
        // Half way through a grant, a link would take what was picked with it.
        ->call('openGrant')
        ->assertDontSeeHtml('href="'.$register(FeeConcessionGrant::PENDING).'"');
});

it('walks the three steps in order, starting at step 1 when there is nothing to give', function () {
    Livewire::test(Concessions::class)
        ->assertSet('tab', 'rules')
        ->assertSee('Make concession types')
        ->assertSee('Next: Give to a student')
        // Step 2 is not open before a concession exists.
        ->assertSeeHtml('aria-disabled="true"');

    rule('SIB', 5200);

    Livewire::test(Concessions::class)
        ->assertSet('tab', 'register')
        ->call('goToStep', 'give')
        ->assertSet('tab', 'give')
        ->assertSee('Give a concession')
        ->call('goToStep', 'nowhere')
        ->assertSet('tab', 'give');
});

it('narrows the register to what the figure counted, from the address', function () {
    grantsFor(2, rule('SIB', 5200));
    $this->concessions->grant($this->student, rule('STAFF', 1000, needsApproval: true), '2026-04-01');

    Livewire::withQueryParams(['status' => FeeConcessionGrant::PENDING])
        ->test(Concessions::class)
        ->assertSet('status', FeeConcessionGrant::PENDING)
        ->assertSee($this->student->fullName())
        ->assertDontSee('Student1 Kumar');
});
