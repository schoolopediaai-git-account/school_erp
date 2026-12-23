<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\FeeChart;
use App\Models\FeeChartClass;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\FeeChartClassService;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;

/*
| Several fee charts on Fee setup (owner, 2026-10-31): junior classes on one
| chart, senior classes on another, laid out the same way. A chart is
| presentation only - which classes and heads are drawn together - and never
| hides a head a class of it is priced on.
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
    $this->charts = app(FeeChartService::class);
    $this->chartClasses = app(FeeChartClassService::class);

    // Quarterly tuition and a one-time admission fee.
    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10');
    foreach (['April-June', 'July-Sept', 'Oct-Dec', 'Jan-Mar'] as $i => $name) {
        FeePlanInstalment::query()->where('fee_plan_id', $this->quarterly->id)->where('seq', $i + 1)->update(['name' => $name]);
    }

    $this->once = $this->fees->savePlan(['code' => 'ONE', 'name' => 'One-time', 'cycle' => FeePlan::ONE_TIME]);
    $this->fees->generateInstalments($this->once, $this->session, '2026-04-10');

    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission Fee', 'kind_code' => 'ADMISSION', 'applies_to_code' => 'NEW', 'charge_once' => true, 'sort_order' => 1, 'amount' => 4500, 'fee_plan_id' => $this->once->id]);
    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $this->quarterly->id]);

    $this->travelTo('2026-05-15 10:00:00');
});

function fchGroup(string $name, array $classes, array $amounts): FeeGroup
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

function fchAmounts(FeeGroup $group): array
{
    return $group->fresh()->heads->mapWithKeys(fn ($h) => [$h->name => (float) $h->pivot->amount])->all();
}

/** A junior chart (default, renamed) and a senior chart holding III and IV, with its own tuition head. */
function fchTwoCharts(): void
{
    $t = test();
    $t->junior = $t->charts->rename($t->charts->first(), 'Junior');
    $t->senior = $t->charts->create('Senior');
    // No "every chart" since 2026-11-18: a new chart starts empty, and the
    // heads both charts use are ticked onto it, as on the head drawer.
    $t->charts->addHeadToChart($t->admission, $t->senior);
    $t->charts->addHeadToChart($t->tuition, $t->senior);
    $t->charts->moveClasses($t->senior, [$t->three->id, $t->four->id]);

    $t->seniorTuition = $t->fees->saveHead(['code' => 'TUIS', 'name' => 'Tuition Fee - Senior', 'kind_code' => 'TUITION', 'sort_order' => 3, 'amount' => 36000, 'fee_plan_id' => $t->quarterly->id, 'fee_chart_id' => $t->senior->id]);
}

function fchDownload($response): array
{
    ob_start();
    $response->sendContent();
    $path = tempnam(sys_get_temp_dir(), 'fch').'.xlsx';
    file_put_contents($path, ob_get_clean());

    return iterator_to_array(Sheet::rows($path));
}

function fchSheet(array $headings, array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'fch').'.xlsx';
    Sheet::write($path, 'Class fees', $headings, $rows);

    return $path;
}

function fchRefusal(callable $fn): string
{
    try {
        $fn();
    } catch (DomainRefusal $refusal) {
        return $refusal->getMessage();
    }

    throw new RuntimeException('Expected a refusal.');
}

// ============================================================ migration

it('gives every school already setting fees one "All classes" chart, once, and none to a school without fees', function () {
    $empty = School::create(['name' => 'Empty School', 'board_code' => 'CBSE']);
    // A school with fee heads and no chart yet - as every live school is before the update.
    FeeChart::withTrashed()->where('school_id', $this->school->id)->forceDelete();

    $migration = require base_path('database/migrations/2026_10_31_140000_create_fee_charts_tables.php');
    $migration->up();
    $migration->up();

    $mine = DB::table('fee_charts')->where('school_id', $this->school->id)->get();

    expect($mine)->toHaveCount(1)
        ->and($mine[0]->name)->toBe('All classes')
        ->and((int) $mine[0]->sort_order)->toBe(1)
        ->and(DB::table('fee_charts')->where('school_id', $empty->id)->count())->toBe(0)
        ->and(DB::table('fee_chart_classes')->where('school_id', $this->school->id)->count())->toBe(0);
});

// ================================================================ charts

it('always has a first chart, "All classes", made when the school has none', function () {
    expect(FeeChart::count())->toBe(0);

    $first = $this->charts->first();

    expect($first->name)->toBe('All classes')
        ->and($this->charts->charts())->toHaveCount(1)
        ->and($this->charts->find(null)->id)->toBe($first->id)
        ->and($this->charts->find(999999)->id)->toBe($first->id);
});

it('draws exactly the same chart with one chart as with none', function () {
    fchGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);
    fchGroup('Class III Fee', [$this->three], [$this->tuition->id => 30000]);

    $before = $this->sheets->chart($this->session);
    $columnsBefore = array_column($this->sheets->columns($this->session), 'label');

    $first = $this->charts->first();

    expect($this->sheets->chart($this->session, $first))->toBe($before)
        ->and(array_column($this->sheets->columns($this->session, $first), 'label'))->toBe($columnsBefore)
        ->and(array_column($before['rows'], 'class'))->toBe(['Class I', 'Class III'])
        ->and($this->chartClasses->classes($first)->pluck('name')->all())->toBe(['Class I', 'Class III']);
});

it('creates charts in order, with a clean, unique name', function () {
    $senior = $this->charts->create('  Senior    classes ');

    expect($senior->name)->toBe('Senior classes')
        ->and($this->charts->charts()->pluck('name')->all())->toBe(['All classes', 'Senior classes'])
        ->and($this->charts->first()->name)->toBe('All classes')
        ->and(ActivityLog::where('action', 'fee.chart_created')->count())->toBe(1);

    expect(fchRefusal(fn () => $this->charts->create('   ')))->toContain('Give the fee chart a name')
        ->and(fchRefusal(fn () => $this->charts->create(str_repeat('x', 61))))->toContain('60 letters or fewer')
        ->and(fchRefusal(fn () => $this->charts->create('senior CLASSES')))->toContain('already a fee chart called "Senior classes"')
        ->and(fchRefusal(fn () => $this->charts->rename($senior, 'all classes')))->toContain('already a fee chart called "All classes"');

    $this->charts->rename($senior, 'Senior');
    expect($senior->fresh()->name)->toBe('Senior');

    // Only the case of its own name changes: allowed.
    $this->charts->rename($senior, 'SENIOR');
    expect($senior->fresh()->name)->toBe('SENIOR');
});

it('refuses to remove the last chart, or one still holding classes or heads; a removed name is free again', function () {
    $first = $this->charts->first();
    expect(fchRefusal(fn () => $this->charts->delete($first)))->toContain('at least one fee chart');

    $senior = $this->charts->create('Senior');
    $this->charts->moveClasses($senior, [$this->three->id]);
    expect(fchRefusal(fn () => $this->charts->delete($senior)))->toBe('"Senior" still has classes or fee heads on it. Move its classes and fee heads to another chart first.');

    $this->charts->moveClasses($first, [$this->three->id]);
    $head = $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'OTHER', 'fee_plan_id' => $this->once->id, 'fee_chart_id' => $senior->id]);
    expect(fchRefusal(fn () => $this->charts->delete($senior)))->toContain('Move its classes and fee heads');

    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'OTHER', 'fee_plan_id' => $this->once->id, 'fee_chart_id' => null], $head);

    // The first chart holds the classes on no chart that are on the fee chart.
    fchGroup('Class I Fee', [$this->one], []);
    expect(fchRefusal(fn () => $this->charts->delete($first)))->toContain('still has classes');

    $this->charts->delete($senior);
    expect($this->charts->charts()->pluck('name')->all())->toBe(['All classes'])
        ->and(FeeChart::withTrashed()->find($senior->id)->trashed())->toBeTrue()
        ->and($this->charts->create('Senior')->name)->toBe('Senior');
});

// ============================================================ membership

it('puts a class on no chart on the first chart, and a moved class on its own', function () {
    $first = $this->charts->first();
    $senior = $this->charts->create('Senior');

    expect($this->charts->classIds($first))->toEqualCanonicalizing([$this->pgroup->id, $this->one->id, $this->three->id, $this->four->id])
        ->and($this->charts->classIds($senior))->toBe([]);

    $this->charts->moveClasses($senior, [$this->three->id, (string) $this->four->id, $this->four->id]);

    expect($this->charts->classIds($first))->toEqualCanonicalizing([$this->pgroup->id, $this->one->id])
        ->and($this->charts->classIds($senior))->toEqualCanonicalizing([$this->three->id, $this->four->id])
        ->and($this->charts->chartOf($this->three->id)->id)->toBe($senior->id)
        ->and($this->charts->chartOf($this->one->id)->id)->toBe($first->id)
        ->and(FeeChartClass::count())->toBe(2);

    // Moved back: still one row per class.
    $this->charts->moveClasses($first, [$this->three->id]);
    expect($this->charts->chartOf($this->three->id)->id)->toBe($first->id)
        ->and(FeeChartClass::where('school_class_id', $this->three->id)->count())->toBe(1);

    expect(fchRefusal(fn () => $this->charts->moveClasses($senior, [])))->toContain('Choose at least one class')
        ->and(fchRefusal(fn () => $this->charts->moveClasses($senior, [999999])))->toContain('not in this school');
});

it('does not see another school\'s charts or classes', function () {
    $mine = $this->charts->create('Senior');

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirClass = SchoolClass::create(['school_id' => $other->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100]);
    $theirChart = FeeChart::create(['school_id' => $other->id, 'name' => 'Theirs', 'sort_order' => 0]);

    expect($this->charts->charts()->pluck('name')->all())->toBe(['All classes', 'Senior'])
        ->and($this->charts->find($theirChart->id)->name)->toBe('All classes')
        ->and($this->charts->classIds($this->charts->first()))->not->toContain($theirClass->id)
        ->and(fchRefusal(fn () => $this->charts->moveClasses($mine, [$theirClass->id])))->toContain('not in this school');
});

// ================================================================= heads

it('draws heads on every chart, on their own chart, and a priced head of another chart where it is priced', function () {
    fchTwoCharts();

    expect($this->charts->headIdsFor($this->junior))->toEqualCanonicalizing([$this->admission->id, $this->tuition->id])
        ->and($this->charts->headIdsFor($this->senior))->toEqualCanonicalizing([$this->admission->id, $this->tuition->id, $this->seniorTuition->id])
        ->and(array_column($this->sheets->columns($this->session, $this->junior), 'label'))->not->toContain('Tuition Fee - Senior - April-June')
        ->and(array_column($this->sheets->columns($this->session, $this->senior), 'label'))->toContain('Tuition Fee - Senior - April-June');

    // A junior class priced on the senior head (set before the head had a chart): it stays visible there.
    fchGroup('Class I Fee', [$this->one], [$this->seniorTuition->id => 36000]);

    expect($this->charts->headIdsFor($this->junior))->toContain($this->seniorTuition->id)
        ->and(array_column($this->sheets->chart($this->session, $this->junior)['columns'], 'head'))->toContain('Tuition Fee - Senior');
});

it('moves a class with its fees: a head it pays goes onto the new chart too (owner 2026-11-18)', function () {
    fchTwoCharts();
    fchGroup('Class III Fee', [$this->three], [$this->seniorTuition->id => 36000, $this->admission->id => 4500]);

    expect($this->charts->linkedChartIds($this->seniorTuition))->toBe([$this->senior->id]);

    $this->charts->moveClasses($this->junior, [$this->three->id]);

    expect($this->charts->chartOf($this->three->id)->id)->toBe($this->junior->id)
        ->and($this->charts->linkedChartIds($this->seniorTuition->fresh()))->toBe([$this->junior->id, $this->senior->id])
        ->and($this->charts->headIdsFor($this->junior))->toContain($this->seniorTuition->id);
});

it('refuses showing a head on one chart while a class on another chart is priced on it', function () {
    fchTwoCharts();
    fchGroup('Class I Fee', [$this->one], [$this->tuition->id => 27600]);
    fchGroup('Class III Fee', [$this->three], [$this->tuition->id => 30000]);

    expect(fchRefusal(fn () => $this->charts->setHeadChart($this->tuition, $this->senior)))
        ->toBe('Tuition Fee cannot come off "Junior": classes there pay it - Class I (₹27,600). Type 0 for it on those classes first.');

    // Through Fee setup's head drawer too (FeeStructureService::saveHead).
    expect(fchRefusal(fn () => $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $this->senior->id], $this->tuition)))
        ->toContain('cannot show on "Senior" only')
        ->and($this->tuition->fresh()->fee_chart_id)->toBeNull();

    // Back on every chart is always allowed; one chart once only its classes pay it.
    $this->charts->setHeadChart($this->seniorTuition, null);
    expect($this->seniorTuition->fresh()->fee_chart_id)->toBeNull();

    $this->groups->removeGroupHead(FeeGroup::where('name', 'Class I Fee')->firstOrFail(), $this->tuition->id);
    $this->charts->setHeadChart($this->tuition, $this->senior);
    expect($this->tuition->fresh()->fee_chart_id)->toBe($this->senior->id)
        ->and(ActivityLog::where('action', 'fee.head_chart_set')->count())->toBe(2);
});

it('saves a head with its chart, keeps it when left out, and refuses an unknown chart', function () {
    $senior = $this->charts->create('Senior');

    $lab = $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fee', 'kind_code' => 'OTHER', 'fee_plan_id' => $this->once->id, 'fee_chart_id' => $senior->id]);
    expect($lab->fee_chart_id)->toBe($senior->id);

    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fees', 'kind_code' => 'OTHER', 'fee_plan_id' => $this->once->id], $lab);
    expect($lab->fresh()->fee_chart_id)->toBe($senior->id);

    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab Fees', 'kind_code' => 'OTHER', 'fee_plan_id' => $this->once->id, 'fee_chart_id' => ''], $lab);
    expect($lab->fresh()->fee_chart_id)->toBeNull();

    expect(fchRefusal(fn () => $this->fees->saveHead(['code' => 'ART', 'name' => 'Art Fee', 'kind_code' => 'OTHER', 'fee_plan_id' => $this->once->id, 'fee_chart_id' => 999999])))
        ->toContain('no longer there');
});

// ======================================================= grid and sheet

it('saves one chart\'s grid, leaving other charts\' classes and heads not on the grid untouched', function () {
    fchTwoCharts();
    $one = fchGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);
    $three = fchGroup('Class III Fee', [$this->three], [$this->admission->id => 5000, $this->seniorTuition->id => 36000]);

    $chart = $this->sheets->chart($this->session, $this->junior);
    expect(array_column($chart['rows'], 'class'))->toBe(['Class I'])
        ->and(array_unique(array_column($chart['columns'], 'head')))->toBe(['Admission Fee', 'Tuition Fee']);

    // Class I's tuition typed; its admission column not sent at all.
    $t = $this->tuition->id;
    $result = $this->sheets->checkGrid([$this->one->id => ["h{$t}-1" => '7500', "h{$t}-2" => '7500', "h{$t}-3" => '7500', "h{$t}-4" => '7500']], $this->session, $this->junior);

    expect($result['errors'])->toBe([])
        ->and($result['preview']['head_ids'])->toEqualCanonicalizing([$this->admission->id, $this->tuition->id]);

    $this->sheets->apply($result['preview'], $this->session, $this->junior);

    expect(fchAmounts($one))->toBe(['Admission Fee' => 4500.0, 'Tuition Fee' => 30000.0])
        ->and(fchAmounts($three))->toBe(['Admission Fee' => 5000.0, 'Tuition Fee - Senior' => 36000.0]);

    // A senior class sent on the junior chart is refused, nothing saved.
    $refused = $this->sheets->checkGrid([$this->three->id => ['h'.$this->admission->id => '0']], $this->session, $this->junior);
    expect($refused['preview'])->toBeNull()
        ->and($refused['errors'][0]['message'])->toBe('Class III was moved to the "Senior" fee chart while you were typing.');

    // A key from another chart's head is an unknown column on this one.
    $stale = $this->sheets->checkGrid([$this->one->id => ['h'.$this->seniorTuition->id.'-1' => '1']], $this->session, $this->junior);
    expect($stale['errors'][0]['message'])->toBe('The fee heads changed while you were typing.');
});

it('refuses saving a checked grid when one of its heads left the chart since', function () {
    fchTwoCharts();
    fchGroup('Class III Fee', [$this->three], []);
    $s = $this->seniorTuition->id;

    $result = $this->sheets->checkGrid([$this->three->id => ["h{$s}-1" => '9000', "h{$s}-2" => '9000', "h{$s}-3" => '9000', "h{$s}-4" => '9000']], $this->session, $this->senior);
    expect($result['errors'])->toBe([]);

    $this->charts->setHeadChart($this->seniorTuition, $this->junior);

    expect(fchRefusal(fn () => $this->sheets->apply($result['preview'], $this->session, $this->senior)))
        ->toContain('The fee heads on "Senior" changed');
});

it('keeps a whole-school grid working as before charts', function () {
    $one = fchGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);
    $t = $this->tuition->id;

    $result = $this->sheets->checkGrid([$this->one->id => ['h'.$this->admission->id => '0', "h{$t}-1" => '6900', "h{$t}-2" => '6900', "h{$t}-3" => '6900', "h{$t}-4" => '6900']], $this->session);
    $this->sheets->apply($result['preview'], $this->session);

    expect(fchAmounts($one))->toBe(['Tuition Fee' => 27600.0]);
});

it('downloads and checks a sheet per chart', function () {
    fchTwoCharts();
    fchGroup('Class III Fee', [$this->three], [$this->seniorTuition->id => 36000]);

    $response = $this->sheets->template($this->session, $this->senior);
    expect($response->headers->get('content-disposition'))->toContain('class-fees-Senior-2026-27.xlsx');

    $rows = fchDownload($response);
    expect($rows[0])->toBe([
        'Class', 'Admission Fee',
        'Tuition Fee - April-June', 'Tuition Fee - July-Sept', 'Tuition Fee - Oct-Dec', 'Tuition Fee - Jan-Mar',
        'Tuition Fee - Senior - April-June', 'Tuition Fee - Senior - July-Sept', 'Tuition Fee - Senior - Oct-Dec', 'Tuition Fee - Senior - Jan-Mar',
    ])->and(array_map(fn ($r) => $r[0], array_slice($rows, 1)))->toBe(['Class III', 'Class IV'])
        ->and(array_map('floatval', array_slice($rows[1], 6)))->toBe([9000.0, 9000.0, 9000.0, 9000.0]);

    $junior = fchDownload($this->sheets->template($this->session, $this->junior));
    expect(array_map(fn ($r) => $r[0], array_slice($junior, 1)))->toBe(['P.Group', 'Class I'])
        ->and($junior[0])->toHaveCount(6);

    // A senior class on the junior sheet, and a senior column.
    $headings = ['Class', 'Admission Fee', 'Tuition Fee - April-June', 'Tuition Fee - July-Sept', 'Tuition Fee - Oct-Dec', 'Tuition Fee - Jan-Mar'];
    $bad = $this->sheets->check(fchSheet($headings, [['Class I', 0, 6900, 6900, 6900, 6900], ['Class III', 0, 1, 1, 1, 1]]), $this->session, $this->junior);
    expect(array_column($bad['errors'], 'message'))->toBe(['Class III is on the "Senior" fee chart, not on "Junior".'])
        ->and($bad['errors'][0]['fix'])->toBe('Delete this row, and upload its amounts with the sheet of the "Senior" chart.');

    $col = $this->sheets->check(fchSheet([...$headings, 'Tuition Fee - Senior - April-June'], [['Class I', 0, 6900, 6900, 6900, 6900, 0]]), $this->session, $this->junior);
    expect(array_column($col['errors'], 'message'))->toBe(['Tuition Fee - Senior is not on the "Junior" fee chart.']);

    $good = $this->sheets->check(fchSheet($headings, [['Class I', 0, 6900, 6900, 6900, 6900]]), $this->session, $this->junior);
    expect($good['errors'])->toBe([]);
    $this->sheets->apply($good['preview'], $this->session, $this->junior);

    expect(fchAmounts(FeeGroup::where('name', 'Class I Fee')->firstOrFail()))->toBe(['Tuition Fee' => 27600.0])
        ->and(fchAmounts(FeeGroup::where('name', 'Class III Fee')->firstOrFail()))->toBe(['Tuition Fee - Senior' => 36000.0]);
});

// ======================================================== chart classes

it('adds classes onto the chart they were added from, and offers a class on another chart only as an extra chart', function () {
    $first = $this->charts->first();
    $senior = $this->charts->create('Senior');

    expect($this->chartClasses->addable($senior))->toBe([
        $this->pgroup->id => 'P.Group', $this->one->id => 'Class I', $this->three->id => 'Class III', $this->four->id => 'Class IV',
    ]);

    $this->chartClasses->add([$this->three->id, $this->four->id], $this->session, $senior);
    $this->chartClasses->add([$this->one->id], $this->session, $first);

    expect($this->chartClasses->classes($senior)->pluck('name')->all())->toBe(['Class III', 'Class IV'])
        ->and($this->chartClasses->classes($first)->pluck('name')->all())->toBe(['Class I'])
        ->and($this->chartClasses->classes()->pluck('name')->all())->toBe(['Class I', 'Class III', 'Class IV'])
        // A class on another chart is offered too (2026-11-01: as an extra chart), named with its chart.
        ->and($this->chartClasses->addable($first))->toBe([$this->pgroup->id => 'P.Group', $this->three->id => 'Class III', $this->four->id => 'Class IV'])
        ->and($this->chartClasses->elsewhere($first))->toBe([$this->three->id => 'Senior', $this->four->id => 'Senior'])
        ->and($this->chartClasses->addable($senior))->toBe([$this->pgroup->id => 'P.Group', $this->one->id => 'Class I'])
        ->and($this->chartClasses->addable())->toBe([$this->pgroup->id => 'P.Group']);

    // Off the fee chart, it is on no chart: back on the first one.
    $this->chartClasses->remove($this->four->id, $this->session);
    expect(FeeChartClass::where('school_class_id', $this->four->id)->exists())->toBeFalse()
        ->and($this->charts->chartOf($this->four->id)->id)->toBe($first->id)
        ->and($this->chartClasses->classes($senior)->pluck('name')->all())->toBe(['Class III']);
});
