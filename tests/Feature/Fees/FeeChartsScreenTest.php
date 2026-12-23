<?php

use App\Livewire\Fees\ClassFeeChart;
use App\Livewire\Fees\FeeChartDrawer;
use App\Livewire\Fees\FeeHeadDrawer;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\FeeSheetImport;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Several fee charts on Fee setup -> Class fee chart (owner, 2026-10-31:
| "chhote class ka fees structure alag rakh sake, bade class ke liye bhi
| alag, layout same type hi hoga").
|
| One chart looks as it always did. With two, the switcher shows one button
| per chart; each chart is the same grid for its own classes and heads, and
| saving one never touches the other. FeeChartDrawer makes, renames, fills
| and deletes charts; the head drawer asks where a head shows.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'St. Joseph First Step School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->nursery = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'NUR', 'name' => 'Nursery', 'sequence' => 1]);
    $this->ukg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'UKG', 'name' => 'UKG', 'sequence' => 3]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->charts = app(FeeChartService::class);

    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10');
    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $this->quarterly->id]);

    // Four classes on the fee chart, each with its own group; Class VIII is not on it yet.
    foreach ([[$this->nursery, 3000], [$this->ukg, 3300], [$this->six, 6000], [$this->seven, 6600]] as [$class, $quarter]) {
        $group = $this->groups->saveGroup(['name' => $class->name.' Fee']);
        $this->groups->setGroupHead($group, $this->tuition->id, $quarter * 4);
        FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $class->id]);
    }

    $this->travelTo('2026-05-15 10:00:00');
});

/** The "All classes" chart plus a "Senior" chart holding Class VI and VII. */
function fcsTwoCharts(): array
{
    $t = test();
    $first = $t->charts->first();
    $senior = $t->charts->create('Senior');
    $t->charts->moveClasses($senior, [$t->six->id, $t->seven->id]);

    return [$first, $senior];
}

/** A class's tuition row as the grid sends it. */
function fcsRow(int|string ...$quarters): array
{
    $t = test();
    $quarters = count($quarters) === 1 ? array_fill(0, 4, $quarters[0]) : $quarters;
    $row = [];

    foreach ($quarters as $i => $amount) {
        $row['h'.$t->tuition->id.'-'.($i + 1)] = (string) $amount;
    }

    return $row;
}

function fcsTuition(SchoolClass $class): float
{
    $group = FeeGroup::query()->where('name', $class->name.' Fee')->firstOrFail();

    return (float) $group->fresh()->heads->firstWhere('id', test()->tuition->id)?->pivot->amount;
}

// ============================================================ one chart

it('looks as before with one chart: no switcher, every class, and a New fee chart button', function () {
    Livewire::test(FeeSetup::class)
        ->assertDontSeeHtml('data-chart-switcher')
        ->assertSeeHtml('dusk="new-fee-chart"')
        ->assertSee('+ New fee chart')
        ->assertSeeLivewire(ClassFeeChart::class)
        ->assertSeeLivewire(FeeChartDrawer::class);

    $rows = Livewire::test(ClassFeeChart::class)->viewData('rows');

    expect(array_column($rows, 'class'))->toBe(['Nursery', 'UKG', 'Class VI', 'Class VII'])
        ->and(FeeChart::count())->toBe(1);

    // The Excel links carry no chart.
    Livewire::test(FeeSetup::class)
        ->assertSeeHtml('href="'.route('fees.setup.import.template').'"');
});

it('hides New fee chart from someone who cannot add', function () {
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    \App\Models\RoleAbility::query()->where('role_id', $role->id)->delete();
    \App\Models\RoleAbility::query()->insert(array_map(fn ($a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], ['fees.setup', 'fees.setup:edit']));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(\App\Support\Access\RoleAbilities::class)->forget();
    $this->actingAs(User::factory()->create(['role_id' => $role->id]));

    Livewire::test(FeeSetup::class)->assertDontSeeHtml('dusk="new-fee-chart"');

    Livewire::test(FeeChartDrawer::class)
        ->call('openChart')
        ->assertSet('open', false)
        ->assertDispatched('toast');
});

// ============================================================ make and move

it('makes a second chart with ticked classes, one from the chart and one not on it yet', function () {
    $drawer = Livewire::test(FeeChartDrawer::class)
        ->call('openChart')
        ->assertSet('open', true)
        ->assertSee('A separate chart for some classes')
        ->assertSee('Now on All classes')
        ->assertSee('Not on any chart yet');

    $drawer->set('name', '  ')
        ->call('save')
        ->assertHasErrors('name');

    $drawer->set('name', 'Senior')
        ->set('picked', [$this->six->id, $this->seven->id, $this->eight->id])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('fee-setup-changed')
        ->assertDispatched('fee-charts-changed');

    $senior = FeeChart::query()->where('name', 'Senior')->firstOrFail();
    $first = $this->charts->first();

    expect(app(\App\Services\FeeChartClassService::class)->classes($senior)->pluck('name')->all())->toBe(['Class VI', 'Class VII', 'Class VIII'])
        ->and(app(\App\Services\FeeChartClassService::class)->classes($first)->pluck('name')->all())->toBe(['Nursery', 'UKG'])
        // The class not on the fee chart yet got its own group.
        ->and(FeeGroup::query()->where('name', 'Class VIII Fee')->exists())->toBeTrue();

    // FeeSetup opens the new chart by pressing its button in the browser.
    Livewire::test(FeeSetup::class)
        ->dispatch('fee-charts-changed', open: $senior->id)
        ->assertDispatched('fee-chart-open', id: $senior->id)
        ->assertSeeHtml('data-chart-switcher')
        ->assertSee('Senior')
        ->assertSee('Class VI–Class VIII')
        ->assertSee('Nursery, UKG');
});

it('refuses a name another chart has, in the name box', function () {
    Livewire::test(FeeChartDrawer::class)
        ->call('openChart')
        ->set('name', 'all classes')
        ->call('save')
        ->assertHasErrors('name')
        ->assertSet('open', true);

    expect(FeeChart::count())->toBe(1);
});

it('moves classes out of a chart to the one picked, and renames it', function () {
    [$first, $senior] = fcsTwoCharts();
    $third = $this->charts->create('Middle');

    $drawer = Livewire::test(FeeChartDrawer::class)
        ->call('openChart', $senior->id)
        ->assertSet('name', 'Senior')
        ->assertSet('picked', [$this->six->id, $this->seven->id])
        ->set('picked', [$this->seven->id])
        ->assertSee('Class VI is taken off this chart.')
        ->call('save')
        ->assertHasErrors('goesTo');

    $drawer->set('goesTo', (string) $third->id)
        ->set('name', 'Senior classes')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false);

    expect($this->charts->chartOf($this->six->id)->id)->toBe($third->id)
        ->and($this->charts->chartOf($this->seven->id)->id)->toBe($senior->id)
        ->and($senior->fresh()->name)->toBe('Senior classes');
});

it('moves a class onto a chart with its fees: the fee it pays goes onto that chart too (owner 2026-11-18)', function () {
    [$first, $senior] = fcsTwoCharts();

    // A fee shown on the first chart only, priced on Nursery.
    $activity = $this->fees->saveHead(['code' => 'ACT', 'name' => 'Activity Fee', 'kind_code' => 'TUITION', 'sort_order' => 3, 'amount' => 1200, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $first->id]);
    $this->groups->setGroupHead(FeeGroup::where('name', 'Nursery Fee')->firstOrFail(), $activity->id, 1200);

    Livewire::test(FeeChartDrawer::class)
        ->call('openChart', $senior->id)
        ->set('name', 'Senior renamed')
        ->set('picked', [$this->six->id, $this->seven->id, $this->nursery->id])
        ->call('save')
        ->assertHasNoErrors();

    expect($senior->fresh()->name)->toBe('Senior renamed')
        ->and($this->charts->chartOf($this->nursery->id)->id)->toBe($senior->id)
        ->and($this->charts->linkedChartIds($activity->fresh()))->toBe([$first->id, $senior->id]);
});

// ============================================================ switching

it('shows only the selected chart\'s rows and columns', function () {
    [$first, $senior] = fcsTwoCharts();
    $activity = $this->fees->saveHead(['code' => 'ACT', 'name' => 'Activity Fee', 'kind_code' => 'TUITION', 'sort_order' => 3, 'amount' => 1200, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $first->id]);

    $setup = Livewire::test(FeeSetup::class)
        ->assertSeeHtml('data-chart-switcher')
        ->assertSeeHtml('dusk="chart-tab-'.$senior->id.'"')
        ->assertSeeHtml('dusk="edit-fee-chart"')
        ->call('showChart', $senior->id)
        ->assertSet('chart', $senior->id)
        // The Excel links follow the chart on screen.
        ->assertSeeHtml(e(route('fees.setup.import.template', ['chart' => $senior->id])));

    // An id that is not a chart falls back to the first.
    $setup->call('showChart', 999999)->assertSet('chart', $first->id);

    $senior_ = Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id]);
    $junior = Livewire::test(ClassFeeChart::class, ['chartId' => $first->id]);

    expect(array_column($senior_->viewData('rows'), 'class'))->toBe(['Class VI', 'Class VII'])
        ->and(array_column($junior->viewData('rows'), 'class'))->toBe(['Nursery', 'UKG'])
        ->and(array_unique(array_column($junior->viewData('columns'), 'head_id')))->toContain($activity->id)
        ->and(array_unique(array_column($senior_->viewData('columns'), 'head_id')))->not->toContain($activity->id);

    // "+ Fee head" tells the drawer which chart it came from.
    $senior_->assertSeeHtml("open-fee-head', { chart: ".$senior->id);
});

it('saves one chart and leaves the other chart\'s amounts as they were', function () {
    [$first, $senior] = fcsTwoCharts();

    Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        ->call('check', [
            $this->six->id => fcsRow(7000),
            $this->seven->id => fcsRow(6600),
        ])
        ->assertSet('problems', [])
        ->assertSet('preview.updates', 1)
        ->call('save')
        ->assertSet('preview', null);

    expect(fcsTuition($this->six))->toBe(28000.0)
        ->and(fcsTuition($this->seven))->toBe(26400.0)
        ->and(fcsTuition($this->nursery))->toBe(12000.0)
        ->and(fcsTuition($this->ukg))->toBe(13200.0);

    // A row of another chart sent to this one is refused by name, not saved.
    Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        ->call('check', [$this->nursery->id => fcsRow(9999)])
        ->assertSet('preview', null);

    expect(fcsTuition($this->nursery))->toBe(12000.0);
});

it('adds a class into the chart on screen', function () {
    [$first, $senior] = fcsTwoCharts();

    $chart = Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        // Since 2026-11-01 a class on another chart is offered too, as an extra chart.
        ->assertViewHas('addable', [
            $this->nursery->id => 'Nursery (also on '.$first->name.')',
            $this->ukg->id => 'UKG (also on '.$first->name.')',
            $this->eight->id => 'Class VIII',
        ])
        ->set('adding', [$this->eight->id])
        ->call('addClasses')
        ->assertDispatched('fee-charts-changed');

    expect($this->charts->chartOf($this->eight->id)->id)->toBe($senior->id)
        ->and(array_column($chart->viewData('rows'), 'class'))->toBe(['Class VI', 'Class VII', 'Class VIII']);
});

// ============================================================ heads

it('ticks the charts a new head is on, starting on the chart it was opened from - no every chart (owner 2026-11-18)', function () {
    [$first, $senior] = fcsTwoCharts();

    $drawer = Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', null, $senior->id)
        ->assertSet('form.charts', [(string) $senior->id])
        ->assertSeeHtml('dusk="head-charts"')
        ->assertSee('Fee charts')
        ->assertDontSee('Every chart');

    $drawer->set('form.name', 'Lab Fee')
        ->set('form.plan', (string) $this->quarterly->id)
        ->call('save')
        ->assertHasNoErrors();

    $lab = FeeHead::query()->where('name', 'Lab Fee')->firstOrFail();
    expect($this->charts->linkedChartIds($lab))->toBe([$senior->id])
        ->and($lab->fee_chart_id)->toBe($senior->id);

    // Two charts ticked: on both, by its own row each.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', null, $senior->id)
        ->set('form.name', 'Exam Fee')
        ->set('form.plan', (string) $this->quarterly->id)
        ->set('form.charts', [(string) $first->id, (string) $senior->id])
        ->call('save')
        ->assertHasNoErrors();

    $exam = FeeHead::query()->where('name', 'Exam Fee')->firstOrFail();
    expect($this->charts->linkedChartIds($exam))->toBe([$first->id, $senior->id])
        ->and(App\Models\FeeChartHead::query()->where('fee_head_id', $exam->id)->count())->toBe(2);

    // None ticked: refused.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $exam->id, $first->id)
        ->set('form.charts', [])
        ->call('save')
        ->assertHasErrors('form.charts');

    // An existing head opens with its charts ticked.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $lab->id, $first->id)
        ->assertSet('form.charts', [(string) $senior->id]);
});

it('lists under + Fee head only the heads of the chart it was opened from', function () {
    [$first, $senior] = fcsTwoCharts();

    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'TUITION', 'sort_order' => 3, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $senior->id]);
    $this->fees->saveHead(['code' => 'SMART', 'name' => 'Smart Class Fee', 'kind_code' => 'TUITION', 'sort_order' => 4, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $first->id]);

    // Tuition shows on every chart; Lab only on Senior; Smart Class only on All classes.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', null, $senior->id)
        ->assertSeeHtml('dusk="head-drawer-chart"')
        ->assertSee('Fee chart:')
        ->assertSee('Fee heads on Senior')
        ->assertSeeInOrder(['Fee heads on Senior', 'Tuition Fee', 'Lab Fee', 'Other fee heads', 'Smart Class Fee', 'On All classes']);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', null, $first->id)
        ->assertSee('Fee heads on All classes')
        ->assertSeeInOrder(['Fee heads on All classes', 'Tuition Fee', 'Smart Class Fee', 'Other fee heads', 'Lab Fee', 'On Senior']);
});

it('shows a × instead of + on a head and asks before taking it off the chart', function () {
    [, $senior] = fcsTwoCharts();

    Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        ->assertSeeHtml('dusk="head-remove-'.$this->tuition->id.'"')
        ->assertDontSeeHtml('dusk="head-dates-'.$this->tuition->id.'"')
        ->call('askRemoveHead', $this->tuition->id)
        ->assertSee('Take Tuition Fee off Senior?')
        ->call('cancelRemoveHead')
        ->assertDontSee('Take Tuition Fee off Senior?');

    expect(fcsTuition($this->six))->toBe(24000.0);
});

it('takes an every-chart head off one chart: its classes stop paying, the other chart keeps it', function () {
    [$first, $senior] = fcsTwoCharts();

    Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        ->call('askRemoveHead', $this->tuition->id)
        ->call('removeHead')
        ->assertDontSeeHtml('dusk="head-remove-'.$this->tuition->id.'"');

    expect(fcsTuition($this->six))->toBe(0.0)
        ->and(fcsTuition($this->seven))->toBe(0.0)
        ->and(fcsTuition($this->nursery))->toBe(12000.0)
        ->and(fcsTuition($this->ukg))->toBe(13200.0)
        ->and($this->tuition->fresh()->fee_chart_id)->toBe($first->id)
        ->and($this->charts->headIdsFor($senior))->not->toContain($this->tuition->id)
        ->and($this->charts->headIdsFor($first))->toContain($this->tuition->id);
});

it('removes a head of one chart only when its × is pressed there', function () {
    [, $senior] = fcsTwoCharts();

    $lab = $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'TUITION', 'sort_order' => 3, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $senior->id]);
    $this->groups->setGroupHead(FeeGroup::query()->where('name', 'Class VI Fee')->firstOrFail(), $lab->id, 4000);

    Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        ->call('askRemoveHead', $lab->id)
        ->call('removeHead');

    expect(FeeHead::query()->whereKey($lab->id)->where('is_active', true)->exists())->toBeFalse()
        ->and(fcsTuition($this->six))->toBe(24000.0);
});

it('takes an every-chart head off one of three charts and keeps it on the other two, then puts it back', function () {
    [$first, $senior] = fcsTwoCharts();
    $junior = $this->charts->create('Junior');
    $this->charts->moveClasses($junior, [$this->ukg->id]);

    Livewire::test(ClassFeeChart::class, ['chartId' => $senior->id])
        ->call('askRemoveHead', $this->tuition->id)
        ->call('removeHead')
        ->assertDontSeeHtml('dusk="head-remove-'.$this->tuition->id.'"');

    expect(fcsTuition($this->six))->toBe(0.0)
        ->and(fcsTuition($this->ukg))->toBe(13200.0)
        ->and(fcsTuition($this->nursery))->toBe(12000.0)
        ->and($this->tuition->fresh()->fee_chart_id)->toBeNull()
        ->and($this->charts->headIdsFor($senior))->not->toContain($this->tuition->id)
        ->and($this->charts->headIdsFor($first))->toContain($this->tuition->id)
        ->and($this->charts->headIdsFor($junior))->toContain($this->tuition->id);

    // The head drawer on Senior lists it under "Other fee heads", to add back.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', null, $senior->id)
        ->assertSee('Other fee heads')
        ->assertSee('Taken off this chart')
        ->call('addToChart', $this->tuition->id);

    expect($this->charts->headIdsFor($senior))->toContain($this->tuition->id);
});

it('adds a head of another chart to this chart too, leaving the third chart as it was', function () {
    [$first, $senior] = fcsTwoCharts();
    $junior = $this->charts->create('Junior');
    $this->charts->moveClasses($junior, [$this->ukg->id]);

    $lab = $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'TUITION', 'sort_order' => 3, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $senior->id]);
    $this->groups->setGroupHead(FeeGroup::query()->where('name', 'Class VI Fee')->firstOrFail(), $lab->id, 4000);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', null, $first->id)
        ->assertSee('Other fee heads')
        ->assertSee('On Senior')
        ->assertSee('Add to All classes')
        ->call('addToChart', $lab->id)
        ->assertDontSee('On Senior');

    expect($this->charts->headIdsFor($first))->toContain($lab->id)
        ->and($this->charts->headIdsFor($senior))->toContain($lab->id)
        ->and($this->charts->headIdsFor($junior))->not->toContain($lab->id)
        ->and(FeeGroup::query()->where('name', 'Class VI Fee')->firstOrFail()->heads->firstWhere('id', $lab->id)?->pivot->amount)->toEqual(4000);
});

it('does not ask for charts with a single chart; a new head is on that chart', function () {
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertDontSeeHtml('dusk="head-charts"')
        ->set('form.name', 'Lab Fee')
        ->set('form.plan', (string) $this->quarterly->id)
        ->call('save')
        ->assertHasNoErrors();

    $lab = FeeHead::query()->where('name', 'Lab Fee')->firstOrFail();
    expect($this->charts->linkedChartIds($lab))->toBe([$this->charts->first()->id]);
});

it('refuses to untick a chart whose classes pay the head', function () {
    [$first, $senior] = fcsTwoCharts();

    // Tuition is priced on every class: it cannot come off All classes.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $this->tuition->id, $senior->id)
        ->assertSet('form.charts', [(string) $first->id, (string) $senior->id])
        ->set('form.charts', [(string) $senior->id])
        ->call('save')
        ->assertHasErrors('form.charts')
        ->assertSet('open', true);

    expect($this->charts->linkedChartIds($this->tuition->fresh()))->toBe([$first->id, $senior->id]);
});

// ============================================================ delete

it('deletes an empty chart and refuses one with classes or the last one', function () {
    [$first, $senior] = fcsTwoCharts();

    // Still has classes: the refusal shows in the drawer.
    Livewire::test(FeeChartDrawer::class)
        ->call('openChart', $senior->id)
        ->assertSeeHtml('dusk="chart-delete"')
        ->call('askDelete')
        ->assertSet('confirmingDelete', true)
        ->assertSee('Delete Senior?')
        ->call('delete')
        ->assertSet('open', true)
        ->assertSeeHtml('dusk="chart-refusal"')
        ->assertSee('still has classes');

    expect(FeeChart::query()->whereKey($senior->id)->exists())->toBeTrue();

    $empty = $this->charts->create('Empty one');

    Livewire::test(FeeChartDrawer::class)
        ->call('openChart', $empty->id)
        ->call('askDelete')
        ->call('delete')
        ->assertSet('open', false)
        ->assertDispatched('fee-charts-changed');

    expect(FeeChart::query()->whereKey($empty->id)->exists())->toBeFalse();

    // The last chart: no Delete button at all.
    $this->charts->moveClasses($first, [$this->six->id, $this->seven->id]);
    $this->charts->delete($senior);

    Livewire::test(FeeChartDrawer::class)
        ->call('openChart', $first->id)
        ->assertDontSeeHtml('dusk="chart-delete"');
});

// ============================================================ Excel

it('fills from Excel per chart: a chart picker, and the template of that chart', function () {
    [$first, $senior] = fcsTwoCharts();

    Livewire::withQueryParams(['chart' => $senior->id])->test(FeeSheetImport::class)
        ->assertSet('chart', $senior->id)
        ->assertSeeHtml('dusk="import-chart"')
        ->assertSeeHtml(e(route('fees.setup.import.template', ['chart' => $senior->id])))
        ->set('chart', $first->id)
        ->assertSet('chart', $first->id)
        ->assertSet('preview', null);

    $this->get(route('fees.setup.import.template', ['chart' => $senior->id]))
        ->assertOk()
        ->assertDownload('class-fees-Senior-2026-27.xlsx');
});

it('shows no chart picker on the Excel page with one chart', function () {
    Livewire::test(FeeSheetImport::class)
        ->assertSet('chart', null)
        ->assertDontSeeHtml('dusk="import-chart"');

    $this->get(route('fees.setup.import.template'))->assertOk()->assertDownload('class-fees-2026-27.xlsx');
});

// ============================================================ guide

it('adds the switcher and New fee chart to the chart walk-through', function () {
    $one = Livewire::test(FeeSetup::class)->viewData('guide');
    $targets = array_column($one, 'target');

    expect($targets)->toContain('[data-guide="new-chart"]')
        ->not->toContain('[data-guide="chart-switch"]');

    fcsTwoCharts();

    $page = Livewire::test(FeeSetup::class);
    $targets = array_column($page->viewData('guide'), 'target');

    expect($targets)->toContain('[data-guide="chart-switch"]')->toContain('[data-guide="new-chart"]')
        ->and(count($targets))->toBeLessThanOrEqual(10);

    $page->assertSeeHtml('data-guide="chart-switch"')->assertSeeHtml('data-guide="new-chart"');
});

it('shows on a head\'s drawer which fee charts it is linked to (owner 2026-11-18)', function () {
    [$first, $senior] = fcsTwoCharts();
    $lab = $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'TUITION', 'sort_order' => 3, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $senior->id]);

    // Tuition is on every chart.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $this->tuition->id, $first->id)
        ->assertSeeHtml('dusk="head-drawer-charts"')
        ->assertSee('All classes · Senior');

    // A chart's own head: that chart only.
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $lab->id, $senior->id)
        ->assertSeeInOrder(['Fee chart:', 'Senior']);
});
