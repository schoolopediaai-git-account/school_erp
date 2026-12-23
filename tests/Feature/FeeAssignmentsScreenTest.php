<?php

use App\Livewire\Fees\FeeAssignments;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\TickGroups;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Services\LookupService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Fee setup → Assign to students, one fees group at a time (owner, 2026-09-25).
|
| The old ERP's "Fees Assign": pick one fees group (its heads, amounts and
| instalments shown read only), pick a class, and every student in it is
| listed with a tick box - ticked if they already have the group. Save makes
| the students on screen match the ticks, through FeeGroupService::syncGroup.
| These tests drive the screen.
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
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->five->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $fees = app(FeeStructureService::class);

    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan.
    $this->plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1]);
    $this->admission = $fees->saveHead(['code' => 'ADM', 'name' => 'Admission fee', 'kind_code' => 'ADMISSION', 'charge_once' => true, 'sort_order' => 2]);
    $this->bus = $fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 3]);
    $this->lab = $fees->saveHead(['code' => 'LAB', 'name' => 'Lab fee', 'kind_code' => 'OTHER', 'sort_order' => 4]);

    // Dates live on the head (Fee setup, step 1). Lab fee has none.
    foreach ([$this->tuition, $this->admission, $this->bus] as $head) {
        $head->forceFill(['fee_plan_id' => $this->plan->id])->save();
    }

    $groups = app(FeeGroupService::class);

    // Ready: ₹24,000 + ₹12,000 a year.
    $this->junior = $groups->saveGroup(['name' => 'Class I-V fee']);
    $groups->setGroupHead($this->junior, $this->tuition->id, 24000);
    $groups->setGroupHead($this->junior, $this->bus->id, 12000);

    // Ready: admission fee (new admissions only) plus tuition.
    $this->joining = $groups->saveGroup(['name' => 'Joining kit']);
    $groups->setGroupHead($this->joining, $this->admission->id, 5000);
    $groups->setGroupHead($this->joining, $this->tuition->id, 20000);

    // Not ready: Lab fee has no due dates.
    $this->science = $groups->saveGroup(['name' => 'Science extras']);
    $groups->setGroupHead($this->science, $this->lab->id, 1500);

    $houses = app(LookupService::class);
    $houses->addSchoolValue('house', 'Ganga');
    $houses->addSchoolValue('house', 'Yamuna');
    app(LookupCatalogue::class)->forget();

    $this->travelTo('2026-04-10 10:00:00');
});

/** On the roll of a class (and section) this session, admitted long ago. */
function faEnrol(SchoolClass $class, string $first, ?Section $section = null, ?string $roll = null, array $student = [], ?string $house = null): Student
{
    $record = Student::factory()->admittedOn($student['admitted'] ?? '2024-06-01')->create([
        'school_id' => test()->school->id,
        'first_name' => $first,
        'last_name' => 'Test',
        'category_code' => $student['category'] ?? 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $record->id,
        'school_class_id' => $class->id,
        'section_id' => $section?->id,
        'roll_no' => $roll,
        'status' => 'ACTIVE',
        'house_code' => $house === null ? null : array_search($house, app(LookupCatalogue::class)->options('house'), true),
    ]);

    return $record;
}

/** Give a student the group straight through the service, as an earlier Save would. */
function faGive(Student $student, FeeGroup $group): void
{
    app(FeeGroupService::class)->syncGroup(test()->session, $group->id, [$student->id], [$student->id]);
}

function faHas(Student $student, FeeGroup $group): bool
{
    return FeeAssignment::query()
        ->where('student_id', $student->id)
        ->where('fee_group_id', $group->id)
        ->where('status', '!=', FeeAssignment::CANCELLED)
        ->exists();
}

/** Take money on the student's first bill line of this group. */
function faPay(Student $student, FeeGroup $group, float $amount): void
{
    $assignment = FeeAssignment::query()->where('student_id', $student->id)->where('fee_group_id', $group->id)->orderBy('id')->firstOrFail();
    app(FeeLedgerService::class)->payment(FeeDemand::where('fee_assignment_id', $assignment->id)->firstOrFail(), $amount);
}

/**
 * The texts appear on screen in this order. Not assertSeeInOrder: on a
 * Livewire test that one reads the JSON response, where ₹ and / are escaped.
 */
function faInOrder($component, array $texts): void
{
    $html = html_entity_decode(strip_tags($component->html()));
    $at = 0;

    foreach ($texts as $text) {
        $found = mb_strpos($html, $text, $at);
        expect($found)->not->toBeFalse("\"{$text}\" is not on screen after position {$at}");
        $at = $found + mb_strlen($text);
    }
}

/** Student ids on screen, in order. */
function faIds($component): array
{
    return $component->viewData('rows')->map(fn (array $row) => $row['student']->id)->all();
}

/** A clerk holding exactly these abilities. */
function faUserWith(array $abilities): User
{
    $role = Role::where('code', 'clerk')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), $abilities)), false);
    $permissions->setMany($role, $abilities, true);

    return User::factory()->create(['role_id' => $role->id]);
}

// ------------------------------------------------------- the group picker

it('lists every group with its yearly total and head count, and a not-ready one disabled with why', function () {
    faGive(faEnrol($this->five, 'Asha'), $this->junior);

    $screen = Livewire::test(FeeAssignments::class)
        ->assertSee('Class I-V fee')
        ->assertSee('₹36,000 a year')
        ->assertSee('1 student')
        ->assertSee('Joining kit')
        ->assertSee('No students yet')
        // Science extras: shown, not pickable, with the reason and the link
        // to Groups given by ticks at the foot of the page (it has no class).
        ->assertSeeHtml('dusk="group-not-ready-'.$this->science->id.'"')
        ->assertSee('Lab fee has no due dates')
        ->assertSeeHtml('dusk="group-fix-'.$this->science->id.'"')
        ->assertSee('Set it up below')
        ->assertSeeHtml('href="#tick-groups"')
        ->assertDontSee('Set it on the class fee chart')
        ->assertDontSeeHtml('dusk="group-not-ready-'.$this->junior->id.'"');

    // Picking it from the browser anyway picks nothing.
    $screen->set('group', $this->science->id)->assertSet('group', null);

    // A ready group is picked, and kept in the URL.
    $screen->set('group', $this->junior->id)->assertSet('group', $this->junior->id);

    Livewire::withQueryParams(['group' => $this->junior->id])
        ->test(FeeAssignments::class)
        ->assertSet('group', $this->junior->id);

    Livewire::withQueryParams(['group' => $this->science->id])
        ->test(FeeAssignments::class)
        ->assertSet('group', null);

    // One that does not exist at all.
    Livewire::withQueryParams(['group' => 999999])
        ->test(FeeAssignments::class)
        ->assertSet('group', null);
});

it('sends a not-ready class group to the class fee chart, not to the groups below', function () {
    $sixth = app(FeeGroupService::class)->saveGroup(['name' => 'Class VI extras']);
    app(FeeGroupService::class)->setGroupHead($sixth, $this->lab->id, 1500);
    app(FeeGroupService::class)->setClasses($sixth, [$this->six->id]);

    Livewire::test(FeeAssignments::class)
        ->assertSeeHtml('dusk="group-not-ready-'.$sixth->id.'"')
        ->assertSeeHtml('dusk="group-fix-'.$sixth->id.'"')
        ->assertSee('Set it on the class fee chart')
        ->assertSeeHtml('href="'.e(route('fees.setup')).'"');
});

it('says there are no groups yet, and where to make one', function () {
    FeeGroup::query()->update(['is_active' => false]);

    Livewire::test(FeeAssignments::class)
        ->assertSeeHtml('dusk="no-groups"')
        ->assertSee('No fees groups yet')
        ->assertSeeHtml('dusk="no-groups-link"')
        ->assertSee('Open the class fee chart')
        ->assertSeeHtml('href="'.e(route('fees.setup')).'"')
        ->assertSeeHtml('dusk="guide"');
});

it('shows the group picked, read only: heads, yearly total and instalments with their lines', function () {
    Livewire::test(FeeAssignments::class)
        ->assertDontSeeHtml('dusk="summary"')
        ->set('group', $this->junior->id)
        ->assertSeeHtml('dusk="summary"')
        ->assertSeeHtml('dusk="summary-heads"')
        ->assertSeeHtml('dusk="summary-instalments"')
        ->tap(fn ($c) => faInOrder($c, ['Tuition', 'Quarterly', '₹24,000', 'Transport fee', 'Quarterly', '₹12,000', 'A year', '₹36,000']))
        // Quarterly: each instalment is a quarter of both heads, with its lines.
        ->tap(fn ($c) => faInOrder($c, ['20/04/2026', '₹9,000', 'Tuition', '₹6,000', 'Transport fee', '₹3,000', '20/07/2026', '20/10/2026', '20/01/2027']))
        ->assertSeeHtml('dusk="inst-toggle-0"')
        // Nothing to type: the amounts belong to the group.
        ->assertDontSeeHtml('wire:model="amount')
        ->set('group', $this->joining->id)
        ->assertSee('One time');
});

it('lists nobody until a group and a class are picked, and says what to do', function () {
    faEnrol($this->five, 'Asha', $this->a);

    $screen = Livewire::test(FeeAssignments::class)
        ->assertSeeHtml('dusk="guide"')
        ->assertSee('First, a fees group');
    expect(faIds($screen))->toBe([]);

    $screen->set('class', $this->five->id)->assertSee('First, a fees group');
    expect(faIds($screen))->toBe([]);

    $screen->set('group', $this->junior->id)
        ->assertDontSeeHtml('dusk="guide"')
        ->assertSee('Asha Test');

    $screen->set('class', null)->assertSee('Now, a class')->assertDontSee('Asha Test');
});

// ------------------------------------------------------------- the filters

it('narrows by class and then section, and a new class drops the section', function () {
    $asha = faEnrol($this->five, 'Asha', $this->a);
    $bala = faEnrol($this->five, 'Bala', $this->b);
    $chetan = faEnrol($this->six, 'Chetan');

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->assertViewHas('sections', [])
        ->assertSee('Pick a class first')
        ->set('class', $this->five->id)
        ->assertViewHas('sections', [$this->a->id => 'A', $this->b->id => 'B']);
    expect(faIds($screen))->toBe([$asha->id, $bala->id]);

    $screen->set('section', $this->b->id);
    expect(faIds($screen))->toBe([$bala->id]);

    $screen->set('class', $this->six->id)->assertSet('section', null);
    expect(faIds($screen))->toBe([$chetan->id]);

    // A section sent without a class is dropped on arrival.
    Livewire::withQueryParams(['section' => $this->a->id])->test(FeeAssignments::class)->assertSet('section', null);
});

it('narrows by category, house and search, all kept in the URL', function () {
    $asha = faEnrol($this->five, 'Asha', house: 'Ganga');
    $bala = faEnrol($this->five, 'Bala', student: ['category' => 'OBC'], house: 'Yamuna');

    $ganga = array_search('Ganga', app(LookupCatalogue::class)->options('house'), true);

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertViewHas('categories', fn (array $options) => isset($options['GEN'], $options['OBC']))
        ->assertViewHas('houses', fn (array $options) => in_array('Ganga', $options, true));
    expect(faIds($screen))->toBe([$asha->id, $bala->id]);

    $screen->set('category', 'OBC');
    expect(faIds($screen))->toBe([$bala->id]);

    $screen->set('category', null)->set('house', $ganga);
    expect(faIds($screen))->toBe([$asha->id]);

    $screen->set('search', 'Bala');
    expect(faIds($screen))->toBe([]);
    $screen->assertSeeHtml('dusk="no-students"');

    Livewire::withQueryParams(['group' => $this->junior->id, 'class' => $this->five->id, 'category' => 'OBC', 'search' => 'Bal'])
        ->test(FeeAssignments::class)
        ->tap(fn ($c) => expect(faIds($c))->toBe([$bala->id]));

    $screen->call('clearFilters')->assertSet('class', null)->assertSet('house', null)->assertSet('search', '');
});

it('sorts by any heading, and roll numbers as numbers', function () {
    $c = faEnrol($this->five, 'Chetan', roll: '10');
    $a = faEnrol($this->five, 'Asha', roll: '2');
    $b = faEnrol($this->five, 'Bala', roll: '1');
    faGive($a, $this->junior);

    $screen = Livewire::test(FeeAssignments::class)->set('group', $this->junior->id)->set('class', $this->five->id);
    expect(faIds($screen))->toBe([$b->id, $a->id, $c->id]);

    $screen->call('sortOn', 'name')->assertSet('sort', 'name')->assertSet('dir', 'asc');
    expect(faIds($screen))->toBe([$a->id, $b->id, $c->id]);

    $screen->call('sortOn', 'name')->assertSet('dir', 'desc');
    expect(faIds($screen))->toBe([$c->id, $b->id, $a->id]);

    $screen->call('sortOn', 'roll');
    expect(faIds($screen))->toBe([$b->id, $a->id, $c->id]);

    // Who has it first.
    $screen->call('sortOn', 'status');
    expect(faIds($screen)[0])->toBe($a->id);

    // An unknown heading changes nothing.
    $screen->call('sortOn', 'secret')->assertSet('sort', 'status');
});

// --------------------------------------------------------------- the ticks

it('starts with a tick against everybody who has the group, and says so in the row', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    faGive($asha, $this->junior);

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSet('ticked', [$asha->id])
        ->assertSee('Has it · ₹36,000')
        ->assertSeeHtml('dusk="tick-'.$bala->id.'"')
        ->tap(fn ($c) => faInOrder($c, ['0 to add', '0 to remove', '2 unchanged']))
        // Another group: its own ticks.
        ->set('group', $this->joining->id)
        ->assertSet('ticked', []);
});

it('shows Partly when a head was added to the group after the student got it', function () {
    $asha = faEnrol($this->five, 'Asha');
    faGive($asha, $this->junior);

    // A new head, dated, put in the group afterwards - straight into the
    // table, as before 2026-11-18 (setGroupHead now bills the group's
    // students at once, so nobody is left Partly that way).
    $exam = app(FeeStructureService::class)->saveHead(['code' => 'EXM', 'name' => 'Exam fee', 'kind_code' => 'OTHER', 'sort_order' => 5]);
    $exam->forceFill(['fee_plan_id' => $this->plan->id])->save();
    FeeGroupHead::create(['fee_group_id' => $this->junior->id, 'fee_head_id' => $exam->id, 'amount' => 2000, 'sort_order' => 9]);

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSet('ticked', [$asha->id])
        ->assertSeeHtml('dusk="partly-'.$asha->id.'"')
        ->assertSee('Partly');
});

it('locks a row once money was taken on it, and ignores an untick sent for it', function () {
    $asha = faEnrol($this->five, 'Asha');
    faGive($asha, $this->junior);
    faPay($asha, $this->junior, 1000);

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSeeHtml('dusk="locked-'.$asha->id.'"')
        ->assertSee('Money taken ₹1,000 — refund to remove')
        ->assertDontSeeHtml('wire:model.live="ticked" dusk="tick-'.$asha->id.'"')
        ->assertViewHas('free', [])
        ->set('ticked', [])
        ->assertViewHas('pending', fn (array $p) => $p['remove'] === [] && $p['unchanged'] === 1)
        ->call('review')
        ->assertSet('confirming', false)
        ->assertDispatched('toast', variant: 'info');

    expect(faHas($asha, $this->junior))->toBeTrue();
});

it('ticks and unticks every unlocked row with All, leaving a locked one as it is', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    $chetan = faEnrol($this->five, 'Chetan');
    faGive($asha, $this->junior);
    faPay($asha, $this->junior, 500);

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSeeHtml('dusk="tick-all"')
        ->assertViewHas('allOn', false)
        ->call('toggleAll')
        ->assertViewHas('allOn', true);
    expect($screen->get('ticked'))->toEqualCanonicalizing([$asha->id, $bala->id, $chetan->id]);

    $screen->call('toggleAll')->assertSet('ticked', [$asha->id])->assertViewHas('allOn', false);
});

it('says what Save will do as the ticks change, and Undo puts them back', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    $chetan = faEnrol($this->five, 'Chetan');
    faGive($asha, $this->junior);

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSeeHtml('dusk="save-bar"')
        ->tap(fn ($c) => faInOrder($c, ['0 to add', '0 to remove', '3 unchanged']))
        ->assertSeeHtml('disabled="disabled"')
        ->set('ticked', [$bala->id, $chetan->id])
        ->tap(fn ($c) => faInOrder($c, ['2 to add', '1 to remove', '0 unchanged']))
        ->assertSee('To add')
        ->assertSee('To remove');

    $screen->call('undo')->assertSet('ticked', [$asha->id])->tap(fn ($c) => faInOrder($c, ['0 to add', '0 to remove', '3 unchanged']));
});

// ---------------------------------------------------------------- saving

it('confirms with the names, then adds and removes exactly the students on screen', function () {
    $asha = faEnrol($this->five, 'Asha', $this->a);
    $bala = faEnrol($this->five, 'Bala', $this->a);
    $chetan = faEnrol($this->five, 'Chetan', $this->a);
    // In the same class, another section: not on screen, never touched.
    $dev = faEnrol($this->five, 'Dev', $this->b);
    $esha = faEnrol($this->five, 'Esha', $this->b);
    faGive($asha, $this->junior);
    faGive($dev, $this->junior);

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->set('section', $this->a->id)
        ->set('ticked', [$bala->id, $chetan->id])
        ->call('review')
        ->assertSet('confirming', true)
        ->assertSeeHtml('dusk="confirm-list"')
        ->assertSee('Save “Class I-V fee” for 3 students?')
        ->assertSee('Add 2 students')
        ->assertSee('Charged ₹36,000 a year each, for every head in the group.')
        ->tap(fn ($c) => faInOrder($c, ['Bala Test', 'Chetan Test', 'Remove 1 student', 'Their unpaid charges for this group are reversed.', 'Asha Test']))
        ->call('cancel')
        ->assertSet('confirming', false);

    // Nothing happened on Cancel.
    expect(faHas($bala, $this->junior))->toBeFalse()->and(faHas($asha, $this->junior))->toBeTrue();

    $screen->call('review')
        ->call('save')
        ->assertSet('confirming', false)
        ->assertSet('outcome.added', 2)
        ->assertSet('outcome.removed', 1)
        ->assertSeeHtml('dusk="outcome"')
        ->assertSee('2 added, 1 removed.')
        ->assertDispatched('toast', variant: 'success')
        // The table reads again: the ticks are the new truth.
        ->assertSet('ticked', [$bala->id, $chetan->id])
        ->tap(fn ($c) => faInOrder($c, ['0 to add', '0 to remove', '3 unchanged']));

    expect(faHas($asha, $this->junior))->toBeFalse()
        ->and(faHas($bala, $this->junior))->toBeTrue()
        ->and(faHas($chetan, $this->junior))->toBeTrue()
        // Not listed: untouched either way.
        ->and(faHas($dev, $this->junior))->toBeTrue()
        ->and(faHas($esha, $this->junior))->toBeFalse()
        // Every head of the group, at the group's amounts.
        ->and(FeeAssignment::where('student_id', $bala->id)->where('fee_group_id', $this->junior->id)->count())->toBe(2)
        ->and((float) FeeDemand::where('student_id', $bala->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount'))->toBe(36000.0)
        // Taken off, never deleted.
        ->and(FeeAssignment::where('student_id', $asha->id)->where('fee_group_id', $this->junior->id)->pluck('status')->unique()->all())->toBe([FeeAssignment::CANCELLED]);

    // The group card counts them.
    $screen->assertSee('3 students');
});

it('names each student it could not change, and why', function () {
    // Joining kit carries the admission fee: a continuing student is not billed it.
    // Bala already has Tuition from Class I-V fee: not billed twice.
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    $nisha = faEnrol($this->five, 'Nisha', student: ['admitted' => '2026-04-05']);
    faGive($bala, $this->junior);

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->joining->id)
        ->set('class', $this->five->id)
        ->assertSee('New admission')
        ->set('ticked', [$asha->id, $bala->id, $nisha->id])
        ->call('review')
        ->call('save')
        ->assertSet('outcome.added', 2)
        ->assertSeeHtml('dusk="refused"')
        ->assertSee('Asha Test —')
        ->assertSee('Bala Test —')
        ->assertSee('Already has Tuition from Class I-V fee.')
        ->assertDispatched('toast', variant: 'info');

    expect($screen->get('outcome')['refused'])->not->toBe([])
        ->and(faHas($nisha, $this->joining))->toBeTrue()
        // Bala: the admission fee is not his and Tuition he already has - nothing given.
        ->and(FeeAssignment::where('student_id', $bala->id)->where('fee_group_id', $this->joining->id)->where('status', '!=', FeeAssignment::CANCELLED)->count())->toBe(0);

    $screen->call('dismissOutcome')->assertSet('outcome', null)->assertDontSeeHtml('dusk="outcome"');
});

it('does not open the confirm when nothing changed', function () {
    faEnrol($this->five, 'Asha');

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->call('review')
        ->assertSet('confirming', false)
        ->assertDispatched('toast', variant: 'info');
});

it('refuses a group that stopped being ready between the pick and the save', function () {
    $asha = faEnrol($this->five, 'Asha');

    $screen = Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->set('ticked', [$asha->id])
        ->call('review')
        ->assertSet('confirming', true);

    // Meanwhile the bus head loses its dates.
    $this->bus->forceFill(['fee_plan_id' => null])->save();

    $screen->call('save')->assertDispatched('toast', variant: 'error');

    expect(faHas($asha, $this->junior))->toBeFalse();
});

// ------------------------------------------------------------- the panel

it('opens a student’s heads: a group head points back to the list, another comes off with a reason', function () {
    $asha = faEnrol($this->five, 'Asha');
    faGive($asha, $this->junior);
    // Lab fee given on its own, the old head-wise way.
    $this->lab->forceFill(['amount' => 1500, 'fee_plan_id' => $this->plan->id])->save();
    app(HeadAssignmentService::class)->sync($this->session, $this->lab->id, [$asha->id], [$asha->id]);

    $heads = app(HeadAssignmentService::class)->headsFor($this->session, $asha->id);
    $lab = $heads->firstWhere('head', 'Lab fee');
    $bus = $heads->firstWhere('head', 'Transport fee');

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->call('open', $asha->id)
        ->assertSeeHtml('dusk="fee-panel"')
        ->assertSeeHtml('dusk="panel-heads"')
        ->assertDontSeeHtml('dusk="panel-add"')
        ->assertSee('Open in Collect fees')
        ->assertSeeHtml('dusk="in-group-'.$bus['assignment_id'].'"')
        ->assertSee('Came with Class I-V fee.')
        ->assertDontSeeHtml('dusk="remove-'.$bus['assignment_id'].'"')
        ->assertSeeHtml('dusk="remove-'.$lab['assignment_id'].'"')
        ->call('startRemove', $lab['assignment_id'])
        ->assertSeeHtml('dusk="remove-form"')
        ->call('removeHead')
        ->assertHasErrors(['removeReason'])
        ->set('removeReason', 'Not taking science')
        ->call('removeHead')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('removingId', null)
        // A group head sent anyway: refused beside it, nothing changes.
        ->call('startRemove', $bus['assignment_id'])
        ->set('removeReason', 'Trying')
        ->call('removeHead')
        ->assertHasErrors(['removeReason'])
        ->call('closePanel')
        ->assertSet('panelId', null);

    $after = app(HeadAssignmentService::class)->headsFor($this->session, $asha->id);
    expect($after->firstWhere('head', 'Lab fee'))->toBeNull()
        ->and($after->firstWhere('head', 'Transport fee'))->not->toBeNull();
});

// ------------------------------------------------------------ permissions

it('is closed to anybody without fees.setup, on the page and the component', function () {
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]));

    $this->get('/fees/setup?tab=students')->assertForbidden();
    Livewire::test(FeeAssignments::class)->assertForbidden();
});

it('lets View only see the ticks, not change them', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    faGive($bala, $this->junior);
    $bus = app(HeadAssignmentService::class)->headsFor($this->session, $bala->id)->firstWhere('head', 'Transport fee');

    $this->actingAs(faUserWith(['fees.setup']));

    Livewire::test(FeeAssignments::class)
        ->assertOk()
        ->assertSeeHtml('dusk="view-only-note"')
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSet('ticked', [$bala->id])
        ->assertDontSeeHtml('dusk="save-bar"')
        ->assertDontSeeHtml('dusk="tick-all"')
        ->assertViewHas('free', [])
        // Sent from the browser anyway: ignored.
        ->set('ticked', [$asha->id])
        ->assertViewHas('pending', fn (array $p) => $p['add'] === [] && $p['remove'] === [])
        ->call('save')
        ->call('startRemove', $bus['assignment_id'])
        ->set('removeReason', 'x')
        ->call('removeHead')
        ->assertDispatched('toast', variant: 'error');

    expect(faHas($asha, $this->junior))->toBeFalse()->and(faHas($bala, $this->junior))->toBeTrue();
});

it('lets Add without Delete tick new students but not untick one who has it', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    faGive($bala, $this->junior);

    $this->actingAs(faUserWith(['fees.setup', 'fees.setup:add']));

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertViewHas('free', [$asha->id])
        ->assertSeeHtml('dusk="blocked-'.$bala->id.'"')
        ->assertSee('Taking it off needs the Delete permission')
        // Unticking Bala is ignored; ticking Asha stands.
        ->set('ticked', [$asha->id])
        ->assertViewHas('pending', fn (array $p) => count($p['add']) === 1 && $p['remove'] === [])
        ->call('review')
        ->call('save')
        ->assertSet('outcome.added', 1)
        ->assertSet('outcome.removed', 0);

    expect(faHas($asha, $this->junior))->toBeTrue()->and(faHas($bala, $this->junior))->toBeTrue();
});

it('lets Delete without Add untick, not tick', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    faGive($bala, $this->junior);

    $this->actingAs(faUserWith(['fees.setup', 'fees.setup:delete']));

    Livewire::test(FeeAssignments::class)
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertViewHas('free', [$bala->id])
        ->assertSee('Adding needs the Add permission')
        ->set('ticked', [$asha->id])
        ->assertViewHas('pending', fn (array $p) => $p['add'] === [] && count($p['remove']) === 1)
        ->call('review')
        ->call('save')
        ->assertSet('outcome.removed', 1)
        ->assertSet('outcome.added', 0);

    expect(faHas($asha, $this->junior))->toBeFalse()->and(faHas($bala, $this->junior))->toBeFalse();
});

it('shows a closed session as it stands and changes nothing', function () {
    $asha = faEnrol($this->five, 'Asha');
    $bala = faEnrol($this->five, 'Bala');
    faGive($bala, $this->junior);

    $this->session->update(['is_locked' => true, 'closed_at' => now()]);
    app(SchoolContext::class)->forget();

    Livewire::test(FeeAssignments::class)
        ->assertSeeHtml('dusk="closed-note"')
        ->assertSee('The 2026-27 session is closed')
        ->set('group', $this->junior->id)
        ->set('class', $this->five->id)
        ->assertSet('ticked', [$bala->id])
        ->assertDontSeeHtml('dusk="save-bar"')
        ->assertViewHas('free', [])
        ->set('ticked', [$asha->id])
        ->call('review')
        ->assertSet('confirming', false)
        ->assertDispatched('toast', variant: 'error')
        ->call('save')
        ->assertDispatched('toast', variant: 'error')
        ->call('open', $bala->id)
        ->assertSee('This session is closed')
        ->assertDontSeeHtml('variant="ghost-danger"');

    expect(faHas($asha, $this->junior))->toBeFalse()->and(faHas($bala, $this->junior))->toBeTrue();
});

// -------------------------------------------------------------- the page

it('is hidden from the Fee setup tab bar (owner, 2026-10-14); an old link with a class goes to Give fees', function () {
    faEnrol($this->five, 'Asha');

    // The screen itself still works, the group and class in its URL.
    Livewire::withQueryParams(['group' => $this->junior->id, 'class' => $this->five->id])
        ->test(FeeAssignments::class)
        ->assertSee('Asha Test');

    $this->get('/fees/setup?tab=students&group='.$this->junior->id.'&class='.$this->five->id)
        ->assertRedirect(route('fees.setup.give', ['classes' => (string) $this->five->id]));

    Livewire::test(FeeSetup::class)
        ->assertDontSeeHtml('dusk="tab-students"')
        ->call('showTab', 'students')
        ->assertSet('tab', 'chart')
        ->assertDontSeeLivewire(FeeAssignments::class);
});

it('lists a whole class of 60 without paging', function () {
    foreach (range(1, 60) as $n) {
        faEnrol($this->five, 'Kid'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), roll: (string) $n);
    }

    $screen = Livewire::test(FeeAssignments::class)->set('group', $this->junior->id)->set('class', $this->five->id);

    expect(faIds($screen))->toHaveCount(60);
    $screen->call('toggleAll')->tap(fn ($c) => faInOrder($c, ['60 to add', '0 to remove', '0 unchanged']));
});

// ------------------------------------------------ groups given by ticks

it('keeps the groups given by ticks as a screen, off every Fee setup tab while Assign to students is hidden', function () {
    Livewire::test(TickGroups::class)->assertSee('Groups given by ticks');

    Livewire::withQueryParams(['tab' => 'students'])
        ->test(FeeSetup::class)
        ->assertSet('tab', 'chart')
        ->assertDontSeeLivewire(FeeAssignments::class)
        ->assertDontSeeLivewire(TickGroups::class);

    $this->get('/fees/setup?tab=students')
        ->assertOk()
        ->assertDontSee('Groups given by ticks');

    // Not on the class fee chart (the query string of the test above cleared).
    Livewire::withQueryParams([])
        ->test(FeeSetup::class)
        ->assertSet('tab', 'chart')
        ->assertDontSeeLivewire(TickGroups::class);
});

it('lists only groups with no class among the groups given by ticks', function () {
    app(FeeGroupService::class)->setClasses($this->junior, [$this->five->id]);

    Livewire::test(TickGroups::class)
        ->assertSeeHtml('dusk="group-'.$this->joining->id.'"')
        ->assertSee('Joining kit')
        ->assertDontSeeHtml('dusk="group-'.$this->junior->id.'"')
        ->assertDontSee('Class I-V fee')
        // Asked for directly, a class group is not renamed from here.
        ->call('renameGroup', $this->junior->id, 'Taken over');

    expect($this->junior->refresh()->name)->toBe('Class I-V fee');
});

it('tells the group list above when a group is added, and the list reads itself again', function () {
    $assign = Livewire::test(FeeAssignments::class)->assertDontSee('Bus route 1');

    Livewire::test(TickGroups::class)
        ->set('newGroupName', 'Bus route 1')
        ->call('addGroup')
        ->assertHasNoErrors()
        ->assertDispatched('fee-groups-changed')
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('newGroupName', '')
        ->assertSee('Bus route 1');

    expect(FeeGroup::query()->active()->where('name', 'Bus route 1')->exists())->toBeTrue();

    // The group made after the list above was mounted shows once it is told.
    $assign->call('groupsChanged')->assertSee('Bus route 1');
});
