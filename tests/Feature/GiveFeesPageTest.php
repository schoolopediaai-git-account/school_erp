<?php

use App\Livewire\Fees\GiveFees;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| "Assign fees to students" (owner, 2026-10-14; one class, one list, one
| Save since 2026-11-01): the tick says who has the fees, Save gives them to
| the newly ticked and takes them off the unticked - never off a student who
| has paid.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'St. Joseph First Step School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    FeeBillingRule::forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->two = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);

    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-10');
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $quarterly->id]);

    $this->group = gfLinked('Class I Fee', $this->one, 27600);
    $this->groupTwo = gfLinked('Class II Fee', $this->two, 30000);

    $this->travelTo('2026-09-01 10:00:00');
});

function gfLinked(string $name, SchoolClass $class, int $amount): FeeGroup
{
    $group = FeeGroup::query()->whereHas('classes', fn ($q) => $q->where('school_classes.id', $class->id))->first()
        ?? test()->groups->saveGroup(['name' => $name]);

    test()->groups->setGroupHead($group, test()->tuition->id, $amount);

    if (! FeeGroupClass::where('fee_group_id', $group->id)->where('school_class_id', $class->id)->exists()) {
        FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $class->id]);
    }

    return $group->fresh();
}

function gfStudent(SchoolClass $class, string $first, string $admitted = '2024-04-01', ?int $sectionId = null): Student
{
    $student = Student::factory()->admittedOn($admitted)->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $sectionId, 'status' => 'ACTIVE',
    ]);

    return $student;
}

function gfBilled(Student $student): float
{
    return (float) FeeDemand::where('student_id', $student->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount');
}

function gfHas(Student $student, FeeGroup $group): bool
{
    return FeeAssignment::where('student_id', $student->id)->where('fee_group_id', $group->id)->active()->exists();
}

function gfClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

function gfPage(?string $classes = null)
{
    return Livewire::withQueryParams(['classes' => $classes ?? (string) test()->one->id])->test(GiveFees::class);
}

it('is a page of its own behind fees.setup, and the chart links to it', function () {
    gfStudent($this->one, 'Asha');

    $this->get(route('fees.setup.give', ['classes' => $this->one->id]))
        ->assertOk()
        ->assertSee('Assign fees to students')
        ->assertSee('Back to Fee setup')
        ->assertSee('Asha Test');

    expect(route('fees.setup.give', absolute: false))->toBe('/fees/setup/give');

    $this->actingAs(gfClerk(['fees.collect']));
    $this->get(route('fees.setup.give', ['classes' => $this->one->id]))->assertForbidden();
    Livewire::test(GiveFees::class)->assertForbidden();
});

it('opens the first class the chart sent, with its fees and every student - ticked when they have the fees', function () {
    $asha = gfStudent($this->one, 'Asha');
    $bala = gfStudent($this->one, 'Bala');
    gfStudent($this->two, 'Ravi');
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id], $this->one->id);

    gfPage($this->one->id.','.$this->two->id)
        ->assertSet('classId', $this->one->id)
        ->assertSet('pickClass', (string) $this->one->id)
        ->assertSeeHtml('dusk="group-fees"')
        ->assertSee('Fees of Class I')
        ->assertSee('Tuition Fee ₹27,600 a year')
        ->assertSee('Asha Test')
        ->assertSee('Bala Test')
        ->assertDontSee('Ravi Test')
        ->assertSee('Has fees')
        ->assertSee('Billed ₹27,600 · Paid ₹0')
        ->assertSee('Not given yet')
        ->assertSee('Will be billed ₹27,600')
        ->assertSee('2 students · 1 has these fees')
        ->assertSeeHtml('dusk="tick-'.$asha->id.'"')
        ->assertSeeHtml('dusk="tick-'.$bala->id.'"')
        ->assertSet('ticked', [$asha->id])
        // One fee chart: no chart column.
        ->assertDontSeeHtml('dusk="chart-'.$asha->id.'"')
        ->assertSee('No changes yet.');
});

it('asks for a class first, and refuses one not on the fee chart', function () {
    Livewire::test(GiveFees::class)
        ->assertSeeHtml('dusk="give-pick-first"')
        ->assertSee('Pick a class to see its students');

    $three = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'III', 'name' => 'Class III', 'sequence' => 30]);

    foreach (['abc', (string) $three->id, '-1'] as $bad) {
        Livewire::withQueryParams(['classes' => $bad])->test(GiveFees::class)
            ->assertSet('classId', null)
            ->assertSeeHtml('dusk="give-problem"');
    }

    Livewire::withQueryParams(['classes' => [(string) $this->one->id]])->test(GiveFees::class)
        ->assertSet('classId', $this->one->id);
});

it('picks a class from the Class dropdown, and narrows it by section, category, house and name', function () {
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->two->sections()->attach([
        $a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    gfStudent($this->one, 'Asha');
    gfStudent($this->two, 'Ravi', '2024-04-01', $a->id);
    $sita = gfStudent($this->two, 'Sita', '2024-04-01', $b->id);
    $sita->update(['category_code' => 'OBC']);

    $page = gfPage()
        ->set('pickClass', (string) $this->two->id)
        ->assertSet('classId', $this->two->id)
        ->assertSee('Ravi Test')
        ->assertSee('Sita Test')
        ->assertDontSee('Asha Test')
        ->set('section', $a->id)
        ->assertSee('Ravi Test')
        ->assertDontSee('Sita Test')
        ->set('section', null)
        ->set('category', 'OBC')
        ->assertSee('Sita Test')
        ->assertDontSee('Ravi Test')
        ->set('category', '')
        ->set('search', 'Rav')
        ->assertSee('Ravi Test')
        ->assertDontSee('Sita Test');

    // A class not on the chart is refused, and the page stays as it was.
    $three = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'III', 'name' => 'Class III', 'sequence' => 30]);
    $page->set('pickClass', (string) $three->id)
        ->assertDispatched('toast', variant: 'error')
        ->assertSet('classId', $this->two->id)
        ->assertSet('pickClass', (string) $this->two->id);
});

it('gives the fees to the newly ticked and takes them off the unticked, in one Save', function () {
    $asha = gfStudent($this->one, 'Asha');
    $bala = gfStudent($this->one, 'Bala');
    $dev = gfStudent($this->one, 'Dev');
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id, $dev->id], $this->one->id);
    $devDemands = FeeDemand::where('student_id', $dev->id)->pluck('id')->all();

    $page = gfPage()
        ->assertSet('ticked', [$asha->id, $dev->id])
        // Bala ticked, Asha unticked, Dev left as he is.
        ->set('ticked', [(string) $bala->id, (string) $dev->id])
        ->assertSee('1 student gets the fees (₹27,600) · 1 student loses them')
        ->assertSeeHtml('dusk="will-give-'.$bala->id.'"')
        ->assertSeeHtml('dusk="will-take-'.$asha->id.'"')
        ->call('save')
        ->assertDispatched('toast', variant: 'success', message: 'Fees given to 1 student. Fees taken off 1 student. See them on Collect fees.');

    expect(gfHas($bala, $this->group))->toBeTrue()
        ->and(gfBilled($bala))->toBe(27600.0)
        ->and(gfHas($asha, $this->group))->toBeFalse()
        ->and(gfBilled($asha))->toBe(0.0)
        ->and(gfHas($dev, $this->group))->toBeTrue()
        ->and(FeeDemand::where('student_id', $dev->id)->where('status', '!=', FeeDemand::CANCELLED)->pluck('id')->all())->toBe($devDemands);

    // The ticks are read again; saving the list as it is changes nothing.
    expect(collect($page->get('ticked'))->map(fn ($id) => (int) $id)->sort()->values()->all())->toBe([$bala->id, $dev->id]);

    $counts = [FeeAssignment::count(), FeeDemand::count()];
    $page->call('save')->assertDispatched('toast', variant: 'info');
    expect([FeeAssignment::count(), FeeDemand::count()])->toBe($counts);
});

it('ticks everyone with the All box, and unticks everyone whose fees can come off', function () {
    $asha = gfStudent($this->one, 'Asha');
    $bala = gfStudent($this->one, 'Bala');
    $dev = gfStudent($this->one, 'Dev');
    $this->groups->giveToStudents($this->session, $this->group, [$dev->id], $this->one->id);

    $sorted = fn ($page) => collect($page->get('ticked'))->map(fn ($id) => (int) $id)->sort()->values()->all();

    $page = gfPage()->call('tickAll');
    expect($sorted($page))->toBe([$asha->id, $bala->id, $dev->id]);

    $page->call('tickAll');
    expect($sorted($page))->toBe([]);

    // Without Delete on Fee setup, Dev stays ticked.
    $this->actingAs(gfClerk(['fees.setup', 'fees.setup:add']));

    $page = gfPage()->call('tickAll');
    expect($sorted($page))->toBe([$asha->id, $bala->id, $dev->id]);

    $page->call('tickAll');
    expect($sorted($page))->toBe([$dev->id]);
});

it('never takes the fees off a student who has paid', function () {
    $asha = gfStudent($this->one, 'Asha');
    $chand = gfStudent($this->one, 'Chand');
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id, $chand->id], $this->one->id);
    app(FeeLedgerService::class)->payment(FeeDemand::where('student_id', $chand->id)->orderBy('instalment_seq')->first(), 500);
    $chandDemands = FeeDemand::where('student_id', $chand->id)->where('status', '!=', FeeDemand::CANCELLED)->pluck('id')->all();

    gfPage()
        ->assertSee('Paid some, so it cannot change here')
        // Both unticked; only Asha's untick counts.
        ->set('ticked', [])
        ->assertSee('1 student loses them')
        ->assertDontSeeHtml('dusk="will-take-'.$chand->id.'"')
        ->call('save')
        ->assertDispatched('toast', variant: 'success', message: 'Fees taken off 1 student. See them on Collect fees.');

    expect(gfHas($asha, $this->group))->toBeFalse()
        ->and(gfHas($chand, $this->group))->toBeTrue()
        ->and(FeeDemand::where('student_id', $chand->id)->where('status', '!=', FeeDemand::CANCELLED)->pluck('id')->all())->toBe($chandDemands);

    // Straight to the service: refused by name.
    $done = $this->groups->takeFromStudents($this->session, $this->group->id, [$chand->id], $this->one->id);

    expect($done['refused'])->toBe([['student' => 'Chand Test', 'reason' => 'Money has already been taken on Class I Fee, so it cannot be taken off here.']]);
});

it('bills a mid-session joiner by the school\'s setting, said above the list', function () {
    // Admitted on 5 August: the July-September quarter is theirs.
    $neha = gfStudent($this->one, 'Neha', '2026-08-05');

    gfPage()
        ->assertSee('A student who joined mid-session pays from the instalment they join in.')
        ->assertSeeHtml('dusk="joined-'.$neha->id.'"')
        ->assertSee('Will be billed ₹20,700')
        ->set('ticked', [$neha->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'success');

    expect(gfBilled($neha))->toBe(20700.0)
        ->and(FeeDemand::where('student_id', $neha->id)->count())->toBe(3);
});

it('needs Add to give and Delete to take off', function () {
    $bala = gfStudent($this->one, 'Bala');
    $asha = gfStudent($this->one, 'Asha');
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id], $this->one->id);

    // Looking only: no Save, boxes that cannot change, and Save refuses.
    $this->actingAs(gfClerk(['fees.setup']));

    gfPage()
        ->assertDontSeeHtml('dusk="save-ticks"')
        ->assertDontSeeHtml('dusk="tick-'.$bala->id.'"')
        ->set('ticked', [$asha->id, $bala->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(gfHas($bala, $this->group))->toBeFalse();

    // Add without Delete: gives, but an untick sent from the browser is refused.
    $this->actingAs(gfClerk(['fees.setup', 'fees.setup:add']));

    gfPage()->set('ticked', [])->call('save')->assertDispatched('toast', variant: 'error');
    expect(gfHas($asha, $this->group))->toBeTrue();

    gfPage()->set('ticked', [$asha->id, $bala->id])->call('save')->assertDispatched('toast', variant: 'success');
    expect(gfHas($bala, $this->group))->toBeTrue();
});

it('is read only in a closed session', function () {
    $bala = gfStudent($this->one, 'Bala');
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    gfPage()
        ->assertSeeHtml('dusk="give-closed"')
        ->assertSee('Not given yet')
        ->assertDontSeeHtml('dusk="tick-'.$bala->id.'"')
        ->assertDontSeeHtml('dusk="save-ticks"')
        ->set('ticked', [$bala->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error', message: 'This session is closed, so no fees can be given in it.');

    expect(FeeAssignment::count())->toBe(0);
});

it('never gives to a student of another class or another school', function () {
    $bala = gfStudent($this->one, 'Bala');
    $ravi = gfStudent($this->two, 'Ravi');

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $stranger = Student::factory()->admittedOn('2024-04-01')->create(['school_id' => $other->id, 'first_name' => 'Zed', 'last_name' => 'Other']);

    gfPage()
        ->assertDontSee('Ravi Test')
        ->assertDontSee('Zed Other')
        ->set('ticked', [$ravi->id, $stranger->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'info');

    // The service refuses them by name, even when sent straight to it.
    $done = $this->groups->giveToStudents($this->session, $this->group, [$ravi->id, $stranger->id, $bala->id], $this->one->id);

    expect($done['added'])->toBe(1)
        ->and(collect($done['refused'])->pluck('reason')->all())->toBe(['Not in Class I this session.'])
        ->and(gfHas($ravi, $this->group))->toBeFalse()
        ->and(FeeAssignment::withoutGlobalScopes()->where('student_id', $stranger->id)->exists())->toBeFalse() // scope-exempt: proving the other school got nothing
        ->and(gfHas($bala, $this->group))->toBeTrue();
});

it('says what to do when the class has nothing for a student any more (owner, 2026-11-01)', function () {
    $asha = gfStudent($this->one, 'Asha');
    // The class's tuition came off the chart: its group holds nothing now.
    $this->groups->removeGroupHead($this->group, $this->tuition->id);

    gfPage()
        ->assertSee('Nothing to give')
        ->assertSee('This class has no fees on the fee chart yet. Type them on Fee setup first.')
        ->assertSee('No fees typed on the chart yet')
        ->assertDontSeeHtml('dusk="tick-'.$asha->id.'"');
});
