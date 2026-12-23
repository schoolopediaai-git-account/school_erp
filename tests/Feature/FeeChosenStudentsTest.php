<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\FeeHeadDrawer;
use App\Livewire\Fees\PickedHeads;
use App\Livewire\Fees\PickHeadStudents;
use App\Livewire\Fees\TickGroups;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Who pays: "Assign to students" (code CHOSEN; owner, 2026-10-13). A head such
| as the bus fee is never given by class - not by "Give class fees", not on
| admission, not by the fee sheet - only to the students picked in the "Pick
| students" drawer under the class fee chart in Fee setup, which opens at once when
| the option is chosen.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->two = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->heads = app(HeadAssignmentService::class);
    $this->ledger = app(FeeLedgerService::class);

    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10', graceDays: 7);

    $this->tuition = $this->fees->saveHead(['code' => 'TUITION_FEE', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 24000, 'fee_plan_id' => $this->quarterly->id]);
    $this->bus = $this->fees->saveHead(['code' => 'BUS_FEE', 'name' => 'Bus Fee', 'kind_code' => 'TRANSPORT', 'amount' => 8000, 'fee_plan_id' => $this->quarterly->id]);

    $this->travelTo('2026-04-05 10:00:00');
});

function chStudent(SchoolClass $class, string $first): Student
{
    $student = Student::factory()->admittedOn('2024-04-02')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

function chChosen(FeeHead $head): FeeHead
{
    return test()->fees->saveHead([
        'code' => $head->code, 'name' => $head->name, 'kind_code' => $head->kind_code, 'applies_to_code' => FeeHead::FOR_CHOSEN,
    ], $head);
}

function chRefusal(callable $call): DomainRefusal
{
    try {
        $call();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected a refusal.');
}

function chHas(Student $student, FeeHead $head): bool
{
    return FeeDemand::query()->where('student_id', $student->id)->where('fee_head_id', $head->id)
        ->where('status', '!=', FeeDemand::CANCELLED)->exists();
}

function chUserWith(array $abilities): User
{
    $role = Role::where('code', 'clerk')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), $abilities)), false);
    $permissions->setMany($role, $abilities, true);

    return User::factory()->create(['role_id' => $role->id]);
}

// ------------------------------------------------------------ the option

it('lists "Assign to students" from the lookup, last, mapped to CHOSEN', function () {
    $lookups = app(LookupCatalogue::class);

    expect($lookups->options('fee_applies_to'))->toBe([
        'ALL' => 'Every student',
        'NEW' => 'New admissions only',
        'CONTINUING' => 'Continuing students only',
        'CHOSEN' => 'Assign to students',
    ])->and($lookups->mapsTo('fee_applies_to', 'CHOSEN'))->toBe(FeeHead::FOR_CHOSEN);

    // Offered in the head drawer's Who pays (the Fee setup tab of that name is hidden since 2026-10-14).
    Livewire::test(FeeHeadDrawer::class)->call('openHead')->assertSee('Assign to students');
});

it('switches a head to Assign to students, which still bills whoever is picked', function () {
    $bus = chChosen($this->bus);

    expect($bus->applies_to)->toBe(FeeHead::FOR_CHOSEN)
        ->and($bus->isForChosen())->toBeTrue()
        ->and($bus->appliesTo(true))->toBeTrue()
        ->and($bus->appliesTo(false))->toBeTrue();
});

it('opens Pick students at once when Assign to students is chosen in the head drawer', function () {
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $this->bus->id)
        ->assertSet('open', true)
        ->set('form.applies_to_code', 'CHOSEN')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('fee-setup-changed')
        ->assertDispatched('open-pick-students', id: $this->bus->id);

    expect($this->bus->refresh()->applies_to)->toBe(FeeHead::FOR_CHOSEN);
});

it('opens the Pick students drawer from the strip under the chart, and shows the count after', function () {
    $asha = chStudent($this->one, 'Asha');
    chChosen($this->bus);

    // The strip under the chart answers open-pick-students with the drawer.
    $setup = Livewire::test(PickedHeads::class)
        ->assertSeeHtml('dusk="picked-head-'.$this->bus->id.'"')
        ->call('openPickStudents', $this->bus->id)
        ->assertSet('pickingHead', $this->bus->id)
        ->assertSeeHtml('dusk="pick-head-name"')
        ->assertSee('1 · Pick the class and section')
        ->assertSee('Pick students (0)');

    $this->heads->sync($this->session, $this->bus->id, [$asha->id], [$asha->id]);

    $setup->call('closePickStudents')
        ->assertSet('pickingHead', null)
        ->assertSee('Pick students (1)');

    // Closed without saving, the head simply stays on Assign to students.
    expect($this->bus->refresh()->applies_to)->toBe(FeeHead::FOR_CHOSEN);
});

it('opens Pick students straight after adding a head that is Assign to students', function () {
    $drawer = Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Hostel Fee')
        ->set('form.kind_code', 'OTHER')
        ->set('form.amount', '12000')
        ->set('form.plan', (string) $this->quarterly->id)
        ->set('form.applies_to_code', 'CHOSEN')
        ->call('save')
        ->assertHasNoErrors();

    $hostel = FeeHead::where('name', 'Hostel Fee')->firstOrFail();

    $drawer->assertDispatched('open-pick-students', id: $hostel->id);

    expect($hostel->applies_to)->toBe(FeeHead::FOR_CHOSEN)
        ->and((float) $hostel->amount)->toBe(12000.0)
        ->and($hostel->fee_plan_id)->toBe($this->quarterly->id);

    Livewire::test(PickedHeads::class)
        ->call('openPickStudents', $hostel->id)
        ->assertSet('pickingHead', $hostel->id)
        ->assertSeeHtml('dusk="pick-head-name"');

    // A head paid by everybody opens no Pick students drawer.
    Livewire::test(PickedHeads::class)
        ->call('openPickStudents', $this->tuition->id)
        ->assertSet('pickingHead', null);
});

// ------------------------------------------------------- never by class

it('refuses switching to Assign to students while the head sits in a class-linked group', function () {
    $group = $this->groups->saveGroup(['name' => 'CLASS I FEE']);
    $this->groups->setGroupHead($group, $this->bus->id, '8000');
    $this->groups->setClasses($group, [$this->one->id]);

    $refusal = chRefusal(fn () => chChosen($this->bus));

    expect($refusal->field)->toBe('applies_to_code')
        ->and($refusal->getMessage())->toBe('Bus Fee is in the fee group "CLASS I FEE", which is given by class. Take Bus Fee out of that group first (type 0 for it on the class fee chart and save), then choose "Assign to students".')
        ->and($this->bus->refresh()->applies_to)->toBe(FeeHead::FOR_EVERYONE);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $this->bus->id)
        ->set('form.applies_to_code', 'CHOSEN')
        ->call('save')
        ->assertHasErrors('form.applies_to_code')
        ->assertSet('open', true)
        ->assertNotDispatched('open-pick-students');

    expect($this->bus->refresh()->applies_to)->toBe(FeeHead::FOR_EVERYONE);

    // In a group with no class, it may be switched.
    $this->groups->setClasses($group, []);
    expect(chChosen($this->bus->refresh())->applies_to)->toBe(FeeHead::FOR_CHOSEN);
});

it('refuses a chosen-students head in a class-linked group, and linking a class to a group that holds one', function () {
    chChosen($this->bus);

    $linked = $this->groups->saveGroup(['name' => 'CLASS I FEE']);
    $this->groups->setGroupHead($linked, $this->tuition->id, '24000');
    $this->groups->setClasses($linked, [$this->one->id]);

    $refusal = chRefusal(fn () => $this->groups->setGroupHead($linked, $this->bus->id, '8000'));
    expect($refusal->getMessage())->toBe('Bus Fee is given only to students picked by hand (Who pays: Assign to students), so it cannot go in "CLASS I FEE", which is given by class. Use Pick students under the class fee chart instead.');

    // A group with no class may hold it - it is given by ticks, as before.
    $loose = $this->groups->saveGroup(['name' => 'BUS ROUTE 1']);
    $this->groups->setGroupHead($loose, $this->bus->id, '8000');

    $refusal = chRefusal(fn () => $this->groups->setClasses($loose, [$this->two->id]));
    expect($refusal->field)->toBe('classes')
        ->and($refusal->getMessage())->toBe('"BUS ROUTE 1" has Bus Fee, which is given only to students picked by hand (Who pays: Assign to students), so this group cannot be given by class. Take Bus Fee out of the group first, then use Pick students under the class fee chart.')
        ->and($loose->classes()->count())->toBe(0);

    // The screen cannot reach a class-linked group at all: groups given by
    // ticks ignore it, and nothing is written.
    Livewire::test(TickGroups::class)
        ->assertDontSee('CLASS I FEE')
        ->set('adding.'.$linked->id.'.head', (string) $this->bus->id)
        ->set('adding.'.$linked->id.'.amount', '8000')
        ->call('addGroupHead', $linked->id);

    expect($linked->heads()->where('fee_heads.id', $this->bus->id)->exists())->toBeFalse()
        ->and($linked->heads()->count())->toBe(1);
});

it('never gives it by class: Give class fees and a new admission skip it, even on an old row', function () {
    $group = $this->groups->saveGroup(['name' => 'CLASS I FEE']);
    $this->groups->setGroupHead($group, $this->tuition->id, '24000');
    $this->groups->setClasses($group, [$this->one->id]);

    $asha = chStudent($this->one, 'Asha');

    chChosen($this->bus);

    $this->groups->assignClasses($this->session);
    expect(chHas($asha, $this->tuition))->toBeTrue()->and(chHas($asha, $this->bus))->toBeFalse();

    // A row written before the rule: the group holding it is passed over whole.
    FeeGroup::find($group->id)->heads()->attach($this->bus->id, ['amount' => 8000, 'sort_order' => 9, 'school_id' => $this->school->id]);
    $bala = chStudent($this->one, 'Bala');

    $preview = $this->groups->classPreview($this->session);
    expect($preview['rows'][0]['ready'])->toBeFalse()
        ->and($preview['rows'][0]['not_ready_reason'])->toContain('Bus Fee is given only to students picked by hand');

    $done = $this->groups->assignClasses($this->session);
    expect($done['added'])->toBe(0)->and($done['not_ready'])->toHaveCount(1);

    $this->groups->giveClassGroups($bala, $this->session);
    expect(chHas($bala, $this->bus))->toBeFalse()->and(chHas($bala, $this->tuition))->toBeFalse();
});

it('gives a new admission its class fees but not the chosen-students head', function () {
    $group = $this->groups->saveGroup(['name' => 'CLASS I FEE']);
    $this->groups->setGroupHead($group, $this->tuition->id, '24000');
    $this->groups->setClasses($group, [$this->one->id]);
    chChosen($this->bus);

    $neha = chStudent($this->one, 'Neha');
    $done = $this->groups->giveClassGroups($neha, $this->session);

    expect($done['added'])->toBe(1)
        ->and(chHas($neha, $this->tuition))->toBeTrue()
        ->and(chHas($neha, $this->bus))->toBeFalse();
});

// ------------------------------------------------------------ fee sheet

it('leaves it out of the Excel template, and a column naming it says what to do', function () {
    chChosen($this->bus);
    $sheets = app(FeeSheetService::class);

    $labels = array_column($sheets->columns($this->session), 'label');
    expect($labels)->not->toContain('Bus Fee - Quarter 1')
        ->and(collect($labels)->filter(fn ($l) => str_starts_with($l, 'Tuition Fee'))->count())->toBe(4);

    $headings = ['Class', ...array_map(fn ($l) => $l, $labels), 'Bus Fee - Quarter 1'];
    $path = tempnam(sys_get_temp_dir(), 'ch').'.xlsx';
    Sheet::write($path, 'Class fees', $headings, [['Class I', 6000, 6000, 6000, 6000, 2000]]);

    $result = $sheets->check($path, $this->session);
    $error = collect($result['errors'])->firstWhere('message', 'Bus Fee is for chosen students only.');

    expect($result['preview'])->toBeNull()
        ->and($error)->not->toBeNull()
        ->and($error['fix'])->toBe('Pick its students on Fee setup instead of the sheet. Delete this column.');
});

// ------------------------------------------------------- Pick students

it('adds and removes by ticks, refuses a paid student, and a second Save changes nothing', function () {
    chChosen($this->bus);
    $asha = chStudent($this->one, 'Asha');
    $bala = chStudent($this->one, 'Bala');
    $chetan = chStudent($this->one, 'Chetan');
    $dev = chStudent($this->two, 'Dev');

    // Chetan has it and has paid on it; Dev (Class II) has it.
    $this->heads->sync($this->session, $this->bus->id, [$chetan->id, $dev->id], [$chetan->id, $dev->id]);
    $this->ledger->payment(FeeDemand::where('student_id', $chetan->id)->where('fee_head_id', $this->bus->id)->orderBy('instalment_seq')->first(), 1000);

    $picker = Livewire::test(PickHeadStudents::class, ['headId' => $this->bus->id])
        ->assertSeeHtml('dusk="pick-guide"')
        ->assertSee('1 · Pick the class and section')
        ->set('class', $this->one->id)
        ->assertSet('ticked', [$chetan->id])
        ->assertViewHas('free', [$asha->id, $bala->id])
        ->assertSeeHtml('dusk="pick-locked-'.$chetan->id.'"')
        ->assertSee('Paid ₹1,000 — refund to remove')
        ->set('ticked', [$asha->id, $bala->id])
        ->assertSee('2 to add')
        ->call('review')
        ->assertSet('confirming', true)
        ->assertSee('Save Bus Fee?')
        ->call('save')
        ->assertDispatched('head-students-saved')
        ->assertDispatched('toast', message: '2 added, none removed.', variant: 'success');

    expect(chHas($asha, $this->bus))->toBeTrue()
        ->and(chHas($bala, $this->bus))->toBeTrue()
        ->and(chHas($chetan, $this->bus))->toBeTrue()
        ->and(chHas($dev, $this->bus))->toBeTrue();

    // Untick Bala: removed. Chetan cannot be unticked from the browser either.
    $picker->set('ticked', [$asha->id])
        ->call('review')
        ->call('save')
        ->assertDispatched('toast', message: 'None added, 1 removed.', variant: 'success');

    expect(chHas($bala, $this->bus))->toBeFalse()
        ->and(chHas($chetan, $this->bus))->toBeTrue()
        ->and(chHas($dev, $this->bus))->toBeTrue(); // not listed, never touched

    $count = FeeDemand::count();

    // A second Save with nothing changed writes nothing.
    $picker->call('review')
        ->assertSet('confirming', false)
        ->assertDispatched('toast', message: 'Nothing has changed. Tick or untick a student first.', variant: 'info');

    $picker->call('save');
    expect(FeeDemand::count())->toBe($count)
        ->and($this->heads->holderCounts($this->session, [$this->bus->id]))->toBe([$this->bus->id => 3]);

    // The service refuses the paid one out loud.
    $result = $this->heads->sync($this->session, $this->bus->id, [$chetan->id], []);
    expect($result['refused'])->toBe([['student' => 'Chetan Test', 'reason' => 'Money has already been taken on Bus Fee, so it cannot be taken off here.']]);
});

it('follows Add and Delete, and changes nothing in a closed session', function () {
    chChosen($this->bus);
    $asha = chStudent($this->one, 'Asha');
    $bala = chStudent($this->one, 'Bala');
    $this->heads->sync($this->session, $this->bus->id, [$bala->id], [$bala->id]);

    $this->actingAs(chUserWith(['fees.setup', 'fees.setup:add']));

    Livewire::test(PickHeadStudents::class, ['headId' => $this->bus->id])
        ->set('class', $this->one->id)
        ->assertViewHas('free', [$asha->id])
        ->set('ticked', [$asha->id])
        ->call('review')
        ->call('save');

    expect(chHas($asha, $this->bus))->toBeTrue()->and(chHas($bala, $this->bus))->toBeTrue();

    $this->session->update(['is_locked' => true, 'closed_at' => now()]);
    app(SchoolContext::class)->forget();

    Livewire::test(PickHeadStudents::class, ['headId' => $this->bus->id])
        ->assertSeeHtml('dusk="pick-read-only"')
        ->set('class', $this->one->id)
        ->assertViewHas('free', [])
        ->set('ticked', [])
        ->call('review')
        ->assertSet('confirming', false)
        ->call('save');

    expect(chHas($asha, $this->bus))->toBeTrue()->and(chHas($bala, $this->bus))->toBeTrue();
});

it('is refused without the Fee setup page, and for a head that is not Assign to students', function () {
    chChosen($this->bus);

    Livewire::test(PickHeadStudents::class, ['headId' => $this->tuition->id])->assertNotFound();

    $this->actingAs(chUserWith(['students.view']));
    Livewire::test(PickHeadStudents::class, ['headId' => $this->bus->id])->assertForbidden();
});

it('never reaches another school\'s head or students', function () {
    chChosen($this->bus);
    $asha = chStudent($this->one, 'Asha');

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $outsider = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Asha', 'last_name' => 'Outsider']);

    Livewire::test(PickHeadStudents::class, ['headId' => $this->bus->id])
        ->set('search', 'Asha')
        ->assertViewHas('rows', fn ($rows) => $rows->map(fn ($r) => (int) $r['student']->id)->all() === [$asha->id])
        ->assertDontSee('Outsider');

    $result = $this->heads->sync($this->session, $this->bus->id, [$outsider->id], [$outsider->id]);
    expect($result['added'])->toBe(0)
        ->and(FeeAssignment::query()->withoutGlobalScopes()->where('student_id', $outsider->id)->exists())->toBeFalse(); // scope-exempt: proving the other school is untouched

    // Another school's head id is not found here.
    $theirs = DB::table('fee_heads')->insertGetId([ // scope-exempt: the other school's row, on purpose
        'school_id' => $other->id, 'code' => 'BUS_FEE', 'name' => 'Their Bus Fee',
        'kind_id' => $this->bus->kind_id, 'applies_to_id' => $this->bus->refresh()->applies_to_id, 'applies_to' => FeeHead::FOR_CHOSEN,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    Livewire::test(PickHeadStudents::class, ['headId' => $theirs])->assertNotFound();
});
