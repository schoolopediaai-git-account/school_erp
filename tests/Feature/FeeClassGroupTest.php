<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\ClassFeeChart;
use App\Livewire\Fees\FeeHeadDrawer;
use App\Livewire\Fees\GiveFees;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Class-wise fees (owner, 2026-10-13; M08-43..46, M08-52..55).
|
| A head says its instalment plan and who pays it; two active heads cannot
| share a name, and a billed head keeps its plan. A fee group may name its
| classes - a class never gets one head from two groups - and "Give class
| fees to all students" gives each group to its classes' students, after a
| preview, only adding. A new admission gets its class's groups on admission.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    // Last year, so a student enrolled in it is "continuing".
    $this->lastYear = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->two = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);
    $this->three = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'III', 'name' => 'Class III', 'sequence' => 30]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']);
    $this->actingAs($this->admin);

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->service = app(FeeGroupService::class);

    // Quarterly on the 10th: Apr, Jul, Oct, Jan. One time on 10 April.
    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10', graceDays: 7);
    $this->once = $this->fees->savePlan(['code' => 'ONE', 'name' => 'One time', 'cycle' => FeePlan::ONE_TIME]);
    $this->fees->generateInstalments($this->once, $this->session, '2026-04-10', graceDays: 7);

    $this->tuition = $this->fees->saveHead(['code' => 'TUITION_FEE', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 27600, 'fee_plan_id' => $this->quarterly->id]);
    $this->admission = $this->fees->saveHead(['code' => 'ADMISSION_FEE', 'name' => 'Admission Fee', 'kind_code' => 'ADMISSION', 'charge_once' => true, 'amount' => 4500, 'fee_plan_id' => $this->once->id]);
    $this->transport = $this->fees->saveHead(['code' => 'TRANSPORT_FEE', 'name' => 'Transport Fee', 'kind_code' => 'TRANSPORT', 'amount' => 9600, 'fee_plan_id' => $this->quarterly->id]);

    $this->travelTo('2026-04-05 10:00:00');
});

/** A student in a class this session; `$continuing` puts them on last year's roll too. */
function cgStudent(SchoolClass $class, string $first, bool $continuing = true, string $admittedOn = '2024-04-02'): Student
{
    $student = Student::factory()->admittedOn($continuing ? $admittedOn : '2026-03-20')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    if ($continuing) {
        Enrollment::create([
            'school_id' => test()->school->id, 'academic_session_id' => test()->lastYear->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
        ]);
    }

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

/** "CLASS I FEE": Tuition ₹27,600 (quarterly) and Admission ₹4,500 (new admissions, one time), for Class I. */
function cgClassOneGroup(): FeeGroup
{
    $group = test()->service->saveGroup(['name' => 'CLASS I FEE']);
    test()->service->setGroupHead($group, test()->tuition->id, '27600');
    test()->service->setGroupHead($group, test()->admission->id, '4500');
    test()->service->setClasses($group, [test()->one->id]);

    return $group;
}

function cgRefusal(callable $call): DomainRefusal
{
    try {
        $call();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected a refusal.');
}

/** @return array<string, float> head code => gross billed this session */
function cgBilled(Student $student): array
{
    return FeeDemand::query()
        ->where('student_id', $student->id)
        ->where('status', '!=', FeeDemand::CANCELLED)
        ->with('head')
        ->get()
        ->groupBy(fn (FeeDemand $d) => $d->head->code)
        ->map(fn ($rows) => (float) $rows->sum('gross_amount'))
        ->sortKeys()
        ->all();
}

// ------------------------------------------------------------- fee heads

it('refuses a second active head with the same name, whatever the case or spaces', function () {
    $refusal = cgRefusal(fn () => $this->fees->saveHead(['code' => 'TUI2', 'name' => '  tuition   FEE ', 'kind_code' => 'TUITION']));

    expect($refusal->field)->toBe('code')
        ->and($refusal->getMessage())->toContain('“Tuition Fee” is already on the list');

    // Saved names lose their extra spaces, and the import's matcher agrees.
    $computer = $this->fees->saveHead(['code' => 'CMP', 'name' => ' Computer   Fee ', 'kind_code' => 'OTHER']);

    expect($computer->name)->toBe('Computer Fee')
        ->and(FeeHead::matchName('COMPUTER  fee'))->toBe(FeeHead::matchName($computer->name));

    // A removed head frees its name.
    $computer->update(['is_active' => false]);
    $again = $this->fees->saveHead(['code' => 'COMP2', 'name' => 'computer fee', 'kind_code' => 'OTHER']);

    expect($again->is_active)->toBeTrue();
});

it('keeps who pays when the amount changes, and follows the kind only for a new head', function () {
    expect($this->admission->applies_to)->toBe(FeeHead::FOR_NEW_ADMISSIONS)
        ->and($this->tuition->applies_to)->toBe(FeeHead::FOR_EVERYONE);

    $this->fees->saveHead(['code' => 'TUITION_FEE', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'applies_to_code' => 'CONTINUING'], $this->tuition);
    $this->fees->saveHead(['code' => 'TUITION_FEE', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 30000], $this->tuition->refresh());

    expect($this->tuition->refresh()->applies_to)->toBe(FeeHead::FOR_CONTINUING)
        ->and((float) $this->tuition->amount)->toBe(30000.0);
});

it('locks a billed head\'s plan but lets its name change', function () {
    $student = cgStudent($this->one, 'Asha');
    $this->service->syncGroup($this->session, cgClassOneGroup()->id, [$student->id], [$student->id]);

    expect($this->tuition->refresh()->isBilled())->toBeTrue()
        ->and($this->transport->isBilled())->toBeFalse();

    $refusal = cgRefusal(fn () => $this->fees->saveHead([
        'code' => 'TUITION_FEE', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'fee_plan_id' => $this->once->id,
    ], $this->tuition));

    expect($refusal->field)->toBe('fee_plan_id')
        ->and($refusal->getMessage())->toContain('Tuition Fee, so its instalment plan cannot change. Its name can.');

    $renamed = $this->fees->saveHead(['code' => 'TUITION_FEE', 'name' => 'Tuition', 'kind_code' => 'TUITION'], $this->tuition->refresh());

    expect($renamed->name)->toBe('Tuition')
        ->and($renamed->fee_plan_id)->toBe($this->quarterly->id)
        ->and(FeeDemand::where('student_id', $student->id)->first()->head->name)->toBe('Tuition');

    // An unbilled head's plan still moves.
    $this->fees->saveHead(['code' => 'TRANSPORT_FEE', 'name' => 'Transport Fee', 'kind_code' => 'TRANSPORT', 'fee_plan_id' => $this->once->id], $this->transport);
    expect($this->transport->refresh()->fee_plan_id)->toBe($this->once->id);
});

// ------------------------------------------------------------ group classes

it('links a group to one or several classes, lists them, and unlinks', function () {
    $group = $this->service->saveGroup(['name' => 'CLASS (II-III) FEE']);
    $this->service->setGroupHead($group, $this->tuition->id, '30000');

    $this->service->setClasses($group, [$this->three->id, (string) $this->two->id, $this->two->id]);

    expect($this->service->groups($this->session)->firstWhere('id', $group->id)['classes'])->toBe([
        ['id' => $this->two->id, 'name' => 'Class II'],
        ['id' => $this->three->id, 'name' => 'Class III'],
    ]);

    $this->service->setClasses($group, [$this->three->id]);
    expect(FeeGroupClass::where('fee_group_id', $group->id)->pluck('school_class_id')->all())->toBe([$this->three->id]);

    $this->service->setClasses($group, []);
    expect(FeeGroupClass::where('fee_group_id', $group->id)->count())->toBe(0)
        ->and($this->service->groups($this->session)->firstWhere('id', $group->id)['classes'])->toBe([]);
});

it('refuses a class that would get the same head from two groups, naming class, head and group', function () {
    cgClassOneGroup();

    $bus = $this->service->saveGroup(['name' => 'BUS ROUTE 1']);
    $this->service->setGroupHead($bus, $this->transport->id);

    // A different head: Class I may be in both.
    $this->service->setClasses($bus, [$this->one->id]);

    $other = $this->service->saveGroup(['name' => 'JUNIOR FEE']);
    $this->service->setGroupHead($other, $this->tuition->id, '25000');

    $refusal = cgRefusal(fn () => $this->service->setClasses($other, [$this->two->id, $this->one->id]));

    expect($refusal->field)->toBe('classes')
        ->and($refusal->getMessage())->toBe('Class I already gets Tuition Fee from "CLASS I FEE". Take Class I out of that group first, or take Tuition Fee out of one of the two groups.')
        ->and(FeeGroupClass::where('fee_group_id', $other->id)->count())->toBe(0);

    // Nor can the head be added to a group whose class already gets it.
    $refusal = cgRefusal(fn () => $this->service->setGroupHead($bus, $this->tuition->id, '1000'));
    expect($refusal->getMessage())->toContain('Class I already gets Tuition Fee from "CLASS I FEE"');

    // A retired group no longer counts.
    $this->service->deleteGroup(FeeGroup::where('name', 'CLASS I FEE')->first());
    $this->service->setClasses($other, [$this->one->id]);
    expect(FeeGroupClass::where('fee_group_id', $other->id)->count())->toBe(1);
});

it('refuses another school\'s class, and never shows one school\'s links to another', function () {
    $group = cgClassOneGroup();

    $elsewhere = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirClass = SchoolClass::create(['school_id' => $elsewhere->id, 'code' => 'I', 'name' => 'Their Class I', 'sequence' => 10]);

    $refusal = cgRefusal(fn () => $this->service->setClasses($group, [$this->one->id, $theirClass->id]));
    expect($refusal->getMessage())->toBe('That class is not in this school. Reload the page and pick again.');

    // scope-exempt: the test reads the other school's rows on purpose.
    $theirGroup = FeeGroup::withoutGlobalScopes()->create(['school_id' => $elsewhere->id, 'name' => 'THEIR FEE', 'is_active' => true, 'sort_order' => 1]);
    FeeGroupClass::withoutGlobalScopes()->create(['school_id' => $elsewhere->id, 'fee_group_id' => $theirGroup->id, 'school_class_id' => $theirClass->id]);

    expect($this->service->groups($this->session)->pluck('name')->all())->toBe(['CLASS I FEE'])
        ->and($this->service->classPreview($this->session)['rows'])->toHaveCount(1);
});

// ----------------------------------------------------------- class assign

it('previews a class: students, new admissions, each one\'s year, and who already has it', function () {
    $group = cgClassOneGroup();
    $asha = cgStudent($this->one, 'Asha');
    cgStudent($this->one, 'Bela');
    cgStudent($this->one, 'Charu', continuing: false);
    cgStudent($this->two, 'Dev');

    $preview = $this->service->classPreview($this->session);

    expect($preview['rows'])->toHaveCount(1)
        ->and($preview['rows'][0])->toMatchArray([
            'group_id' => $group->id, 'group' => 'CLASS I FEE', 'class' => 'Class I', 'ready' => true,
            'students' => 3, 'has_it' => 0, 'to_give' => 3, 'new_admissions' => 1,
            'each_continuing' => 27600.0, 'each_new' => 32100.0,
            'total' => 27600.0 * 3 + 4500.0,
            'skipped' => [],
        ])
        ->and($preview['to_give'])->toBe(3)
        ->and($preview['closed'])->toBeFalse();

    $this->service->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);

    expect($this->service->classPreview($this->session, $this->one->id)['rows'][0])->toMatchArray(['has_it' => 1, 'to_give' => 2])
        ->and($this->service->classPreview($this->session, $this->two->id)['rows'])->toBe([]);
});

it('gives class fees to all students once: admission fee to the new admission only, and a second run changes nothing', function () {
    $group = cgClassOneGroup();
    $asha = cgStudent($this->one, 'Asha');
    $charu = cgStudent($this->one, 'Charu', continuing: false);
    $dev = cgStudent($this->two, 'Dev');

    $done = $this->service->assignClasses($this->session);

    expect($done)->toMatchArray(['added' => 2, 'groups' => 1, 'not_ready' => [], 'refused' => []])
        ->and(cgBilled($asha))->toBe(['TUITION_FEE' => 27600.0])
        ->and(cgBilled($charu))->toBe(['ADMISSION_FEE' => 4500.0, 'TUITION_FEE' => 27600.0])
        ->and(cgBilled($dev))->toBe([])
        ->and(FeeDemand::where('student_id', $asha->id)->count())->toBe(4)
        ->and(FeeAssignment::where('fee_group_id', $group->id)->pluck('student_id')->unique()->count())->toBe(2);

    $demands = FeeDemand::count();
    $again = $this->service->assignClasses($this->session);

    expect($again['added'])->toBe(0)
        ->and(FeeDemand::count())->toBe($demands)
        ->and($this->service->classPreview($this->session)['to_give'])->toBe(0);
});

it('bills a student who joins mid-year from the instalment they join in', function () {
    cgClassOneGroup();
    $this->travelTo('2026-09-15 10:00:00');

    $late = cgStudent($this->one, 'Esha', continuing: false);
    $late->update(['admission_date' => '2026-09-10']);

    $this->service->assignClasses($this->session);

    // Joined in the July quarter: July, October and January, and the
    // admission fee - never the April quarter behind them.
    expect(FeeDemand::where('student_id', $late->id)->where('fee_head_id', $this->tuition->id)->count())->toBeLessThan(4)
        ->and(cgBilled($late)['ADMISSION_FEE'])->toBe(4500.0);
});

it('skips a head a student has from elsewhere, says so in the preview, and gives the rest', function () {
    $group = cgClassOneGroup();
    $this->service->setGroupHead($group, $this->transport->id, '9600');

    $asha = cgStudent($this->one, 'Asha');

    // Transport given on its own group, by ticks, before.
    $bus = $this->service->saveGroup(['name' => 'BUS ROUTE 1']);
    $this->service->setGroupHead($bus, $this->transport->id, '12000');
    $this->service->syncGroup($this->session, $bus->id, [$asha->id], [$asha->id]);

    $row = $this->service->classPreview($this->session)['rows'][0];

    expect($row['to_give'])->toBe(1)
        ->and($row['skipped'])->toBe([['student' => 'Asha Test', 'reason' => 'Already has Transport Fee from BUS ROUTE 1.']]);

    $done = $this->service->assignClasses($this->session);

    expect($done['added'])->toBe(1)
        ->and($done['refused'])->toBe([['student' => 'Asha Test', 'reason' => 'Already has Transport Fee from BUS ROUTE 1.']])
        ->and(cgBilled($asha))->toBe(['TRANSPORT_FEE' => 12000.0, 'TUITION_FEE' => 27600.0]);
});

it('passes over a group that is not ready and names it; refuses a closed session', function () {
    $group = $this->service->saveGroup(['name' => 'CLASS II FEE']);
    $this->service->setClasses($group, [$this->two->id]);
    cgStudent($this->two, 'Dev');

    $preview = $this->service->classPreview($this->session);

    expect($preview['rows'][0])->toMatchArray(['ready' => false, 'not_ready_reason' => 'No heads in this group yet', 'to_give' => 0, 'total' => 0.0]);

    $done = $this->service->assignClasses($this->session);
    expect($done['added'])->toBe(0)
        ->and($done['not_ready'])->toBe(['CLASS II FEE (Class II): no heads in this group yet']);

    $this->session->update(['is_locked' => true, 'closed_at' => now()]);

    expect(cgRefusal(fn () => $this->service->assignClasses($this->session->refresh()))->getMessage())
        ->toBe('The 2026-27 session is closed. Its fee assignments no longer change.');
});

it('still gives a group with no class by ticks, as before', function () {
    $bus = $this->service->saveGroup(['name' => 'BUS ROUTE 1']);
    $this->service->setGroupHead($bus, $this->transport->id);
    $asha = cgStudent($this->one, 'Asha');

    expect($this->service->assignClasses($this->session)['added'])->toBe(0);

    $done = $this->service->syncGroup($this->session, $bus->id, [$asha->id], [$asha->id]);
    expect($done['added'])->toBe(1)
        ->and(cgBilled($asha))->toBe(['TRANSPORT_FEE' => 9600.0]);
});

// ----------------------------------------------------------- new admission

function cgAdmit(SchoolClass $class, string $first): Student
{
    static $n = 0;
    $n++;
    $mobile = '98043491'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);

    return app(StudentService::class)->admit([
        'admission_date' => '2026-04-05', 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id,
        'first_name' => $first, 'last_name' => 'Test', 'dob' => '2019-06-26', 'gender' => 'F',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Father of '.$first, 'father_mobile' => $mobile,
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Father of '.$first, 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $mobile,
        'status' => 'ACTIVE',
    ], test()->admin->id);
}

it('gives a new admission its class\'s groups at once, and nothing for a class with no group', function () {
    cgClassOneGroup();

    $new = cgAdmit($this->one, 'Farah');
    $other = cgAdmit($this->two, 'Gita');

    expect(cgBilled($new))->toBe(['ADMISSION_FEE' => 4500.0, 'TUITION_FEE' => 27600.0])
        ->and(cgBilled($other))->toBe([]);
});

it('gives a student moved into a linked class that class\'s group, taking nothing off', function () {
    $two = $this->service->saveGroup(['name' => 'CLASS II FEE']);
    $this->service->setGroupHead($two, $this->transport->id, '9600');
    $this->service->setClasses($two, [$this->two->id]);
    cgClassOneGroup();

    $student = cgAdmit($this->one, 'Hema');
    expect(cgBilled($student))->toBe(['ADMISSION_FEE' => 4500.0, 'TUITION_FEE' => 27600.0]);

    $students = app(StudentService::class);
    $students->update($student, array_merge($students->formData($student), ['school_class_id' => $this->two->id]), $this->admin->id);

    expect(cgBilled($student))->toBe(['ADMISSION_FEE' => 4500.0, 'TRANSPORT_FEE' => 9600.0, 'TUITION_FEE' => 27600.0]);

    // Saved again in the same class: nothing more.
    $count = FeeDemand::count();
    $students->update($student->refresh(), $students->formData($student), $this->admin->id);
    expect(FeeDemand::count())->toBe($count);
});

it('still admits when the class\'s group is not ready', function () {
    $group = $this->service->saveGroup(['name' => 'CLASS III FEE']);
    $this->service->setClasses($group, [$this->three->id]);

    $student = cgAdmit($this->three, 'Ira');

    expect($student->exists)->toBeTrue()
        ->and(cgBilled($student))->toBe([]);
});

// ------------------------------------------------------------ the screen

it('edits a head\'s plan, who pays and name in its drawer, and shows a billed plan locked', function () {
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $this->transport->id)
        ->assertSet('open', true)
        ->assertSeeHtml('dusk="head-plan"')
        ->assertSeeHtml('dusk="head-who-pays"')
        ->assertDontSeeHtml('dusk="head-plan-locked"')
        ->set('form.plan', (string) $this->once->id)
        ->set('form.applies_to_code', 'CONTINUING')
        ->set('form.name', 'Bus Fee')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('fee-setup-changed')
        ->assertDispatched('toast', variant: 'success')
        // The same name on another head is refused under the name.
        ->call('openHead', $this->admission->id)
        ->set('form.name', 'bus  FEE')
        ->call('save')
        ->assertHasErrors('form.name')
        ->assertSet('open', true);

    expect($this->transport->refresh())
        ->fee_plan_id->toBe($this->once->id)
        ->applies_to->toBe(FeeHead::FOR_CONTINUING)
        ->name->toBe('Bus Fee')
        ->and($this->admission->refresh()->name)->toBe('Admission Fee');

    $student = cgStudent($this->one, 'Asha');
    $this->service->syncGroup($this->session, cgClassOneGroup()->id, [$student->id], [$student->id]);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $this->transport->id)
        ->assertDontSeeHtml('dusk="head-plan-locked"')
        ->call('openHead', $this->tuition->id)
        ->assertSeeHtml('dusk="head-plan-locked"')
        ->set('form.plan', (string) $this->once->id)
        ->call('save')
        ->assertHasErrors('form.plan');

    expect($this->tuition->refresh()->fee_plan_id)->toBe($this->quarterly->id);
});

it('adds a head with its plan and who pays, and refuses the same name again', function () {
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Computer Fee')
        ->set('form.kind_code', 'ADMISSION')
        ->assertSet('form.applies_to_code', 'NEW')
        ->set('form.kind_code', 'OTHER')
        ->assertSet('form.applies_to_code', 'ALL')
        ->set('form.plan', (string) $this->quarterly->id)
        ->set('form.applies_to_code', 'CONTINUING')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->call('openHead')
        ->set('form.name', 'computer  fee')
        ->set('form.kind_code', 'OTHER')
        ->set('form.plan', (string) $this->quarterly->id)
        ->call('save')
        ->assertHasErrors('form.name');

    expect(FeeHead::where('name', 'Computer Fee')->first())
        ->fee_plan_id->toBe($this->quarterly->id)
        ->applies_to->toBe(FeeHead::FOR_CONTINUING)
        ->and(FeeHead::query()->where('name', 'like', '%omputer%')->count())->toBe(1);
});

it('puts classes on the chart, refuses a double head under the group, and gives class fees from the drawer', function () {
    $tick = $this->service->saveGroup(['name' => 'CLASS I FEE']);
    $this->service->setGroupHead($tick, $this->tuition->id, '27600');
    $junior = $this->service->saveGroup(['name' => 'JUNIOR FEE']);
    $this->service->setGroupHead($junior, $this->tuition->id, '20000');
    $this->service->setClasses($junior, [$this->two->id]);

    // A class never gets one head from two groups - the service says so.
    $refusal = cgRefusal(fn () => $this->service->setClasses($tick, [$this->two->id]));
    expect($refusal->field)->toBe('classes')
        ->and($refusal->getMessage())->toContain('Class II already gets Tuition Fee from "JUNIOR FEE"')
        ->and($tick->classes()->count())->toBe(0);

    $asha = cgStudent($this->one, 'Asha');

    // "Add class" on the chart: a group of its own, linked, priced on the chart.
    Livewire::test(ClassFeeChart::class)
        ->assertSeeHtml('dusk="add-class-pick"')
        ->set('adding', [$this->one->id, $this->three->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'success');

    // "CLASS I FEE" (given by ticks) holds the name, whatever the case: the new one is numbered.
    $one = FeeGroup::where('name', 'Class I Fee 2')->firstOrFail();
    $this->service->setGroupHead($one, $this->tuition->id, '27600');

    expect(FeeGroupClass::where('fee_group_id', $one->id)->pluck('school_class_id')->all())->toBe([$this->one->id])
        ->and($tick->classes()->count())->toBe(0)
        ->and(FeeGroup::where('name', 'Class III Fee')->firstOrFail()->classes()->pluck('school_classes.id')->all())->toBe([$this->three->id]);

    Livewire::test(ClassFeeChart::class)->assertSeeHtml('dusk="open-class-fees"');

    Livewire::withQueryParams(['classes' => $this->one->id.','.$this->three->id])->test(GiveFees::class)
        ->assertSet('classId', $this->one->id)
        ->assertSee('Not given yet')
        ->call('tickAll')
        ->call('save')
        ->assertDispatched('toast', variant: 'success');

    expect(cgBilled($asha))->toBe(['TUITION_FEE' => 27600.0]);

    // An unbilled class comes off again with its ×.
    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->three->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'success');

    expect(FeeGroupClass::where('school_class_id', $this->three->id)->exists())->toBeFalse()
        ->and(FeeGroup::where('name', 'Class III Fee')->exists())->toBeFalse();
});

it('lets View see the chart but not add or take off classes or give fees', function () {
    $group = cgClassOneGroup();
    cgStudent($this->one, 'Asha');

    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), ['fees.setup'])), false);
    $permissions->setMany($role, ['fees.setup'], true);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)->test(ClassFeeChart::class)
        ->assertSee('Class I')
        ->assertSee('changing fees needs the Edit permission')
        ->assertDontSeeHtml('dusk="open-class-fees"')
        ->assertDontSeeHtml('dusk="add-class"')
        ->assertDontSeeHtml('dusk="add-class-pick"')
        ->set('adding', [$this->two->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'error')
        ->call('askRemoveClass', $this->one->id)
        ->assertSet('confirmingRemove', null)
        ->call('removeClass');

    $asha = Student::where('first_name', 'Asha')->firstOrFail();

    Livewire::actingAs($viewer)->withQueryParams(['classes' => (string) $this->one->id])->test(GiveFees::class)
        ->assertDontSeeHtml('dusk="save-ticks"')
        ->set('ticked', [$asha->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(FeeGroupClass::where('fee_group_id', $group->id)->pluck('school_class_id')->all())->toBe([$this->one->id])
        ->and(FeeGroup::count())->toBe(1)
        ->and(FeeAssignment::count())->toBe(0)
        ->and(FeeDemand::count())->toBe(0);
});
