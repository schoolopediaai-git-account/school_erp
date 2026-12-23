<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\ClassFeeChart;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\GiveFees;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeChartClassService;
use App\Services\FeeGroupService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| The class fee chart (Fee setup -> Class fee chart): the paper fee chart on
| screen, checked by the Excel import's rules (FeeSheetService::checkGrid)
| and saved into each class's fee group; and "Start like most schools".
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'St. Joseph First Step School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->pgroup = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'PG', 'name' => 'P.Group', 'sequence' => 1]);
    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->three = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'III', 'name' => 'Class III', 'sequence' => 30]);
    $this->four = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IV', 'name' => 'Class IV', 'sequence' => 40]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->sheets = app(FeeSheetService::class);

    $this->travelTo('2026-05-15 10:00:00');
});

/** Quarterly tuition and a one-time admission fee, as the paper chart has them. */
function fcSetUpFees(): void
{
    $t = test();
    $t->quarterly = $t->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $t->fees->generateInstalments($t->quarterly, $t->session, '2026-04-10');
    foreach (['April-June', 'July-Sept', 'Oct-Dec', 'Jan-Mar'] as $i => $name) {
        FeePlanInstalment::query()->where('fee_plan_id', $t->quarterly->id)->where('seq', $i + 1)->update(['name' => $name]);
    }

    $t->once = $t->fees->savePlan(['code' => 'ONE', 'name' => 'One-time', 'cycle' => FeePlan::ONE_TIME]);
    $t->fees->generateInstalments($t->once, $t->session, '2026-04-10');

    $t->admission = $t->fees->saveHead(['code' => 'ADM', 'name' => 'Admission Fee', 'kind_code' => 'ADMISSION', 'applies_to_code' => 'NEW', 'charge_once' => true, 'sort_order' => 1, 'amount' => 4500, 'fee_plan_id' => $t->once->id]);
    $t->tuition = $t->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $t->quarterly->id]);
}

/** A class's row as the screen sends it: admission, then four quarters. */
function fcRow(int|string $admission, int|string ...$quarters): array
{
    $t = test();
    $quarters = count($quarters) === 1 ? array_fill(0, 4, $quarters[0]) : $quarters;
    $row = ['h'.$t->admission->id => (string) $admission];

    foreach ($quarters as $i => $amount) {
        $row['h'.$t->tuition->id.'-'.($i + 1)] = (string) $amount;
    }

    return $row;
}

function fcGroupAmounts(FeeGroup $group): array
{
    return $group->fresh()->heads->mapWithKeys(fn ($h) => [$h->name => (float) $h->pivot->amount])->all();
}

function fcLinkedGroup(string $name, array $classes, array $amounts): FeeGroup
{
    $group = test()->groups->saveGroup(['name' => $name]);

    foreach ($amounts as $headId => $amount) {
        test()->groups->setGroupHead($group, $headId, $amount);
    }

    foreach ($classes as $class) {
        FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $class->id]);
    }

    return $group;
}

function fcClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

// ================================================================ grid

it('shows every class on the chart with today\'s amounts, the heads over their instalments, and the totals', function () {
    fcSetUpFees();
    fcLinkedGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);
    app(FeeChartClassService::class)->add([$this->pgroup->id, $this->three->id, $this->four->id], $this->session);

    $chart = $this->sheets->chart($this->session);

    expect(array_column($chart['columns'], 'key'))->toBe([
        'h'.$this->admission->id,
        'h'.$this->tuition->id.'-1', 'h'.$this->tuition->id.'-2', 'h'.$this->tuition->id.'-3', 'h'.$this->tuition->id.'-4',
    ])
        ->and($chart['columns'][1])->toMatchArray(['head' => 'Tuition Fee', 'instalment' => 'April-June', 'parts' => 4])
        ->and($chart['columns'][0])->toMatchArray(['head' => 'Admission Fee', 'instalment' => null, 'applies_to' => 'NEW'])
        ->and(array_column($chart['rows'], 'class'))->toBe(['P.Group', 'Class I', 'Class III', 'Class IV'])
        ->and($chart['rows'][1]['values'])->toBe(fcRowFloats(4500, 6900))
        ->and($chart['rows'][0]['values'])->toBe(fcRowFloats(0, 0));

    Livewire::test(ClassFeeChart::class)
        ->assertSet('original.'.$this->one->id.'.h'.$this->tuition->id.'-2', 6900.0)
        ->assertSee('St. Joseph First Step School')
        ->assertSee('Fees for session 2026-27')
        ->assertSee('Tuition Fee')
        ->assertSee('April-June')
        ->assertSee('Existing student')
        ->assertSee('New student')
        ->assertSee('New admissions only')
        ->assertSeeHtml('data-print-only')
        ->assertDontSee('Download template');

    // The Excel shortcuts sit in the page header, not on the chart.
    Livewire::test(FeeSetup::class)
        ->assertSee('Excel')
        ->assertSee('Download template')
        ->assertSee('Fill from Excel');
});

it('shows only the classes put on the chart', function () {
    fcSetUpFees();
    fcLinkedGroup('Class III Fee', [$this->three], [$this->tuition->id => 28000]);

    expect(array_column($this->sheets->chart($this->session)['rows'], 'class'))->toBe(['Class III']);

    // A retired group's class is off the chart.
    fcLinkedGroup('Old Fee', [$this->four], [])->update(['is_active' => false]);

    expect(array_column($this->sheets->chart($this->session)['rows'], 'class'))->toBe(['Class III'])
        ->and(app(FeeChartClassService::class)->addable())->toBe([
            $this->pgroup->id => 'P.Group', $this->one->id => 'Class I', $this->four->id => 'Class IV',
        ]);
});

function fcRowFloats(float $admission, float $quarter): array
{
    return array_map('floatval', fcRow($admission, $quarter));
}

it('is the first tab on Fee setup, before Late fee and Who pays what', function () {
    fcSetUpFees();

    $html = Livewire::test(FeeSetup::class)
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->assertSeeLivewire(ClassFeeChart::class)
        ->assertDontSee('Heads and dates')
        ->html();

    // Assign to students is hidden from the tab bar (owner, 2026-10-14); the
    // late fee is in Settings, not a tab (2026-11-24).
    expect(strpos($html, 'dusk="tab-chart"'))->toBeLessThan(strpos($html, 'dusk="tab-overview"'))
        ->and(str_contains($html, 'dusk="tab-fine"'))->toBeFalse()
        ->and(str_contains($html, 'dusk="tab-students"'))->toBeFalse();

    // The old wizard's links land on the chart.
    Livewire::withQueryParams(['tab' => 'lists', 'step' => 2])->test(FeeSetup::class)
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->assertSeeLivewire(ClassFeeChart::class);
});

it('saves typed amounts: a fee group per class, linked to it, the year\'s amount', function () {
    fcSetUpFees();

    $component = Livewire::test(ClassFeeChart::class)
        ->call('check', [
            $this->pgroup->id => fcRow(0, 3600),
            $this->one->id => fcRow('4,500', 6900),
            $this->three->id => fcRow(0, 0),
            $this->four->id => fcRow(0, 0),
        ])
        ->assertSet('problems', [])
        ->assertSet('preview.creates', 2)
        ->assertSee('Save these fees?')
        ->assertSee('2 fee groups are made.')
        ->assertSee('₹32,100');

    expect(FeeGroup::count())->toBe(0);

    $component->call('save')
        ->assertSet('preview', null)
        ->assertDispatched('fee-chart-saved')
        ->assertDispatched('toast')
        ->assertSet('original.'.$this->one->id.'.h'.$this->tuition->id.'-1', 6900.0);

    $one = FeeGroup::where('name', 'Class I Fee')->firstOrFail();
    expect(fcGroupAmounts($one))->toBe(['Admission Fee' => 4500.0, 'Tuition Fee' => 27600.0])
        ->and($one->classes->pluck('name')->all())->toBe(['Class I'])
        ->and(fcGroupAmounts(FeeGroup::where('name', 'P.Group Fee')->firstOrFail()))->toBe(['Tuition Fee' => 14400.0])
        ->and(FeeGroup::count())->toBe(2)
        ->and(ActivityLog::where('action', 'fee.sheet_imported')->count())->toBe(1);

    // Typed again unchanged: nothing to save, nothing opens.
    Livewire::test(ClassFeeChart::class)
        ->call('check', [$this->one->id => fcRow(4500, 6900)])
        ->assertSet('preview', null)
        ->assertDispatched('toast');

    // A change to a saved group updates it in place.
    Livewire::test(ClassFeeChart::class)
        ->call('check', [$this->one->id => fcRow(4500, 7500)])
        ->assertSet('preview.updates', 1)
        ->call('save');

    expect(fcGroupAmounts($one))->toBe(['Admission Fee' => 4500.0, 'Tuition Fee' => 30000.0])
        ->and(FeeGroup::count())->toBe(2);
});

it('marks the cells of uneven instalments and of text, and saves nothing', function () {
    fcSetUpFees();

    $component = Livewire::test(ClassFeeChart::class);
    $problems = $component->instance()->check([
        $this->one->id => fcRow(4500, 6900, 6900, 7000, 6900),
        $this->three->id => fcRow('five thousand', 7500),
    ], $this->sheets);

    expect($problems)->toHaveCount(2)
        ->and($problems[0])->toMatchArray([
            'class_id' => $this->one->id, 'head_id' => $this->tuition->id, 'key' => null,
            'message' => 'Tuition Fee for Class I: every instalment must be the same amount (the ERP splits the year evenly).',
        ])
        ->and($problems[0]['fix'])->toContain('₹6,925')
        ->and($problems[1])->toMatchArray([
            'class_id' => $this->three->id, 'key' => 'h'.$this->admission->id,
            'message' => 'Admission Fee for Class III: "five thousand" is not an amount.',
        ]);

    $component->call('check', [$this->one->id => fcRow(4500, 6900, 6900, 7000, 6900)])
        ->assertSet('preview', null)
        ->assertSet('problems.0.class_id', $this->one->id);

    expect(FeeGroup::count())->toBe(0);
});

it('takes a head out of a class\'s group on 0 when nobody was billed on it', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);

    Livewire::test(ClassFeeChart::class)
        ->call('check', [$this->one->id => fcRow('', 6900)])
        ->assertSet('preview.updates', 1)
        ->call('save');

    expect(fcGroupAmounts($group))->toBe(['Tuition Fee' => 27600.0]);

    // Billed through the group (owner, 2026-11-18): 0 is no longer refused -
    // the head comes off the student, who paid nothing on it.
    $student = Student::factory()->admittedOn('2024-04-01')->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Test', 'category_code' => 'GEN']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id, 'school_class_id' => $this->one->id, 'status' => 'ACTIVE']);
    $this->groups->syncGroup($this->session, $group->id, [$student->id], [$student->id]);

    $page = Livewire::test(ClassFeeChart::class);
    $problems = $page->instance()->check([$this->one->id => fcRow(0, 0)], $this->sheets);

    expect($problems)->toBe([])
        ->and($page->instance()->preview['spread'])->toBe(['changed' => 1, 'kept' => 0]);

    $page->instance()->save($this->sheets);

    expect((float) FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount'))->toBe(0.0);
});

it('keeps classes sharing a fee group on one amount, the untouched class included', function () {
    fcSetUpFees();
    $senior = fcLinkedGroup('CLASS (III-IV) FEE', [$this->three, $this->four], [$this->admission->id => 4500, $this->tuition->id => 28000]);

    // Only Class IV typed: Class III comes in at today's ₹28,000.
    $problems = Livewire::test(ClassFeeChart::class)->instance()->check([$this->four->id => fcRow(4500, 8000)], $this->sheets);

    expect(array_column($problems, 'message'))->toBe([
        'Class III and Class IV share the fee group "CLASS (III-IV) FEE", so their Tuition Fee must be the same. Class III has ₹28,000.00, Class IV has ₹32,000.00.',
    ])->and($problems[0]['class_id'])->toBe($this->four->id);

    // Both typed the same: one change to the shared group.
    Livewire::test(ClassFeeChart::class)
        ->call('check', [$this->three->id => fcRow(4500, 7500), $this->four->id => fcRow(4500, 7500)])
        ->assertSet('preview.updates', 1)
        ->call('save');

    expect(fcGroupAmounts($senior))->toBe(['Admission Fee' => 4500.0, 'Tuition Fee' => 30000.0]);
});

it('leaves heads for chosen students only off the chart', function () {
    fcSetUpFees();
    $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport Fee', 'kind_code' => 'TRANSPORT', 'applies_to_code' => 'CHOSEN', 'sort_order' => 3, 'amount' => 12000, 'fee_plan_id' => $this->quarterly->id]);

    $chart = $this->sheets->chart($this->session);

    expect(array_column($chart['columns'], 'head'))->not->toContain('Transport Fee');
    Livewire::test(ClassFeeChart::class)->assertDontSee('Transport Fee');

    // Sent anyway, it is refused, not saved.
    $row = fcRow(4500, 6900) + ['h999999-1' => '100'];
    $problems = Livewire::test(ClassFeeChart::class)->instance()->check([$this->one->id => $row], $this->sheets);
    expect($problems[0]['message'])->toBe('The fee heads changed while you were typing.')
        ->and(FeeGroup::count())->toBe(0);
});

// ========================================================= quick start

it('starts an empty school like most schools: two plans and two heads, once', function () {
    Livewire::test(ClassFeeChart::class)
        ->assertSee('Start like most schools')
        ->assertSee('Or add a fee head yourself')
        ->call('askQuickStart')
        ->assertSee('Set up the usual fees?')
        ->call('quickStart')
        ->assertSet('confirmingStart', false)
        ->assertDispatched('toast')
        ->assertDontSee('Start like most schools')
        // No class is on the chart yet: picking them is the next job.
        ->assertSee('Add your classes')
        ->assertSeeHtml('data-chart-state="no-classes"')
        ->assertSeeHtml('dusk="add-class-pick"')
        ->set('adding', [$this->one->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'success')
        ->assertSee('April-June')
        ->assertSee('Jan-Mar');

    $quarterly = FeePlan::where('name', 'Quarterly')->firstOrFail();
    $once = FeePlan::where('name', 'One time')->firstOrFail();

    expect($quarterly->cycle)->toBe(FeePlan::QUARTERLY)
        ->and($quarterly->instalments()->orderBy('seq')->get()->map(fn ($i) => [$i->name, $i->due_date->toDateString()])->all())->toBe([
            ['April-June', '2026-04-10'], ['July-Sept', '2026-07-10'], ['Oct-Dec', '2026-10-10'], ['Jan-Mar', '2027-01-10'],
        ])
        ->and($once->cycle)->toBe(FeePlan::ONE_TIME)
        ->and($once->instalments()->pluck('due_date')->map->toDateString()->all())->toBe(['2026-04-01']);

    $tuition = FeeHead::where('name', 'Tuition Fee')->firstOrFail();
    $admission = FeeHead::where('name', 'Admission Fee')->firstOrFail();

    expect($tuition->kind_code)->toBe('TUITION')
        ->and((int) $tuition->fee_plan_id)->toBe($quarterly->id)
        ->and($tuition->applies_to)->toBe(FeeHead::FOR_EVERYONE)
        ->and((bool) $tuition->charge_once)->toBeFalse()
        ->and($admission->kind_code)->toBe('ADMISSION')
        ->and((int) $admission->fee_plan_id)->toBe($once->id)
        ->and($admission->applies_to)->toBe(FeeHead::FOR_NEW_ADMISSIONS)
        ->and((bool) $admission->charge_once)->toBeTrue()
        ->and(array_column($this->sheets->chart($this->session)['columns'], 'head'))->toBe(['Admission Fee', 'Tuition Fee', 'Tuition Fee', 'Tuition Fee', 'Tuition Fee']);

    // A second press makes nothing.
    Livewire::test(ClassFeeChart::class)->call('quickStart')->assertDispatched('toast', variant: 'error');

    expect(FeePlan::count())->toBe(2)
        ->and(FeeHead::query()->chargeable()->count())->toBe(2);
});

it('does not offer the quick start once heads or plans exist', function () {
    $monthly = $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);

    // A plan, no head.
    Livewire::test(ClassFeeChart::class)
        ->assertDontSee('Start like most schools')
        ->assertSee('No fee head is on the chart yet. Add one with + Fee head.');

    // A head whose plan has no dates this session.
    $this->fees->saveHead(['code' => 'CMP', 'name' => 'Computer Fee', 'kind_code' => 'OTHER', 'fee_plan_id' => $monthly->id]);

    Livewire::test(ClassFeeChart::class)
        ->assertDontSee('Start like most schools')
        ->assertSeeHtml('data-chart-state="no-columns"')
        ->assertSee('No fee head is ready.');
});

// =================================================== closed, rights, schools

it('is read only in a closed session', function () {
    fcSetUpFees();
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    Livewire::test(ClassFeeChart::class)
        ->assertSee('The chart is read only.')
        ->assertDontSee('dusk="chart-save"', false)
        ->assertDontSee('Fill from Excel')
        ->call('check', [$this->one->id => fcRow(4500, 6900)])
        ->assertSet('preview', null)
        ->assertDispatched('toast', variant: 'error');

    expect(FeeGroup::count())->toBe(0);
});

it('needs Fee setup to look, Edit to save, Add to make a group or start', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 24000]);

    // No Fee setup at all: 403 on the page and on the component.
    $this->actingAs(fcClerk(['dashboard.view']));
    $this->get(route('fees.setup', ['tab' => 'chart']))->assertForbidden();
    Livewire::test(ClassFeeChart::class)->assertForbidden();

    // Look only.
    $this->actingAs(fcClerk(['fees.setup']));
    Livewire::test(ClassFeeChart::class)
        ->assertSee('changing fees needs the Edit permission')
        ->call('check', [$this->one->id => fcRow(0, 7500)])
        ->assertSet('preview', null)
        ->assertDispatched('toast', variant: 'error');

    // Edit without Add: a change to a group is fine, a new group is not.
    $this->actingAs(fcClerk(['fees.setup', 'fees.setup:edit']));
    Livewire::test(ClassFeeChart::class)
        ->call('check', [$this->three->id => fcRow(0, 7500)])
        ->assertSet('preview', null)
        ->assertDispatched('toast', variant: 'error')
        ->call('check', [$this->one->id => fcRow(0, 7500)])
        ->assertSet('preview.updates', 1)
        ->call('save')
        ->call('quickStart')
        ->assertDispatched('toast', variant: 'error');

    expect(fcGroupAmounts($group))->toBe(['Tuition Fee' => 30000.0])
        ->and(FeeGroup::count())->toBe(1);
});

it('does not see another school\'s classes, heads or groups', function () {
    fcSetUpFees();
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherClass = SchoolClass::create(['school_id' => $other->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    FeeHead::create([
        'school_id' => $other->id, 'code' => 'CMP', 'name' => 'Computer Fee', 'kind_id' => $this->tuition->kind_id,
        'applies_to_id' => $this->tuition->applies_to_id, 'amount' => 100, 'fee_plan_id' => $this->quarterly->id, 'is_active' => true,
    ]);

    $chart = $this->sheets->chart($this->session);

    expect(array_column($chart['rows'], 'class'))->not->toContain('Class IX')
        ->and(array_column($chart['columns'], 'head'))->not->toContain('Computer Fee');

    $problems = Livewire::test(ClassFeeChart::class)->instance()->check([$otherClass->id => fcRow(4500, 6900)], $this->sheets);

    expect($problems[0]['message'])->toBe('A class on the chart is no longer in use.')
        ->and(FeeGroupClass::query()->withoutGlobalScopes()->where('school_class_id', $otherClass->id)->exists())->toBeFalse(); // scope-exempt: proving the other school is untouched
});

// ============================================================ classes

function fcStudent(SchoolClass $class, string $first): Student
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

/** @return list<int> the classes linked to the group */
function fcClassesOf(FeeGroup $group): array
{
    return FeeGroupClass::query()->where('fee_group_id', $group->id)->orderBy('school_class_id')->pluck('school_class_id')->map(fn ($id) => (int) $id)->all();
}

it('adds several classes at once, each with its own linked group, in the school\'s class order', function () {
    fcSetUpFees();

    Livewire::test(ClassFeeChart::class)
        ->assertSeeHtml('data-chart-state="no-classes"')
        ->assertSeeHtml('dusk="add-class-pick"')
        ->assertSeeHtml('dusk="add-class"')
        ->set('adding', [(string) $this->four->id, (string) $this->one->id])
        ->call('addClasses')
        ->assertHasNoErrors()
        ->assertSet('adding', [])
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('original.'.$this->one->id.'.h'.$this->tuition->id.'-1', 0.0)
        ->assertSeeHtml('data-fee-chart');

    $one = FeeGroup::where('name', 'Class I Fee')->firstOrFail();
    $four = FeeGroup::where('name', 'Class IV Fee')->firstOrFail();

    expect(fcClassesOf($one))->toBe([$this->one->id])
        ->and(fcClassesOf($four))->toBe([$this->four->id])
        ->and($one->heads()->count())->toBe(0)
        ->and(FeeGroup::count())->toBe(2)
        ->and(array_column($this->sheets->chart($this->session)['rows'], 'class'))->toBe(['Class I', 'Class IV'])
        ->and(app(FeeChartClassService::class)->addable())->toBe([$this->pgroup->id => 'P.Group', $this->three->id => 'Class III'])
        ->and(ActivityLog::where('action', 'fee.chart_classes_added')->count())->toBe(1);

    // A class already on the chart is skipped; a name a tick group holds gets a number.
    $this->groups->saveGroup(['name' => 'P.Group Fee']);

    Livewire::test(ClassFeeChart::class)
        ->set('adding', [$this->one->id, $this->pgroup->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'success');

    expect(fcClassesOf(FeeGroup::where('name', 'P.Group Fee 2')->firstOrFail()))->toBe([$this->pgroup->id])
        ->and(FeeGroup::where('name', 'P.Group Fee')->firstOrFail()->classes()->count())->toBe(0)
        ->and(FeeGroupClass::where('school_class_id', $this->one->id)->count())->toBe(1)
        ->and(array_column($this->sheets->chart($this->session)['rows'], 'class'))->toBe(['P.Group', 'Class I', 'Class IV']);

    // Only classes already on it: nothing made, and the toast says so.
    $groups = FeeGroup::count();

    Livewire::test(ClassFeeChart::class)
        ->set('adding', [$this->one->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'info');

    expect(FeeGroup::count())->toBe($groups);
});

it('asks for a class to be ticked before Add', function () {
    fcSetUpFees();

    Livewire::test(ClassFeeChart::class)
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'info');

    expect(FeeGroup::count())->toBe(0)
        ->and(FeeGroupClass::count())->toBe(0);
});

it('refuses another school\'s class, linking nothing', function () {
    fcSetUpFees();
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherClass = SchoolClass::create(['school_id' => $other->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);

    Livewire::test(ClassFeeChart::class)
        ->set('adding', [$this->one->id, $otherClass->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'error');

    expect(FeeGroup::count())->toBe(0)
        ->and(FeeGroupClass::query()->withoutGlobalScopes()->count())->toBe(0); // scope-exempt: proving no school got a link
});

it('takes a class off the chart, and its group with it when no other class uses it', function () {
    fcSetUpFees();
    app(FeeChartClassService::class)->add([$this->one->id], $this->session);
    $one = FeeGroup::where('name', 'Class I Fee')->firstOrFail();

    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->one->id)
        ->assertSet('confirmingRemove', $this->one->id)
        ->call('removeClass')
        ->assertSet('confirmingRemove', null)
        ->assertDispatched('toast', variant: 'success')
        ->assertSeeHtml('data-chart-state="no-classes"');

    expect(FeeGroup::find($one->id))->toBeNull()
        ->and(FeeGroupClass::count())->toBe(0)
        ->and($this->sheets->chart($this->session)['rows'])->toBe([])
        ->and(ActivityLog::where('action', 'fee.chart_class_removed')->count())->toBe(1);

    // A class not on the chart: nothing waits on a yes.
    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->three->id)
        ->assertSet('confirmingRemove', null);
});

it('keeps a group shared with another class, linked to that class', function () {
    fcSetUpFees();
    $senior = fcLinkedGroup('CLASS (III-IV) FEE', [$this->three, $this->four], [$this->tuition->id => 28000]);

    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->three->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'success');

    expect((bool) $senior->fresh()->is_active)->toBeTrue()
        ->and(fcClassesOf($senior))->toBe([$this->four->id])
        ->and(fcGroupAmounts($senior))->toBe(['Tuition Fee' => 28000.0])
        ->and(array_column($this->sheets->chart($this->session)['rows'], 'class'))->toBe(['Class IV']);
});

it('retires the group of a class given it in an earlier session', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    $asha = fcStudent($this->one, 'Asha');
    $this->groups->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);

    $lastYear = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    // Fixture only: the assignment is moved back a year, as if given then.
    DB::table('fee_assignments')->where('fee_group_id', $group->id)->update(['academic_session_id' => $lastYear->id]);

    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->one->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'success');

    expect(FeeGroup::find($group->id))->not->toBeNull()
        ->and((bool) FeeGroup::find($group->id)->is_active)->toBeFalse()
        ->and(FeeGroupClass::where('school_class_id', $this->one->id)->exists())->toBeFalse()
        ->and(app(FeeChartClassService::class)->addable())->toHaveKey($this->one->id);
});

it('refuses to take a class off while its students were given fees through its group this session', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    $asha = fcStudent($this->one, 'Asha');
    $this->groups->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);

    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->one->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'error');

    expect(fcClassesOf($group))->toBe([$this->one->id])
        ->and((bool) $group->fresh()->is_active)->toBeTrue()
        ->and(ActivityLog::where('action', 'fee.chart_class_removed')->count())->toBe(0);

    try {
        app(FeeChartClassService::class)->remove($this->one->id, $this->session);
        $message = null;
    } catch (DomainRefusal $refusal) {
        $message = $refusal->getMessage();
    }

    expect($message)->toStartWith('Class I cannot come off the chart: 1 student was given fees through "Class I Fee" this session.');

    // Taken off the student, the class may come off - its group is retired, not deleted.
    $this->groups->syncGroup($this->session, $group->id, [$asha->id], []);

    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->one->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'success');

    expect(FeeGroupClass::where('school_class_id', $this->one->id)->exists())->toBeFalse()
        ->and((bool) $group->fresh()->is_active)->toBeFalse();
});

it('needs Add to add a class and Delete to take one off', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);

    // Edit only: neither.
    $this->actingAs(fcClerk(['fees.setup', 'fees.setup:edit']));
    Livewire::test(ClassFeeChart::class)
        ->assertDontSeeHtml('dusk="add-class-pick"')
        ->assertDontSeeHtml('dusk="open-class-fees"')
        ->set('adding', [$this->three->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'error')
        ->call('askRemoveClass', $this->one->id)
        ->assertSet('confirmingRemove', null)
        ->call('removeClass');

    expect(FeeGroup::count())->toBe(1)
        ->and(fcClassesOf($group))->toBe([$this->one->id]);

    // Add without Delete: adds, cannot take off.
    $this->actingAs(fcClerk(['fees.setup', 'fees.setup:add']));
    Livewire::test(ClassFeeChart::class)
        ->assertSeeHtml('dusk="add-class-pick"')
        ->assertSeeHtml('dusk="open-class-fees"')
        ->set('adding', [$this->three->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'success')
        ->call('askRemoveClass', $this->one->id)
        ->assertDispatched('toast', variant: 'error')
        ->assertSet('confirmingRemove', null);

    expect(fcClassesOf($group))->toBe([$this->one->id])
        ->and(FeeGroupClass::where('school_class_id', $this->three->id)->exists())->toBeTrue();

    // Delete: the class comes off.
    $this->actingAs(fcClerk(['fees.setup', 'fees.setup:delete']));
    Livewire::test(ClassFeeChart::class)
        ->call('askRemoveClass', $this->three->id)
        ->assertSet('confirmingRemove', $this->three->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'success');

    expect(FeeGroupClass::where('school_class_id', $this->three->id)->exists())->toBeFalse();
});

it('adds and takes off no class in a closed session', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    Livewire::test(ClassFeeChart::class)
        ->assertDontSeeHtml('dusk="add-class-pick"')
        ->assertDontSeeHtml('dusk="open-class-fees"')
        ->set('adding', [$this->three->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'error')
        ->call('askRemoveClass', $this->one->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'error');

    expect(FeeGroup::count())->toBe(1)
        ->and(fcClassesOf($group))->toBe([$this->one->id]);

    Livewire::test(ClassFeeChart::class)
        ->assertSee('pickable: false', false)
        ->assertDontSeeHtml('dusk="pick-all-classes"');

    $asha = fcStudent($this->one, 'Asha');

    Livewire::withQueryParams(['classes' => (string) $this->one->id])->test(GiveFees::class)
        ->assertSee('so no fees can be given in it')
        ->assertDontSeeHtml('dusk="save-ticks"')
        ->set('ticked', [$asha->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(fn () => $this->groups->assignClasses($this->session->refresh(), [$this->one->id]))->toThrow(DomainRefusal::class);
    expect(FeeDemand::count())->toBe(0);
});

it('shows the class picker on the "Add your classes" card, and the reason when Add is missing', function () {
    fcSetUpFees();

    Livewire::test(ClassFeeChart::class)
        ->assertSee('Add your classes')
        ->assertSee('Which classes go on the chart?')
        ->assertSeeHtml('dusk="add-class-pick"')
        ->assertSee('P.Group')
        ->assertDontSeeHtml('dusk="chart-save"');

    $this->actingAs(fcClerk(['fees.setup']));
    Livewire::test(ClassFeeChart::class)
        ->assertSee('Add your classes')
        ->assertDontSeeHtml('dusk="add-class-pick"')
        ->assertSee('Adding classes needs the Add permission on Fee setup.');
});

it('offers tick boxes and Assign fees to students beside Save, waiting for a Save and a tick', function () {
    fcSetUpFees();
    fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);

    Livewire::test(ClassFeeChart::class)
        ->assertSee('pickable: true', false)
        ->assertSeeHtml('dusk="pick-all-classes"')
        ->assertSeeHtml('dusk="open-class-fees"')
        ->assertSee('Assign fees to students')
        ->assertSee('Tick the classes first')
        ->assertSee('Save the fees first')
        // The unsaved-changes guard and the tick guard, both on the button.
        ->assertSeeHtml('x-bind:disabled="changedCount() > 0 || picked.length === 0"')
        ->assertSeeHtml('x-on:click="give()"')
        ->assertSee("giveUrl: '".str_replace('/', '\/', route('fees.setup.give'))."'", false)
        ->assertDontSee('Give class fees to all students');
});

it('opens the first ticked class, gives only the classes saved, and a second save changes nothing', function () {
    fcSetUpFees();
    $groupOne = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    $groupThree = fcLinkedGroup('Class III Fee', [$this->three], [$this->tuition->id => 30000]);
    $groupFour = fcLinkedGroup('Class IV Fee', [$this->four], [$this->tuition->id => 32000]);
    $asha = fcStudent($this->one, 'Asha');
    $bala = fcStudent($this->three, 'Bala');
    $chand = fcStudent($this->four, 'Chand');

    $page = Livewire::withQueryParams(['classes' => $this->one->id.','.$this->four->id])->test(GiveFees::class)
        ->assertSet('problem', null)
        ->assertSet('classId', $this->one->id)
        ->assertSee('Asha Test')
        ->assertDontSee('Chand Test')
        ->call('tickAll')
        ->call('save')
        ->assertDispatched('toast', variant: 'success', message: 'Fees given to 1 student. See them on Collect fees.')
        ->set('pickClass', (string) $this->four->id)
        ->assertSee('Chand Test')
        ->call('tickAll')
        ->call('save')
        ->assertDispatched('toast', variant: 'success');

    $billed = fn (Student $s) => (float) FeeDemand::where('student_id', $s->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount');

    expect(FeeAssignment::where('student_id', $asha->id)->where('fee_group_id', $groupOne->id)->active()->exists())->toBeTrue()
        ->and($billed($asha))->toBe(27600.0)
        ->and($billed($chand))->toBe(32000.0)
        // The class not saved is untouched.
        ->and(FeeAssignment::where('student_id', $bala->id)->exists())->toBeFalse()
        ->and(FeeDemand::where('student_id', $bala->id)->exists())->toBeFalse();

    // A second save changes nothing.
    $counts = [FeeDemand::count(), FeeAssignment::count()];
    $page->call('save')->assertDispatched('toast', variant: 'info');

    expect([FeeDemand::count(), FeeAssignment::count()])->toBe($counts);
});

it('refuses a class not on the chart, another school\'s class and ids that are not numbers', function () {
    fcSetUpFees();
    fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    $asha = fcStudent($this->one, 'Asha');
    fcStudent($this->three, 'Bala'); // Class III is not on the chart

    $otherSchool = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherClass = SchoolClass::query()->withoutGlobalScopes()->create(['school_id' => $otherSchool->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100]); // scope-exempt: another school's class

    foreach (['all', (string) $this->three->id, (string) $otherClass->id, '1abc', '1.5'] as $ids) {
        Livewire::withQueryParams(['classes' => $ids])->test(GiveFees::class)
            ->assertSet('classId', null)
            ->assertSet('problem', 'That class is not on the fee chart. Go back to Fee setup and pick it again.')
            ->assertSeeHtml('dusk="give-problem"')
            ->assertSee('Back to Fee setup')
            ->set('ticked', [$asha->id])
            ->call('save')
            ->assertNotDispatched('toast', variant: 'success');
    }

    // Nothing sent: the page asks for a class, and gives nothing.
    Livewire::withQueryParams(['classes' => ''])->test(GiveFees::class)
        ->assertSee('Pick a class to see its students')
        ->call('save')
        ->assertNotDispatched('toast', variant: 'success');

    expect(FeeDemand::count())->toBe(0)
        ->and(FeeAssignment::where('student_id', $asha->id)->exists())->toBeFalse();
});

it('gives nothing to a class taken off the chart after the page opened', function () {
    fcSetUpFees();
    $group = fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    $asha = fcStudent($this->one, 'Asha');

    $give = Livewire::withQueryParams(['classes' => (string) $this->one->id])->test(GiveFees::class)
        ->assertSet('problem', null);

    FeeGroupClass::where('fee_group_id', $group->id)->delete();

    $give->set('ticked', [$asha->id])->call('save')->assertNotDispatched('toast', variant: 'success');

    expect(FeeDemand::count())->toBe(0);
});

it('gives nothing without the Add permission or in a closed session, and hides the tick boxes', function () {
    fcSetUpFees();
    fcLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    fcStudent($this->one, 'Asha');

    $this->actingAs(fcClerk(['fees.setup', 'fees.setup:edit']));

    Livewire::test(ClassFeeChart::class)
        ->assertSee('pickable: false', false)
        ->assertDontSeeHtml('dusk="pick-all-classes"')
        ->assertDontSeeHtml('dusk="open-class-fees"');

    // The page opens - View is enough - but gives nothing.
    $asha = Student::where('first_name', 'Asha')->firstOrFail();

    Livewire::withQueryParams(['classes' => (string) $this->one->id])->test(GiveFees::class)
        ->assertSee('Not given yet')
        ->assertDontSeeHtml('dusk="save-ticks"')
        ->set('ticked', [$asha->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(FeeDemand::count())->toBe(0)
        ->and(FeeAssignment::count())->toBe(0);
});

it('draws the chart afresh when a head\'s Who pays changes on the head drawer (owner 2026-11-18)', function () {
    fcSetUpFees();
    fcLinkedGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);

    $page = Livewire::test(ClassFeeChart::class)->assertSee('New admissions only');
    $before = $page->html();

    // The head drawer's save: Admission Fee now paid by every student.
    $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission Fee', 'kind_code' => 'ADMISSION', 'applies_to_code' => 'ALL', 'charge_once' => true, 'sort_order' => 1, 'amount' => 4500, 'fee_plan_id' => $this->once->id], $this->admission->fresh());

    $page->dispatch('fee-setup-changed')->assertDontSee('New admissions only');

    // The grid's key moved, so the wire:ignore'd grid is drawn again.
    preg_match('/wire:key="chart-([a-f0-9]+)"/', $before, $old);
    preg_match('/wire:key="chart-([a-f0-9]+)"/', $page->html(), $new);
    expect($new[1])->not->toBe($old[1]);
});
