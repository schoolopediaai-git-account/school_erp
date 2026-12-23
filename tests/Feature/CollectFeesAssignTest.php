<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeGroupClass;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Collect fees: a student with no fees this session is tagged "No fees" on
| the list, and "Assign fees" gives them their class's fee groups from Fee
| setup right there (owner, 2026-10-16).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    FeeBillingRule::forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->two = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);

    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-10');
    $tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 27600, 'fee_plan_id' => $quarterly->id]);

    // Class I has a fee group on Fee setup; Class II has none.
    $this->group = $this->groups->saveGroup(['name' => 'Class I Fee']);
    $this->groups->setGroupHead($this->group, $tuition->id, 27600);
    FeeGroupClass::create(['fee_group_id' => $this->group->id, 'school_class_id' => $this->one->id]);

    $this->travelTo('2026-04-05 10:00:00');
});

function cfaStudent(SchoolClass $class, string $first): Student
{
    $student = Student::factory()->admittedOn('2024-04-01')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

function cfaHasFees(Student $student): bool
{
    return FeeAssignment::where('student_id', $student->id)->active()->exists();
}

function cfaClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

it('tags a student with no fees and offers Assign fees in place of Collect', function () {
    $asha = cfaStudent($this->one, 'Asha');
    $bala = cfaStudent($this->one, 'Bala');
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id], $this->one->id);

    Livewire::test(CollectFees::class)
        ->assertSeeHtml('dusk="assign-fees-'.$bala->id.'"')
        ->assertDontSeeHtml('dusk="assign-fees-'.$asha->id.'"')
        ->assertSeeHtml('dusk="no-fees-badge"')
        ->assertViewHas('unassigned', [$bala->id]);
});

it('asks first, naming the class and its fee group, then gives the fees and opens Collect', function () {
    $bala = cfaStudent($this->one, 'Bala');

    $page = Livewire::test(CollectFees::class)
        ->call('askAssign', $bala->id)
        ->assertSet('assignConfirm', $bala->id)
        ->assertSee('Class I Fee');

    expect(cfaHasFees($bala))->toBeFalse();

    $page->call('confirmAssign')
        ->assertSet('assignConfirm', null)
        ->assertSet('studentId', $bala->id)
        ->assertSet('panel', 'collect')
        ->assertViewHas('unassigned', []);

    expect(cfaHasFees($bala))->toBeTrue()
        ->and((float) FeeDemand::where('student_id', $bala->id)->sum('gross_amount'))->toBe(27600.0);
});

it('Cancel gives nothing', function () {
    $bala = cfaStudent($this->one, 'Bala');

    Livewire::test(CollectFees::class)
        ->call('askAssign', $bala->id)
        ->call('cancelAssign')
        ->assertSet('assignConfirm', null);

    expect(cfaHasFees($bala))->toBeFalse();
});

it('says so when the class has no fee group on Fee setup', function () {
    $chirag = cfaStudent($this->two, 'Chirag');

    Livewire::test(CollectFees::class)
        ->call('askAssign', $chirag->id)
        ->assertSee('has no fee group on Fee setup yet')
        ->call('confirmAssign')
        ->assertSet('studentId', null);

    expect(cfaHasFees($chirag))->toBeFalse();
});

it('shows the tag but not the button to a cashier who may not change Fee setup', function () {
    $bala = cfaStudent($this->one, 'Bala');
    $this->actingAs(cfaClerk(['fees.collect', 'fees.collect:add']));

    Livewire::test(CollectFees::class)
        ->assertSeeHtml('dusk="no-fees-badge"')
        ->assertDontSeeHtml('dusk="assign-fees-'.$bala->id.'"')
        ->call('askAssign', $bala->id)
        ->assertSet('assignConfirm', null)
        ->assertDispatched('toast');

    expect(cfaHasFees($bala))->toBeFalse();
});
