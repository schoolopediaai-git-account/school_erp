<?php

use App\Livewire\Fees\ClassFeeChart;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\FeeChartDrawer;
use App\Livewire\Fees\FeeOverview;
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
use App\Models\Student;
use App\Models\User;
use App\Services\FeeChartClassService;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;
use Mockery\MockInterface;

/*
| A fee chart per student (owner, 2026-11-01: "class I main kisi student ko
| ek chart type ka fees assign kar pau and kuch student ko dusre type ka").
|
| The screens: "Add class" offers a class already on another chart, as an
| extra chart; that row says "Also on <main chart>" and its × takes it off
| this chart only. The chart drawer keeps its ticks for the MAIN chart and
| lists an extra class without a tick. Give fees names the chart on the rows
| of a class on 2+ charts, and moves students between them (a chart per student) through
| FeeGroupService::changeStudentChart.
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
    $this->charts = app(FeeChartService::class);
    $this->chartClasses = app(FeeChartClassService::class);

    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-10');
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $quarterly->id]);

    // Class I and Class II on the first chart, each with its own group.
    foreach ([[$this->one, 24000], [$this->two, 30000]] as [$class, $amount]) {
        $group = $this->groups->saveGroup(['name' => $class->name.' Fee']);
        $this->groups->setGroupHead($group, $this->tuition->id, $amount);
        FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $class->id]);
    }

    $this->main = $this->charts->first();
    $this->boarders = $this->charts->create('Boarders');

    $this->travelTo('2026-05-15 10:00:00');
});

/** Class I on the Boarders chart too, priced there; its group. */
function pcsClassOneOnBoarders(int $amount = 48000): FeeGroup
{
    $t = test();
    $t->chartClasses->add([$t->one->id], $t->session, $t->boarders);

    $group = FeeGroup::query()->where('fee_chart_id', $t->boarders->id)
        ->whereHas('classes', fn ($q) => $q->where('school_classes.id', $t->one->id))
        ->firstOrFail();

    $t->groups->setGroupHead($group, $t->tuition->id, $amount);

    return $group->fresh();
}

function pcsStudent(SchoolClass $class, string $first): Student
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

function pcsMainGroup(): FeeGroup
{
    return FeeGroup::query()->where('name', 'Class I Fee')->firstOrFail();
}

function pcsClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

/**
 * The real FeeGroupService behind a proxy, so one method can be told what to
 * answer (a refusal that needs money taken) while the page reads as usual.
 */
function pcsSpyOnGroups(): MockInterface
{
    $proxy = Mockery::mock(app(FeeGroupService::class));
    app()->instance(FeeGroupService::class, $proxy);

    return $proxy;
}

function pcsGivePage()
{
    return Livewire::withQueryParams(['classes' => (string) test()->one->id])->test(GiveFees::class);
}

// ========================================================= the class chart

it('offers a class from another chart in Add class, and adds it as an extra chart', function () {
    $chart = Livewire::test(ClassFeeChart::class, ['chartId' => $this->boarders->id]);

    expect($chart->viewData('addable'))->toMatchArray([
        $this->one->id => 'Class I (also on '.$this->main->name.')',
        $this->two->id => 'Class II (also on '.$this->main->name.')',
    ]);

    $chart->set('adding', [$this->one->id])
        ->call('addClasses')
        ->assertDispatched('toast', variant: 'success')
        ->assertDispatched('toast', variant: 'info');

    expect($this->charts->extraClassIds($this->boarders))->toBe([$this->one->id])
        ->and($this->charts->chartOf($this->one->id)->id)->toBe($this->main->id)
        ->and($chart->viewData('alsoOn'))->toBe([$this->one->id => (string) $this->main->name])
        ->and(array_keys($chart->viewData('addable')))->toBe([$this->two->id]);

    // The row says nothing about the other chart (owner, 2026-11-01).
    $chart->assertDontSeeHtml('dusk="also-on-'.$this->one->id.'"');

    // The main chart's own row has no hint.
    expect(Livewire::test(ClassFeeChart::class, ['chartId' => $this->main->id])->viewData('alsoOn'))->toBe([]);
});

it('takes an extra class off its extra chart only', function () {
    pcsClassOneOnBoarders();

    Livewire::test(ClassFeeChart::class, ['chartId' => $this->boarders->id])
        ->call('askRemoveClass', $this->one->id)
        ->assertSee('Class I is taken off this chart only.')
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'success');

    expect($this->charts->extraClassIds($this->boarders))->toBe([])
        ->and($this->charts->chartOf($this->one->id)->id)->toBe($this->main->id)
        ->and($this->chartClasses->classes($this->main)->pluck('id')->all())->toContain($this->one->id);
});

it('refuses the main chart × while the class is still on an extra chart, in a toast', function () {
    pcsClassOneOnBoarders();

    Livewire::test(ClassFeeChart::class, ['chartId' => $this->main->id])
        ->call('askRemoveClass', $this->one->id)
        ->call('removeClass')
        ->assertDispatched('toast', variant: 'error');

    expect($this->chartClasses->classes($this->main)->pluck('id')->all())->toContain($this->one->id);
});

// ========================================================= the chart drawer

it('lists a class on the chart as an extra without a tick, and saving leaves it alone', function () {
    pcsClassOneOnBoarders();

    $drawer = Livewire::test(FeeChartDrawer::class)->call('openChart', $this->boarders->id);

    $classes = collect($drawer->viewData('classes'))->keyBy('id');

    expect($classes[$this->one->id]['extra'])->toBeTrue()
        ->and($classes[$this->two->id]['extra'])->toBeFalse()
        ->and($drawer->get('picked'))->toBe([]);

    $drawer->assertSeeHtml('dusk="chart-extra-'.$this->one->id.'"')
        ->assertDontSeeHtml('dusk="chart-class-'.$this->one->id.'"')
        ->assertSee('Also on this chart.');

    // A hand-made tick on the extra class is ignored: nothing moves.
    $drawer->set('picked', [$this->one->id])->call('save')->assertHasNoErrors();

    expect($this->charts->chartOf($this->one->id)->id)->toBe($this->main->id)
        ->and($this->charts->extraClassIds($this->boarders->fresh()))->toBe([$this->one->id]);

    // Moving a class's main chart still works.
    Livewire::test(FeeChartDrawer::class)->call('openChart', $this->boarders->id)
        ->set('picked', [$this->two->id])->call('save')->assertHasNoErrors();

    expect($this->charts->chartOf($this->two->id)->id)->toBe($this->boarders->id);
});

// ============================================================ give fees

function pcsChartPage(int $chartId)
{
    return Livewire::withQueryParams(['classes' => (string) test()->one->id, 'chart' => (string) $chartId])->test(GiveFees::class);
}

it('works on the chart it was opened from: its fees, its students ticked, no chart dropdown (owner, 2026-11-01)', function () {
    $asha = pcsStudent($this->one, 'Asha');
    pcsClassOneOnBoarders();
    $this->groups->assignClasses($this->session, [$this->one->id]);

    // Opened from Boarders: only its fees; Asha has the first chart's fees, so no box.
    pcsChartPage($this->boarders->id)
        ->assertViewHas('pageChart', $this->boarders->id)
        ->assertSeeHtml('dusk="fees-line-'.$this->boarders->id.'"')
        ->assertDontSeeHtml('dusk="fees-line-'.$this->main->id.'"')
        ->assertSee('Tuition Fee ₹48,000 a year')
        ->assertSet('ticked', [])
        ->assertSeeHtml('dusk="other-chart-'.$asha->id.'"')
        ->assertSee('On '.$this->main->name)
        ->assertDontSeeHtml('dusk="tick-'.$asha->id.'"')
        ->assertDontSeeHtml('name="chartPick');

    // Opened from the first chart: Asha is ticked there.
    pcsChartPage($this->main->id)
        ->assertViewHas('pageChart', $this->main->id)
        ->assertSet('ticked', [$asha->id])
        ->assertSeeHtml('dusk="tick-'.$asha->id.'"')
        ->assertDontSeeHtml('dusk="other-chart-'.$asha->id.'"');

    // No chart sent: the class's first chart.
    pcsGivePage()->assertViewHas('pageChart', $this->main->id);
});

it('moves a student of another chart with no fees there onto this chart when ticked, and gives its fees', function () {
    $zoya = pcsStudent($this->one, 'Zoya');
    $boardersGroup = pcsClassOneOnBoarders();

    pcsChartPage($this->boarders->id)
        ->assertSee('No fees yet. Tick to move them to Boarders.')
        ->set('ticked', [$zoya->id])
        ->assertSeeHtml('dusk="will-move-'.$zoya->id.'"')
        ->assertSee('1 student gets the fees · 1 of them moves from another fee chart')
        ->call('save')
        ->assertDispatched('toast', variant: 'success', message: 'Fees given to 1 student. 1 student moved to this fee chart. See them on Collect fees.')
        ->assertSet('ticked', [$zoya->id]);

    expect((int) Enrollment::where('student_id', $zoya->id)->value('fee_chart_id'))->toBe($this->boarders->id)
        ->and(FeeAssignment::where('student_id', $zoya->id)->where('fee_group_id', $boardersGroup->id)->active()->exists())->toBeTrue();

    // On the first chart's page she is now "On Boarders", with no box.
    pcsChartPage($this->main->id)
        ->assertSeeHtml('dusk="other-chart-'.$zoya->id.'"')
        ->assertDontSeeHtml('dusk="tick-'.$zoya->id.'"');

    // Unticked on Boarders: her fees come off; she is free again, and the first chart can take her back.
    pcsChartPage($this->boarders->id)->set('ticked', [])->call('save')
        ->assertDispatched('toast', variant: 'success', message: 'Fees taken off 1 student. See them on Collect fees.');

    pcsChartPage($this->main->id)->set('ticked', [$zoya->id])->call('save')->assertDispatched('toast', variant: 'success');

    expect(Enrollment::where('student_id', $zoya->id)->value('fee_chart_id'))->toBeNull();
});

it('never touches a student who has another chart\'s fees', function () {
    $asha = pcsStudent($this->one, 'Asha');
    $mainGroup = pcsMainGroup();
    pcsClassOneOnBoarders();
    $this->groups->assignClasses($this->session, [$this->one->id]);

    pcsChartPage($this->boarders->id)
        ->assertSee('Has the fees of '.$this->main->name)
        ->set('ticked', [$asha->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'info');

    expect(Enrollment::where('student_id', $asha->id)->value('fee_chart_id'))->toBeNull()
        ->and(FeeAssignment::where('student_id', $asha->id)->where('fee_group_id', $mainGroup->id)->active()->exists())->toBeTrue();
});

it('locks a student who has paid, and names the students left as they were', function () {
    $asha = pcsStudent($this->one, 'Asha');
    $bala = pcsStudent($this->one, 'Bala');
    pcsClassOneOnBoarders();
    $this->groups->giveToStudents($this->session, pcsMainGroup(), [$asha->id], $this->one->id);
    app(FeeLedgerService::class)->payment(FeeDemand::where('student_id', $asha->id)->orderBy('instalment_seq')->first(), 500);

    pcsChartPage($this->main->id)
        ->assertSee('Paid some, so it cannot change here')
        ->set('ticked', [])
        ->call('save')
        ->assertDispatched('toast', variant: 'info');

    expect(FeeAssignment::where('student_id', $asha->id)->active()->exists())->toBeTrue();

    // A refusal from the service is listed in the page's own words.
    pcsSpyOnGroups()->shouldReceive('changeStudentChart')->once()
        ->withArgs(fn ($session, $classId, $ids, $chartId) => $ids === [$bala->id] && $chartId === $this->boarders->id)
        ->andReturn([
            'moved' => 0, 'unchanged' => 0, 'given' => 0,
            'refused' => [['student' => 'Bala Test', 'reason' => 'Money has already been taken on Class I Fee, so the fee chart cannot change. See Collect fees.']],
        ]);

    pcsChartPage($this->boarders->id)
        ->set('ticked', [$bala->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error', message: 'Some students were left as they were: Bala Test - Money has already been taken on Class I Fee, so the fee chart cannot change. See Collect fees.');
});

it('needs Add to move a student here, and changes nothing in a closed session', function () {
    $asha = pcsStudent($this->one, 'Asha');
    pcsClassOneOnBoarders();

    // Looking only: no boxes, no Save, and a tick sent anyway is refused.
    $this->actingAs(pcsClerk(['fees.setup']));
    pcsChartPage($this->boarders->id)
        ->assertDontSeeHtml('dusk="tick-'.$asha->id.'"')
        ->assertDontSeeHtml('dusk="save-ticks"')
        ->set('ticked', [$asha->id])
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    // A closed session: read only.
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));
    $this->session->forceFill(['is_locked' => true, 'closed_at' => now()])->save();
    app(SchoolContext::class)->forget();

    pcsChartPage($this->boarders->id)->assertDontSeeHtml('dusk="save-ticks"')->assertDontSeeHtml('dusk="tick-'.$asha->id.'"');

    expect(Enrollment::where('student_id', $asha->id)->value('fee_chart_id'))->toBeNull();
});

it('shows on Collect fees which fee chart each student follows (owner, 2026-11-01)', function () {
    $asha = pcsStudent($this->one, 'Asha');
    $bala = pcsStudent($this->one, 'Bala');
    pcsClassOneOnBoarders();
    $this->groups->changeStudentChart($this->session, $this->one->id, [$asha->id], $this->boarders->id);

    Livewire::test(CollectFees::class)
        ->assertSeeHtml('dusk="fee-chart-'.$asha->id.'"')
        ->assertSee($this->boarders->name.' chart')
        ->assertSee($this->main->name.' chart')
        ->call('choose', $asha->id)
        ->assertSeeHtml('dusk="panel-fee-chart"')
        ->assertSee('Fee chart: Boarders');

    expect(app(FeeChartService::class)->chartNames(Enrollment::whereIn('student_id', [$asha->id, $bala->id])->get()))
        ->toBe([$asha->id => 'Boarders', $bala->id => $this->main->name]);

    // One chart only: nothing to tell apart, nothing shown.
    $this->chartClasses->remove($this->one->id, $this->session, $this->boarders);
    $this->charts->delete($this->boarders);

    Livewire::test(CollectFees::class)
        ->assertDontSeeHtml('dusk="fee-chart-'.$asha->id.'"');
});

it('names the fee chart the page was opened from, and sends it from the chart (owner, 2026-11-01)', function () {
    pcsStudent($this->one, 'Asha');
    pcsClassOneOnBoarders();

    Livewire::withQueryParams(['classes' => (string) $this->one->id, 'chart' => (string) $this->boarders->id])->test(GiveFees::class)
        ->assertSeeHtml('dusk="from-chart"')
        ->assertSeeInOrder(['Fee chart', 'Boarders', 'Assign fees to students']);

    // Not one of the school's charts, or none sent: the class's own chart is named.
    Livewire::withQueryParams(['classes' => (string) $this->one->id, 'chart' => '999999'])->test(GiveFees::class)
        ->assertSeeHtml('dusk="from-chart"')
        ->assertViewHas('fromChartName', $this->main->name);
    pcsGivePage()->assertViewHas('fromChartName', $this->main->name);

    // No class picked and no chart sent: nothing to name.
    Livewire::withQueryParams(['classes' => ''])->test(GiveFees::class)->assertDontSeeHtml('dusk="from-chart"');

    expect(file_get_contents(resource_path('js/fee-chart.js')))->toContain("'&chart=' + this.chartId");
});

it('shows on Who pays what which fee chart each student follows (owner, 2026-11-01)', function () {
    $asha = pcsStudent($this->one, 'Asha');
    $bala = pcsStudent($this->one, 'Bala');
    pcsClassOneOnBoarders();
    // The list shows once somebody has fees.
    $this->groups->assignClasses($this->session, [$this->one->id]);
    $this->groups->changeStudentChart($this->session, $this->one->id, [$asha->id], $this->boarders->id);

    $page = Livewire::test(FeeOverview::class)
        ->assertSeeHtml('dusk="fee-chart-'.$asha->id.'"')
        ->assertSeeHtml('dusk="fee-chart-'.$bala->id.'"');

    expect($page->viewData('feeCharts'))->toMatchArray([$asha->id => 'Boarders', $bala->id => $this->main->name]);
});
