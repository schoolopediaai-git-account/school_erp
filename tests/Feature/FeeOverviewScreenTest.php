<?php

use App\Livewire\Fees\FeeOverview;
use App\Livewire\Fees\FeeSetup;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeOverviewExportService;
use App\Services\FeeOverviewService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Fee setup → Who pays what (owner, 2026-09-26).
|
| A read-only list of every student this session with the fee groups and
| heads they carry, and what they are billed, have paid and owe now - by
| class and section, by group, or "who has nothing yet". These tests drive
| the screen; the figures come from FeeOverviewService.
|
| The school: Class V (sections A, B) and Class VI (no sections).
|   Asha   V-A roll 2   Class I-V fee (₹24,000 tuition + ₹12,000 transport), paid ₹5,000
|   Bina   V-A roll 10  Class I-V fee, nothing paid
|   Chetan V-B roll 1   nothing assigned
|   Dev    VI   roll 3  Joining kit (tuition ₹20,000) + Transport ₹6,000 given on its own
|   Esha   VI   roll 1  nothing assigned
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

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    // Billing happens on 10 April; the first quarter falls due on the 20th.
    $this->travelTo('2026-04-10 10:00:00');

    $fees = app(FeeStructureService::class);

    $this->plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1]);
    $this->bus = $fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 2]);

    foreach ([$this->tuition, $this->bus] as $head) {
        $head->forceFill(['fee_plan_id' => $this->plan->id])->save();
    }

    $groups = app(FeeGroupService::class);

    $this->junior = $groups->saveGroup(['name' => 'Class I-V fee']);
    $groups->setGroupHead($this->junior, $this->tuition->id, 24000);
    $groups->setGroupHead($this->junior, $this->bus->id, 12000);

    $this->joining = $groups->saveGroup(['name' => 'Joining kit']);
    $groups->setGroupHead($this->joining, $this->tuition->id, 20000);

    $this->asha = foEnrol($this->five, 'Asha', $this->a, '2');
    $this->bina = foEnrol($this->five, 'Bina', $this->a, '10');
    $this->chetan = foEnrol($this->five, 'Chetan', $this->b, '1');
    $this->dev = foEnrol($this->six, 'Dev', null, '3');
    $this->esha = foEnrol($this->six, 'Esha', null, '1');

    $groups->syncGroup($this->session, $this->junior->id, [$this->asha->id, $this->bina->id], [$this->asha->id, $this->bina->id]);
    $groups->syncGroup($this->session, $this->joining->id, [$this->dev->id], [$this->dev->id]);
    app(HeadAssignmentService::class)->assign($this->session, [$this->dev->id], [$this->bus->id => 6000], $this->plan->id);

    foPay($this->asha, $this->junior, 5000);

    // Now the first quarter has fallen due.
    $this->travelTo('2026-05-01 10:00:00');
});

function foEnrol(SchoolClass $class, string $first, ?Section $section, string $roll): Student
{
    $record = Student::factory()->admittedOn('2024-06-01')->create([
        'school_id' => test()->school->id,
        'first_name' => $first,
        'last_name' => 'Test',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $record->id,
        'school_class_id' => $class->id,
        'section_id' => $section?->id,
        'roll_no' => $roll,
        'status' => 'ACTIVE',
    ]);

    return $record;
}

/** Take money on the student's first bill line of this group. */
function foPay(Student $student, FeeGroup $group, float $amount): void
{
    $assignment = FeeAssignment::query()->where('student_id', $student->id)->where('fee_group_id', $group->id)->orderBy('id')->firstOrFail();
    app(FeeLedgerService::class)->payment(FeeDemand::where('fee_assignment_id', $assignment->id)->orderBy('due_date')->firstOrFail(), $amount);
}

/** First names on screen, in order. */
function foNames($component): array
{
    return collect($component->viewData('rows')->items())->map(fn (array $row) => $row['student']->first_name)->all();
}

/** A clerk holding exactly these abilities. */
function foUserWith(array $abilities): User
{
    $role = Role::where('code', 'clerk')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), $abilities)), false);
    $permissions->setMany($role, $abilities, true);

    return User::factory()->create(['role_id' => $role->id]);
}

// ------------------------------------------------------------ the tab

it('opens as the third tab of Fee setup from ?tab=overview', function () {
    Livewire::withQueryParams(['tab' => 'overview'])
        ->test(FeeSetup::class)
        ->assertSet('tab', 'overview')
        ->assertSee('Who pays what')
        ->assertSeeLivewire(FeeOverview::class)
        ->assertDontSeeLivewire('fees.fee-assignments');

    Livewire::test(FeeSetup::class)
        ->call('showTab', 'overview')
        ->assertSet('tab', 'overview');

    $this->get('/fees/setup?tab=overview')->assertOk()->assertSee('Who pays what');
});

it('lists every student on the roll, in class, section and roll order', function () {
    expect(foNames(Livewire::test(FeeOverview::class)))->toBe(['Asha', 'Bina', 'Chetan', 'Esha', 'Dev']);
});

// ------------------------------------------------------------ filters

it('narrows by class, then section, and drops the section when the class changes', function () {
    $c = Livewire::test(FeeOverview::class)
        ->assertSee('Pick a class first')
        ->set('class', $this->five->id);

    expect(foNames($c))->toBe(['Asha', 'Bina', 'Chetan']);

    $c->set('section', $this->a->id);
    expect(foNames($c))->toBe(['Asha', 'Bina']);

    $c->set('class', $this->six->id)->assertSet('section', null);
    expect(foNames($c))->toBe(['Esha', 'Dev']);
});

it('ignores a section that is not one of the class, whatever the URL says', function () {
    Livewire::withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(FeeOverview::class)
        ->assertSet('section', null);

    Livewire::withQueryParams(['section' => $this->a->id])
        ->test(FeeOverview::class)
        ->assertSet('section', null);
});

it('narrows to the students of one fee group', function () {
    $c = Livewire::test(FeeOverview::class)->set('group', $this->junior->id);
    expect(foNames($c))->toBe(['Asha', 'Bina']);

    $c->set('group', $this->joining->id);
    expect(foNames($c))->toBe(['Dev']);

    // A group that does not exist is let go of.
    $c->set('group', 999999)->assertSet('group', null);
    expect(foNames($c))->toHaveCount(5);
});

it('shows only those with no fees, or only those with some', function () {
    $c = Livewire::test(FeeOverview::class)->set('show', 'none');
    expect(foNames($c))->toBe(['Chetan', 'Esha']);
    $c->assertSee('No fees assigned')->assertSee('Assign fees');

    $c->set('show', 'some');
    expect(foNames($c))->toBe(['Asha', 'Bina', 'Dev']);

    $c->set('show', 'bogus')->assertSet('show', 'all');
    expect(foNames($c))->toHaveCount(5);
});

it('searches by name or admission number', function () {
    $c = Livewire::test(FeeOverview::class)->set('search', 'Dev');
    expect(foNames($c))->toBe(['Dev']);

    $c->set('search', $this->bina->admission_no);
    expect(foNames($c))->toBe(['Bina']);

    $c->set('search', 'nobody-by-this-name')->assertSee('No students found');
});

it('keeps its filters in the URL, and Clear lets them all go', function () {
    Livewire::withQueryParams(['class' => $this->five->id, 'section' => $this->b->id, 'show' => 'none'])
        ->test(FeeOverview::class)
        ->assertSet('class', $this->five->id)
        ->assertSet('section', $this->b->id)
        ->assertSet('show', 'none')
        ->call('clearFilters')
        ->assertSet('class', null)
        ->assertSet('section', null)
        ->assertSet('show', 'all');
});

// --------------------------------------------------------------- rows

it('shows each student\'s groups and heads as chips, with amounts and where a head came from', function () {
    $c = Livewire::test(FeeOverview::class);
    $html = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($c->html())));

    expect($html)
        ->toContain('Class I-V fee')
        ->toContain('Tuition ₹24,000')
        ->toContain('Transport fee ₹12,000')
        ->toContain('Joining kit')
        ->toContain('Tuition ₹20,000')
        ->toContain('Given on its own')
        ->toContain('Transport fee ₹6,000');

    $dev = $c->viewData('rows')->getCollection()->firstWhere('student.id', $this->dev->id);
    expect(collect($dev['groups'])->pluck('name')->all())->toBe(['Joining kit'])
        ->and(collect($dev['heads'])->pluck('via')->all())->toBe(['Joining kit', FeeOverviewService::GIVEN_ON_ITS_OWN]);
});

it('reads billed, paid and due for each student, with the due in red', function () {
    $c = Livewire::test(FeeOverview::class)->set('class', $this->five->id);
    $rows = $c->viewData('rows')->getCollection()->keyBy(fn (array $r) => $r['student']->first_name);

    // ₹36,000 a year in four quarters: ₹9,000 fell due on 20 April.
    expect($rows['Asha']['annual'])->toBe(36000.0)
        ->and($rows['Asha']['paid'])->toBe(5000.0)
        ->and($rows['Asha']['due'])->toBe(4000.0)
        ->and($rows['Bina']['due'])->toBe(9000.0)
        ->and($rows['Chetan']['annual'])->toBe(0.0);

    // Owing is red; nothing owing is not.
    expect($c->html())
        ->toMatch('/class="[^"]*text-error[^"]*" data-label="Due" dusk="due-'.$this->bina->id.'"/')
        ->not->toMatch('/class="[^"]*text-error[^"]*" data-label="Due" dusk="due-'.$this->chetan->id.'"/');
});

it('adds the figures up for whatever the filters leave, and "No fees yet" opens that list', function () {
    $c = Livewire::test(FeeOverview::class);
    expect($c->viewData('totals'))->toMatchArray([
        'students' => 5, 'with_fees' => 3, 'without' => 2,
        'annual' => 36000.0 + 36000.0 + 26000.0, 'paid' => 5000.0, 'due' => 4000.0 + 9000.0 + 6500.0,
    ]);

    $c->set('class', $this->five->id);
    expect($c->viewData('totals'))->toMatchArray(['students' => 3, 'with_fees' => 2, 'without' => 1, 'paid' => 5000.0]);

    $c->set('section', $this->b->id);
    expect($c->viewData('totals'))->toMatchArray(['students' => 1, 'with_fees' => 0, 'without' => 1, 'annual' => 0.0]);

    // The tile links to the same list, showing only those with nothing.
    $c->assertSeeHtml(e(route('fees.setup', ['tab' => 'overview', 'class' => $this->five->id, 'section' => $this->b->id, 'show' => 'none'])));
});

// ------------------------------------------------------------ sorting

it('sorts by due, both ways, and by roll as a number', function () {
    $c = Livewire::test(FeeOverview::class)->call('sortOn', 'due');
    expect(foNames($c))->toBe(['Chetan', 'Esha', 'Asha', 'Dev', 'Bina']);

    $c->call('sortOn', 'due')->assertSet('dir', 'desc');
    expect(foNames($c))->toBe(['Bina', 'Dev', 'Asha', 'Chetan', 'Esha']);

    $c->set('class', $this->five->id)->set('section', $this->a->id)->call('sortOn', 'roll')->assertSet('dir', 'asc');
    expect(foNames($c))->toBe(['Asha', 'Bina']); // 2 before 10

    $c->call('sortOn', 'hacked')->assertSet('sort', 'roll');
});

it('sorts by name, billed and paid', function () {
    $c = Livewire::test(FeeOverview::class)->call('sortOn', 'name');
    expect(foNames($c))->toBe(['Asha', 'Bina', 'Chetan', 'Dev', 'Esha']);

    $c->call('sortOn', 'billed')->call('sortOn', 'billed');
    expect(foNames($c)[0])->toBeIn(['Asha', 'Bina']);

    $c->call('sortOn', 'paid')->call('sortOn', 'paid');
    expect(foNames($c)[0])->toBe('Asha');
});

// --------------------------------------------------------- paging

it('pages a wide list at 50 and shows one section whole', function () {
    foreach (range(1, 56) as $i) {
        foEnrol($this->five, 'Many'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), $this->a, (string) (100 + $i));
    }

    $c = Livewire::test(FeeOverview::class);
    expect($c->viewData('rows')->count())->toBe(50)
        ->and($c->viewData('rows')->total())->toBe(61)
        ->and($c->viewData('whole'))->toBeFalse();

    $c->set('class', $this->five->id)->set('section', $this->a->id);
    expect($c->viewData('rows')->count())->toBe(58)
        ->and($c->viewData('whole'))->toBeTrue();

    // A class that runs no sections is one section already.
    $c->set('class', $this->six->id);
    expect($c->viewData('whole'))->toBeTrue();
});

// -------------------------------------------------------- empty states

it('says so, with the way to Give fees, when nobody has a fee this session', function () {
    FeeAssignment::query()->update(['status' => FeeAssignment::CANCELLED]);

    // No class picked: the class fee chart (Assign to students is hidden, 2026-10-14).
    Livewire::test(FeeOverview::class)
        ->assertSee('No fees assigned yet')
        ->assertSeeHtml('href="'.e(route('fees.setup')).'"')
        ->assertDontSeeHtml('dusk="overview-table"');
});

// ------------------------------------------------------------- export

it('downloads the filtered list as Excel, with the columns the office asked for', function () {
    Livewire::test(FeeOverview::class)
        ->set('class', $this->five->id)
        ->call('export')
        ->assertFileDownloaded('fees-who-pays-what-'.now()->format('Y-m-d').'.xlsx');

    $export = app(FeeOverviewExportService::class);
    expect($export->headings())->toBe([
        'Admission no', 'Student', 'Class', 'Section', 'Roll no', 'Fee groups', 'Heads', 'Payable', 'Paid', 'Due now',
    ]);

    $rows = app(FeeOverviewService::class)->rows($this->session, $this->six->id);
    $sheet = collect(iterator_to_array($export->rows($rows), false))
        ->map(fn (array $cells) => array_combine($export->headings(), $cells))
        ->keyBy('Student');

    expect($sheet['Dev Test'])->toMatchArray([
        'Admission no' => $this->dev->admission_no,
        'Class' => 'Class VI',
        'Section' => null,
        'Roll no' => '3',
        'Fee groups' => 'Joining kit',
        'Heads' => 'Tuition 20,000; Transport fee 6,000',
        'Payable' => 26000.0,
        'Paid' => 0.0,
        'Due now' => 6500.0,
    ])->and($sheet['Esha Test']['Fee groups'])->toBeNull();
});

// -------------------------------------------------------- permissions

it('refuses somebody without Fee setup, on the page and on the component', function () {
    $user = foUserWith(['fees.collect']);

    $this->actingAs($user)->get('/fees/setup?tab=overview')->assertForbidden();

    Livewire::actingAs($user)->test(FeeOverview::class)->assertForbidden();
});

it('lets a view-only Fee setup role see it and export it', function () {
    $user = foUserWith(['fees.setup']);

    $this->actingAs($user)->get('/fees/setup?tab=overview')->assertOk();

    Livewire::actingAs($user)
        ->test(FeeOverview::class)
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded('fees-who-pays-what-'.now()->format('Y-m-d').'.xlsx');
});

it('offers the Collect fees link only to somebody who may collect', function () {
    Livewire::actingAs(foUserWith(['fees.setup']))
        ->test(FeeOverview::class)
        ->assertDontSeeHtml('dusk="collect-'.$this->asha->id.'"');

    Livewire::actingAs($this->admin)
        ->test(FeeOverview::class)
        ->assertSeeHtml(e(route('fees.collect', ['student' => $this->asha->id])))
        ->assertDontSeeHtml('dusk="collect-'.$this->chetan->id.'"');
});

// ------------------------------------------------------------- unassigning

/** Bina's (or anybody's) active assignment ids from one group, or given on their own. */
function foAssignment(Student $student, ?FeeGroup $group = null): int
{
    return (int) FeeAssignment::query()->where('student_id', $student->id)->active()
        ->where('fee_group_id', $group?->id)->orderBy('id')->value('id');
}

it('offers × to unassign only while nothing has been collected from the student', function () {
    $screen = Livewire::test(FeeOverview::class);

    // Bina and Dev have paid nothing: a × on the group chip, and on Dev's own head.
    $screen->assertSeeHtml('dusk="unassign-'.$this->bina->id.'-'.foAssignment($this->bina, $this->junior).'"')
        ->assertSeeHtml('dusk="unassign-'.$this->dev->id.'-'.foAssignment($this->dev).'"')
        // Asha has paid: no ×, a lock and the way out instead.
        ->assertDontSeeHtml('dusk="unassign-'.$this->asha->id.'-')
        ->assertSeeHtml('dusk="locked-'.$this->asha->id.'"')
        ->assertSee('Fee collected — cancel the receipt in Collect fees to change');
});

it('unassigns a whole group after a confirm that names the fee, the student and the money', function () {
    Livewire::test(FeeOverview::class)
        ->call('confirmUnassign', $this->bina->id, foAssignment($this->bina, $this->junior))
        ->assertSee('Unassign Class I-V fee from Bina Test?')
        ->assertSee('Its 2 heads and their unpaid charges (₹36,000) are reversed.')
        ->call('unassign')
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('unassignStudent', null);

    expect(FeeAssignment::where('student_id', $this->bina->id)->active()->count())->toBe(0)
        // Reversed, not deleted.
        ->and(FeeAssignment::where('student_id', $this->bina->id)->count())->toBe(2);
});

it('unassigns one head given on its own and leaves the group', function () {
    Livewire::test(FeeOverview::class)
        ->call('confirmUnassign', $this->dev->id, foAssignment($this->dev))
        ->assertSee('Unassign Transport fee from Dev Test?')
        ->call('unassign');

    expect(FeeAssignment::where('student_id', $this->dev->id)->active()->pluck('fee_group_id')->all())
        ->toBe([$this->joining->id]);
});

it('refuses to unassign from a student who has paid, and says why', function () {
    Livewire::test(FeeOverview::class)
        ->call('confirmUnassign', $this->asha->id, foAssignment($this->asha, $this->junior))
        ->call('unassign')
        ->assertDispatched('toast', variant: 'error');

    expect(FeeAssignment::where('student_id', $this->asha->id)->active()->count())->toBe(2);
});

it('offers no × to somebody who may not delete, and refuses the call', function () {
    Livewire::actingAs(foUserWith(['fees.setup']))
        ->test(FeeOverview::class)
        ->assertDontSeeHtml('dusk="unassign-')
        ->call('confirmUnassign', $this->bina->id, foAssignment($this->bina, $this->junior))
        ->call('unassign');

    expect(FeeAssignment::where('student_id', $this->bina->id)->active()->count())->toBe(2);
});

it('offers no × in a closed session', function () {
    $this->session->forceFill(['is_locked' => true])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(FeeOverview::class)->assertDontSeeHtml('dusk="unassign-');
});

// ------------------------------------------------- many at once (2026-10-15)

it('ticks students and assigns a fee group to all of them after a confirm', function () {
    Livewire::test(FeeOverview::class)
        ->assertSeeHtml('dusk="bulk-bar"')
        ->set('picked', [(string) $this->chetan->id, (string) $this->esha->id])
        ->set('bulkGroup', (string) $this->junior->id)
        ->call('askBulk', 'assign')
        ->assertSet('bulkAction', 'assign')
        ->assertSee('Assign Class I-V fee to 2 students?')
        ->call('runBulk')
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('picked', [])
        ->assertSet('bulkAction', '');

    expect(FeeAssignment::where('student_id', $this->chetan->id)->where('fee_group_id', $this->junior->id)->active()->count())->toBe(2)
        ->and(FeeAssignment::where('student_id', $this->esha->id)->where('fee_group_id', $this->junior->id)->active()->count())->toBe(2);
});

it('ticks every student the filters leave in one go, and clears the ticks', function () {
    Livewire::test(FeeOverview::class)
        ->assertSee('Select all')
        ->call('pickAll', true)
        ->assertCount('picked', 5)
        ->call('pickAll', false)
        ->assertSet('picked', [])
        // Only the filtered list, and the ticks go with the filter.
        ->set('search', 'Esha')
        ->call('pickAll', true)
        ->assertSet('picked', [(string) $this->esha->id])
        ->call('clearFilters')
        ->assertSet('picked', []);
});

it('unassigns a group from the ticked students, keeping it on one who has paid', function () {
    Livewire::test(FeeOverview::class)
        ->set('picked', [(string) $this->asha->id, (string) $this->bina->id, (string) $this->chetan->id])
        ->set('bulkGroup', (string) $this->junior->id)
        ->call('askBulk', 'unassign')
        ->assertSee('Unassign Class I-V fee from 3 students?')
        ->call('runBulk')
        ->assertDispatched('toast', variant: 'success')
        // Asha has paid: named, and she keeps it.
        ->assertDispatched('toast', variant: 'error');

    expect(FeeAssignment::where('student_id', $this->bina->id)->active()->count())->toBe(0)
        ->and(FeeAssignment::where('student_id', $this->asha->id)->active()->count())->toBe(2);
});

it('gives a group kept for some classes only to students in them', function () {
    app(FeeGroupService::class)->setClasses($this->junior, [$this->five->id]);

    Livewire::test(FeeOverview::class)
        ->set('picked', [(string) $this->chetan->id, (string) $this->esha->id])
        ->set('bulkGroup', (string) $this->junior->id)
        ->call('askBulk', 'assign')
        ->call('runBulk')
        ->assertDispatched('toast', variant: 'error');

    expect(FeeAssignment::where('student_id', $this->chetan->id)->where('fee_group_id', $this->junior->id)->active()->count())->toBe(2)
        ->and(FeeAssignment::where('student_id', $this->esha->id)->where('fee_group_id', $this->junior->id)->active()->count())->toBe(0);
});

it('asks for the students and the fee group before it asks anything else', function () {
    Livewire::test(FeeOverview::class)
        ->call('askBulk', 'assign')
        ->assertDispatched('toast', variant: 'error')
        ->assertSet('bulkAction', '')
        ->set('picked', [(string) $this->chetan->id])
        ->call('askBulk', 'assign')
        ->assertHasErrors('bulkGroup')
        ->assertSet('bulkAction', '');
});

it('drops the ticks when the filters change', function () {
    Livewire::test(FeeOverview::class)
        ->set('picked', [(string) $this->chetan->id])
        ->set('class', $this->six->id)
        ->assertSet('picked', []);
});

it('shows no ticks to somebody who may neither assign nor unassign, and refuses the call', function () {
    Livewire::actingAs(foUserWith(['fees.setup']))
        ->test(FeeOverview::class)
        ->assertDontSeeHtml('dusk="bulk-bar"')
        ->assertDontSeeHtml('dusk="pick-')
        ->set('picked', [(string) $this->bina->id])
        ->set('bulkGroup', (string) $this->junior->id)
        ->call('askBulk', 'unassign')
        ->assertSet('bulkAction', '');

    expect(FeeAssignment::where('student_id', $this->bina->id)->active()->count())->toBe(2);
});
