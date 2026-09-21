<?php

use App\Livewire\Fees\FeeSetup;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructure;
use App\Models\FeeStructureVersion;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The fee setup wizard (M08-22). The promise: a school charging one tuition
| fee in four quarters is billing within ten minutes, without meeting the word
| "structure version". Nothing is charged until the last step.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->four = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IV', 'name' => 'Class IV', 'sequence' => 40]);
    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->actingAs($this->admin);
});

/** A student on the roll of a class, so the preview has somebody to count. */
function enrol(SchoolClass $class, string $category = 'GEN', ?string $admittedOn = null): Student
{
    $factory = $admittedOn ? Student::factory()->admittedOn($admittedOn) : Student::factory();

    $student = $factory->create([
        'school_id' => test()->school->id,
        'category_code' => $category,
    ]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
        'status' => 'ACTIVE',
    ]);

    return $student;
}

/** The wizard filled in the way a small school would fill it. */
function wizard(): Testable
{
    return Livewire::test(FeeSetup::class)
        ->call('suggestHeads')
        ->set('plan.cycle', FeePlan::QUARTERLY)
        ->set('plan.first_due_on', '2026-04-20')
        ->set('plan.grace_days', 7)
        ->call('layOutInstalments');
}

/** A head's id, read after the wizard has created them. */
function headId(string $code): int
{
    return FeeHead::where('code', $code)->value('id');
}

it('opens on the first step and offers the usual heads', function () {
    Livewire::test(FeeSetup::class)
        ->assertSet('step', 1)
        ->assertSee('What does the school charge for?')
        ->call('suggestHeads')
        ->assertHasNoErrors();

    expect(FeeHead::orderBy('sort_order')->pluck('code')->all())->toBe(['TUITION', 'ADMISSION', 'EXAM']);
    expect(FeeHead::where('code', 'ADMISSION')->value('charge_once'))->toBeTrue();
    expect(FeeHead::where('code', 'TUITION')->value('charge_once'))->toBeFalse();
});

it('does not add the usual heads twice', function () {
    Livewire::test(FeeSetup::class)->call('suggestHeads')->call('suggestHeads');

    expect(FeeHead::count())->toBe(3);
});

it('adds a head of its own, and refuses a nameless one', function () {
    Livewire::test(FeeSetup::class)
        ->set('newHead.name', '')
        ->set('newHead.code', 'BUS')
        ->call('addHead')
        ->assertHasErrors('newHead.name')
        ->set('newHead.name', 'Bus fee')
        ->set('newHead.kind_code', 'TRANSPORT')
        ->call('addHead')
        ->assertHasNoErrors();

    expect(FeeHead::where('code', 'BUS')->value('name'))->toBe('Bus fee');
});

it('lays the quarters out from one first due date', function () {
    $component = wizard();

    expect(collect($component->get('instalments'))->pluck('due_date')->all())
        ->toBe(['2026-04-20', '2026-07-20', '2026-10-20', '2027-01-20']);

    expect(collect($component->get('instalments'))->pluck('name')->all())
        ->toBe(['Quarter 1', 'Quarter 2', 'Quarter 3', 'Quarter 4']);
});

it('changes the number of instalments when the cycle changes', function () {
    Livewire::test(FeeSetup::class)
        ->set('plan.cycle', FeePlan::MONTHLY)
        ->assertSet('plan.instalment_count', 12)
        ->set('plan.cycle', FeePlan::TERMLY)
        ->assertSet('plan.instalment_count', 2);
});

it('names the classes nobody has claimed', function () {
    enrol($this->five);

    wizard()
        ->set('step', 3)
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->four->id, $this->five->id])
        ->assertSee('Class IX')                      // the unclaimed warning
        ->call('claimRest', 0)
        ->assertSet('groups.0.class_ids', [$this->four->id, $this->five->id, $this->nine->id]);
});

it('shows what publishing would cost before it does anything', function () {
    // Two new admissions in Class V, who pay the admission fee.
    enrol($this->five, admittedOn: '2026-04-02');
    enrol($this->five, admittedOn: '2026-04-02');
    enrol($this->nine);

    $component = wizard();
    $tuitionId = headId('TUITION');
    $admissionId = headId('ADMISSION');

    $component
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '40000')
        ->set("groups.0.amounts.{$admissionId}", '20000')
        ->set('step', 5)
        // 2 students x 60,000
        ->assertSee('120,000.00')
        // First instalment: 10,000 of tuition + the whole admission fee.
        ->assertSee('60,000.00');

    // Still nothing written.
    expect(FeeStructure::count())->toBe(0);
    expect(FeeStructureVersion::count())->toBe(0);
});

it('publishes the whole setup in one go', function () {
    enrol($this->five);

    $wizard = wizard();
    $tuitionId = headId('TUITION');
    $admissionId = headId('ADMISSION');

    $wizard
        ->call('addGroup')
        ->set('groups.0.name', 'Junior school')
        ->set('groups.0.class_ids', [$this->four->id, $this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '45496')
        ->set("groups.0.amounts.{$admissionId}", '20000')
        ->call('addGroup')
        ->set('groups.1.name', 'Senior school')
        ->set('groups.1.class_ids', [$this->nine->id])
        ->set("groups.1.amounts.{$tuitionId}", '60000')
        ->call('publish')
        ->assertHasNoErrors();

    expect(FeeStructure::pluck('name')->all())->toBe(['Junior school', 'Senior school']);
    expect(FeePlanInstalment::count())->toBe(4);

    $fees = app(FeeStructureService::class);
    $junior = $fees->versionFor($this->five->id, null, '2026-06-01');

    expect($junior)->not->toBeNull();
    expect($junior->isDraft())->toBeFalse();
    expect($fees->annualTotal($junior))->toBe(65496.0);

    // The admission fee lands on the first instalment alone.
    $schedule = $fees->scheduleFor($junior);
    expect($schedule[1]['total'])->toBe(31374.0);
    expect($schedule[2]['total'])->toBe(11374.0);

    expect($fees->annualTotal($fees->versionFor($this->nine->id, null, '2026-06-01')))->toBe(60000.0);
});

it('bills a student on what the wizard published', function () {
    $student = enrol($this->five);

    $wizard = wizard();
    $tuitionId = headId('TUITION');

    $wizard
        ->call('addGroup')
        ->set('groups.0.name', 'Junior school')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '45496')
        ->call('publish')
        ->assertHasNoErrors();

    $ledger = app(FeeLedgerService::class);
    $assignment = $ledger->assignByScope($student);

    expect($assignment)->not->toBeNull();

    $raised = $ledger->raiseDemands($assignment);

    expect($raised)->toHaveCount(4);
    expect($ledger->balanceOf($student))->toBe(45496.0);
    expect($ledger->outstanding($student)->first()->due_date->toDateString())->toBe('2026-04-20');
});

it('keeps a due date the school moved by hand', function () {
    enrol($this->five);

    $wizard = wizard();
    $tuitionId = headId('TUITION');

    $wizard
        ->set('instalments.3.due_date', '2026-11-05')
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '40000')
        ->call('publish')
        ->assertHasNoErrors();

    expect(FeePlanInstalment::where('seq', 3)->value('due_date')->toDateString())->toBe('2026-11-05');
});

it('prices a category exception more specifically than the class', function () {
    enrol($this->five, 'GEN');
    $ews = enrol($this->five, 'EWS');

    $wizard = wizard();
    $tuitionId = headId('TUITION');

    $wizard
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '40000')
        ->call('addGroup')
        ->set('groups.1.name', 'Junior EWS')
        ->set('groups.1.class_ids', [$this->five->id])
        ->set('groups.1.category_code', 'EWS')
        ->set("groups.1.amounts.{$tuitionId}", '4000')
        ->call('publish')
        ->assertHasNoErrors();

    $fees = app(FeeStructureService::class);
    $ewsId = app(LookupCatalogue::class)->id('category', 'EWS');

    expect($fees->annualTotal($fees->versionFor($this->five->id, null, '2026-06-01')))->toBe(40000.0);
    expect($fees->annualTotal($fees->versionFor($this->five->id, $ewsId, '2026-06-01')))->toBe(4000.0);
});

it('refuses to publish a group with no name or no class', function () {
    $wizard = wizard();
    $tuitionId = headId('TUITION');

    $wizard
        ->call('addGroup')
        ->set('groups.0.name', '')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '1000')
        ->call('publish')
        ->assertHasErrors('groups.0.name');

    wizard()
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [])
        ->set("groups.0.amounts.{$tuitionId}", '1000')
        ->call('publish')
        ->assertHasErrors('groups.0.class_ids');

    expect(FeeStructure::count())->toBe(0);
});

it('sends you back to the dates if there are none', function () {
    Livewire::test(FeeSetup::class)->call('suggestHeads');

    $tuitionId = headId('TUITION');

    Livewire::test(FeeSetup::class)
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '1000')
        ->call('publish')
        ->assertSet('step', 2);

    expect(FeeStructure::count())->toBe(0);
});

it('re-opens on what the school published, and on nothing it only half typed', function () {
    enrol($this->five);

    $wizard = wizard();
    $tuitionId = headId('TUITION');

    // Before publishing, nothing is stored - so a second visit starts clean.
    Livewire::test(FeeSetup::class)
        ->assertSet('instalments', [])
        ->assertSet('groups', []);

    $wizard
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '40000')
        ->call('publish')
        ->assertHasNoErrors();

    // After publishing, the plan, its dates and the price groups all come
    // back - what is live is what the school sees.
    $reopened = Livewire::test(FeeSetup::class)
        ->assertSet('plan.cycle', FeePlan::QUARTERLY)
        ->assertSet('plan.first_due_on', '2026-04-20')
        ->assertSet('plan.grace_days', 7)
        ->assertSee('Fees already published for this session');

    expect(collect($reopened->get('groups'))->pluck('name')->all())->toBe(['Junior']);
});

it('retires a head that has been priced instead of deleting it', function () {
    $wizard = wizard();
    $tuitionId = headId('TUITION');

    $wizard
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '40000')
        ->call('publish');

    Livewire::test(FeeSetup::class)->call('removeHead', $tuitionId);

    expect(FeeHead::find($tuitionId)->is_active)->toBeFalse();

    // One never priced simply goes.
    $examId = headId('EXAM');
    Livewire::test(FeeSetup::class)->call('removeHead', $examId);

    expect(FeeHead::find($examId))->toBeNull();
});

it('is closed to somebody without the ability', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get('/fees/setup')->assertForbidden();

    $this->actingAs($this->admin)->get('/fees/setup')->assertOk();
});

/*
| Re-opening a school that is already set up.
|
| The wizard used to come back blank at steps 3 and 4 under a header reading
| "Fees already published for this session", which reads as *nothing is set up*
| to the one person who most needs to know otherwise.
*/

it('comes back with the price list the school is already charging', function () {
    enrol($this->five);

    wizard()
        ->call('addGroup')
        ->set('groups.0.name', 'Junior school')
        ->set('groups.0.class_ids', [$this->four->id, $this->five->id])
        ->set('groups.0.amounts.'.headId('TUITION'), '40000')
        ->set('groups.0.amounts.'.headId('ADMISSION'), '15000')
        ->call('addGroup')
        ->set('groups.1.name', 'Senior school')
        ->set('groups.1.class_ids', [$this->nine->id])
        ->set('groups.1.amounts.'.headId('TUITION'), '54800')
        ->set('effectiveFrom', '2026-04-01')
        ->call('publish')
        ->assertHasNoErrors();

    $reopened = Livewire::test(FeeSetup::class, ['step' => 3]);

    $groups = collect($reopened->get('groups'));

    expect($groups)->toHaveCount(2);
    expect($groups->pluck('name')->sort()->values()->all())->toBe(['Junior school', 'Senior school']);

    $junior = $groups->firstWhere('name', 'Junior school');

    expect($junior['class_ids'])->toEqualCanonicalizing([$this->four->id, $this->five->id]);
    expect($junior['amounts'][headId('TUITION')])->toBe('40000');
    expect($junior['amounts'][headId('ADMISSION')])->toBe('15000');

    // And step 4 is not an empty grid any more.
    $reopened->set('step', 4)->assertSee('40000');
});

it('brings a category exception back as a category, not a second guess', function () {
    wizard()
        ->call('addGroup')
        ->set('groups.0.name', 'Junior school')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set('groups.0.amounts.'.headId('TUITION'), '40000')
        ->call('addGroup')
        ->set('groups.1.name', 'Junior EWS')
        ->set('groups.1.class_ids', [$this->five->id])
        ->set('groups.1.category_code', 'EWS')
        ->set('groups.1.amounts.'.headId('TUITION'), '12000')
        ->set('effectiveFrom', '2026-04-01')
        ->call('publish')
        ->assertHasNoErrors();

    $groups = collect(Livewire::test(FeeSetup::class)->get('groups'));

    expect($groups->firstWhere('name', 'Junior EWS')['category_code'])->toBe('EWS');
    expect($groups->firstWhere('name', 'Junior school')['category_code'])->toBeNull();
});

it('offers a date the live version does not already hold', function () {
    wizard()
        ->call('addGroup')
        ->set('groups.0.name', 'Junior school')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set('groups.0.amounts.'.headId('TUITION'), '40000')
        ->set('effectiveFrom', '2026-04-01')
        ->call('publish')
        ->assertHasNoErrors();

    // A structure holds one version per date. Re-opening must not hand the
    // school a date that Publish will then refuse.
    $reopened = Livewire::test(FeeSetup::class);

    expect($reopened->get('effectiveFrom'))->not->toBe('2026-04-01');

    $reopened->set('groups.0.amounts.'.headId('TUITION'), '43200')
        ->call('publish')
        ->assertHasNoErrors();

    expect(FeeStructureVersion::whereHas('structure', fn ($q) => $q->where('name', 'Junior school'))->count())->toBe(2);
});

it('leaves the add-on out of the groups, and says so rather than hiding it', function () {
    $fees = app(FeeStructureService::class);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $bus = $fees->saveHead(['code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT']);
    $structure = $fees->saveStructure(['code' => 'BUS', 'name' => 'Bus fee', 'fee_plan_id' => $plan->id, 'is_addon' => true]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['fee_head_id' => $bus->id, 'amount' => 14400]]);
    $fees->publish($version);

    $wizard = Livewire::test(FeeSetup::class, ['step' => 3]);

    // It has no classes, so it cannot be a group - but a school looking for it
    // deserves to be told that, not left wondering.
    expect(collect($wizard->get('groups'))->pluck('name')->all())->not->toContain('Bus fee');
    $wizard->assertSee('given to a student one at a time');
});

it('counts the admission fee only against the children who are new', function () {
    enrol($this->five, admittedOn: '2026-04-02');
    enrol($this->five);                                  // here since long before

    $component = wizard();
    $tuitionId = headId('TUITION');
    $admissionId = headId('ADMISSION');

    $component
        ->call('addGroup')
        ->set('groups.0.name', 'Junior')
        ->set('groups.0.class_ids', [$this->five->id])
        ->set("groups.0.amounts.{$tuitionId}", '40000')
        ->set("groups.0.amounts.{$admissionId}", '20000')
        ->set('step', 5)
        // 40,000 for the continuing child, 60,000 for the new one.
        ->assertSee('100,000.00')
        ->assertSee('1 of them a new admission');
});
