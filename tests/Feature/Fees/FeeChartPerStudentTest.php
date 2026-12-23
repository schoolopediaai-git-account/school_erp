<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeChart;
use App\Models\FeeChartClass;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeChartClassService;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| A fee chart per student (owner, 2026-11-01): a class can be on several fee
| charts, each with its own fee group(s); each student follows one chart. A
| class-linked group bills a student only when the group's chart for the
| class is the student's chart, so no student ever gets two charts' fees.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'St. Joseph First Step School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->lastYear = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->two = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->sheets = app(FeeSheetService::class);
    $this->charts = app(FeeChartService::class);
    $this->chartClasses = app(FeeChartClassService::class);

    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10');

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 1, 'amount' => 24000, 'fee_plan_id' => $this->quarterly->id]);

    // "Normal" is the first chart; "Akashwani" a second one.
    $this->normal = $this->charts->rename($this->charts->first(), 'Normal');
    $this->akash = $this->charts->create('Akashwani');
    // No "every chart" since 2026-11-18: Tuition is ticked onto both charts.
    $this->charts->addHeadToChart($this->tuition, $this->akash);

    // Class I and II on Normal, Class I also on Akashwani.
    $this->chartClasses->add([$this->one->id, $this->two->id], $this->session, $this->normal);
    $this->mainGroup = FeeGroup::where('name', 'Class I Fee')->firstOrFail();
    $this->groups->setGroupHead($this->mainGroup, $this->tuition->id, '24000');
    $this->groups->setGroupHead(FeeGroup::where('name', 'Class II Fee')->firstOrFail(), $this->tuition->id, '26000');

    $this->travelTo('2026-05-15 10:00:00');
});

function fpsStudent(SchoolClass $class, string $first): Student
{
    $student = Student::factory()->admittedOn('2024-04-02')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    foreach ([test()->lastYear, test()->session] as $session) {
        Enrollment::create([
            'school_id' => test()->school->id, 'academic_session_id' => $session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
        ]);
    }

    return $student;
}

/** Class I on Akashwani as an extra chart, its group priced at ₹36,000 tuition. */
function fpsExtra(): FeeGroup
{
    test()->chartClasses->add([test()->one->id], test()->session, test()->akash);
    $group = FeeGroup::where('name', 'Class I Fee - Akashwani')->firstOrFail();
    test()->groups->setGroupHead($group, test()->tuition->id, '36000');

    return $group->fresh();
}

/** @return float tuition billed this session, bills not cancelled */
function fpsBilled(Student $student): float
{
    return (float) FeeDemand::query()
        ->where('student_id', $student->id)
        ->where('status', '!=', FeeDemand::CANCELLED)
        ->sum('gross_amount');
}

function fpsRefusal(callable $fn): string
{
    try {
        $fn();
    } catch (DomainRefusal $refusal) {
        return $refusal->getMessage();
    }

    throw new RuntimeException('Expected a refusal.');
}

function fpsEnrollmentChart(Student $student): ?int
{
    $id = Enrollment::where('student_id', $student->id)->where('academic_session_id', test()->session->id)->value('fee_chart_id');

    return $id === null ? null : (int) $id;
}

// ================================================================ schema

it('runs its migration again without harm', function () {
    $migration = require base_path('database/migrations/2026_11_01_100000_fee_charts_per_student.php');
    $migration->up();

    expect(collect(Schema::getIndexes('fee_chart_classes'))->pluck('name')->all())
        ->toContain('uq_fee_chart_classes_pair', 'uq_fee_chart_classes_main')
        ->not->toContain('uq_fee_chart_classes_class')
        ->and(Schema::hasColumn('fee_groups', 'fee_chart_id'))->toBeTrue()
        ->and(Schema::hasColumn('enrollments', 'fee_chart_id'))->toBeTrue();
});

// ================================================================ charts

it('puts a class already on a chart on another as an extra chart, with its own empty group', function () {
    expect($this->chartClasses->addable($this->akash))->toBe([$this->one->id => 'Class I', $this->two->id => 'Class II'])
        ->and($this->chartClasses->elsewhere($this->akash))->toBe([$this->one->id => 'Normal', $this->two->id => 'Normal'])
        ->and($this->chartClasses->addable($this->normal))->toBe([]);

    $added = $this->chartClasses->add([$this->one->id], $this->session, $this->akash);
    $group = FeeGroup::where('name', 'Class I Fee - Akashwani')->firstOrFail();

    expect($added)->toBe(['Class I'])
        ->and($group->fee_chart_id)->toBe((int) $this->akash->id)
        ->and($group->heads)->toHaveCount(0)
        ->and($group->classes->pluck('id')->all())->toBe([$this->one->id])
        ->and(FeeChartClass::where('school_class_id', $this->one->id)->whereNull('is_main')->value('fee_chart_id'))->toBe($this->akash->id)
        ->and($this->charts->chartOf($this->one->id)->id)->toBe($this->normal->id)
        ->and($this->charts->chartsOf($this->one->id)->pluck('name')->all())->toBe(['Normal', 'Akashwani'])
        ->and($this->charts->isMain($this->normal, $this->one->id))->toBeTrue()
        ->and($this->charts->isMain($this->akash, $this->one->id))->toBeFalse()
        ->and($this->charts->classIds($this->akash))->toBe([$this->one->id])
        ->and($this->charts->extraClassIds($this->akash))->toBe([$this->one->id])
        ->and($this->charts->extraClassIds($this->normal))->toBe([])
        ->and($this->chartClasses->classes($this->akash)->pluck('name')->all())->toBe(['Class I'])
        ->and($this->chartClasses->classes($this->normal)->pluck('name')->all())->toBe(['Class I', 'Class II'])
        ->and($this->chartClasses->addable($this->akash))->toBe([$this->two->id => 'Class II'])
        ->and($this->charts->chartChoices($this->one->id))->toBe([
            ['id' => $this->normal->id, 'name' => 'Normal', 'main' => true],
            ['id' => $this->akash->id, 'name' => 'Akashwani', 'main' => false],
        ])
        ->and($this->charts->chartChoices($this->two->id))->toBe([
            ['id' => $this->normal->id, 'name' => 'Normal', 'main' => true],
        ]);

    // Adding it again changes nothing.
    expect($this->chartClasses->add([$this->one->id], $this->session, $this->akash))->toBe([])
        ->and(FeeGroup::where('name', 'like', 'Class I Fee - Akashwani%')->count())->toBe(1);
});

it('lets the same head sit in both charts\' groups of a class, but never twice on one chart', function () {
    $extra = fpsExtra();

    expect(fchAmountsOf($extra))->toBe(['Tuition Fee' => 36000.0]);

    $second = $this->groups->saveGroup(['name' => 'Second main group']);
    $this->groups->setGroupHead($second, $this->tuition->id, '1000');

    expect(fpsRefusal(fn () => $this->groups->setClasses($second, [$this->one->id])))
        ->toContain('Class I already gets Tuition Fee from "Class I Fee"');
});

function fchAmountsOf(FeeGroup $group): array
{
    return $group->fresh()->heads->mapWithKeys(fn ($h) => [$h->name => (float) $h->pivot->amount])->all();
}

it('moves only the main chart, and refuses moving onto a chart the class is on as an extra', function () {
    fpsExtra();

    expect(fpsRefusal(fn () => $this->charts->moveClasses($this->akash, [$this->one->id])))
        ->toBe('Class I is already on "Akashwani" for some of its students. Take it off "Akashwani" first (the × on its row there), then move it.');

    $third = $this->charts->create('Third');
    $this->charts->moveClasses($third, [$this->one->id]);

    expect($this->charts->chartsOf($this->one->id)->pluck('name')->all())->toBe(['Third', 'Akashwani'])
        ->and($this->charts->extraClassIds($this->akash))->toBe([$this->one->id]);
});

it('refuses removing a chart while a class is on it as an extra', function () {
    fpsExtra();

    expect(fpsRefusal(fn () => $this->charts->delete($this->akash)))->toContain('"Akashwani" still has classes or fee heads on it.');
});

it('draws a head of a chart where an extra class is priced on it, and not on the main chart', function () {
    $own = $this->fees->saveHead(['code' => 'AKF', 'name' => 'Akashwani Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 5000, 'fee_plan_id' => $this->quarterly->id, 'fee_chart_id' => $this->akash->id]);
    $extra = fpsExtra();
    $this->groups->setGroupHead($extra, $own->id, '5000');

    expect($this->charts->headIdsFor($this->akash))->toContain($own->id)
        ->and($this->charts->headIdsFor($this->normal))->not->toContain($own->id);

    // Priced only on Akashwani, so "Akashwani only" is fine; the main group's Tuition makes Normal-only fine too.
    $this->charts->setHeadChart($own->fresh(), $this->akash);
    expect(fpsRefusal(fn () => $this->charts->setHeadChart($this->tuition->fresh(), $this->akash)))
        ->toContain('cannot come off "Normal": classes there pay it');
});

// =============================================================== billing

it('bills each student only their own chart\'s group, never both', function () {
    fpsExtra();
    $asha = fpsStudent($this->one, 'Asha');
    $bala = fpsStudent($this->one, 'Bala');
    $chitra = fpsStudent($this->two, 'Chitra');

    // Nobody has fees yet: Bala just moves.
    expect($this->groups->changeStudentChart($this->session, $this->one->id, [$bala->id], $this->akash->id))
        ->toBe(['moved' => 1, 'unchanged' => 0, 'given' => 0, 'refused' => []])
        ->and(fpsEnrollmentChart($bala))->toBe($this->akash->id);

    $preview = $this->groups->classPreview($this->session, [$this->one->id]);
    $rows = collect($preview['rows'])->keyBy('group');

    expect($rows['Class I Fee'])->toMatchArray(['chart_id' => $this->normal->id, 'chart' => 'Normal', 'charts' => 2, 'students' => 1, 'to_give' => 1, 'total' => 24000.0])
        ->and($rows['Class I Fee - Akashwani'])->toMatchArray(['chart_id' => $this->akash->id, 'chart' => 'Akashwani', 'charts' => 2, 'students' => 1, 'to_give' => 1, 'total' => 36000.0])
        ->and($preview['total'])->toBe(60000.0);

    $done = $this->groups->assignClasses($this->session);

    expect($done['added'])->toBe(3)
        ->and(fpsBilled($asha))->toBe(24000.0)
        ->and(fpsBilled($bala))->toBe(36000.0)
        ->and(fpsBilled($chitra))->toBe(26000.0)
        ->and($this->groups->classPreview($this->session, [$this->two->id])['rows'][0])->toMatchArray(['charts' => 1, 'chart' => 'Normal']);

    // Run again: nothing more.
    expect($this->groups->assignClasses($this->session)['added'])->toBe(0);
});

it('lists only the chart\'s students on a row, and refuses giving a group to a student on another chart', function () {
    $extra = fpsExtra();
    $asha = fpsStudent($this->one, 'Asha');
    $bala = fpsStudent($this->one, 'Bala');
    $this->groups->changeStudentChart($this->session, $this->one->id, [$bala->id], $this->akash->id);

    $main = $this->groups->classStudents($this->session, $this->mainGroup->id, $this->one->id);
    $other = $this->groups->classStudents($this->session, $extra->id, $this->one->id);

    expect($main->map(fn ($r) => $r['student']->first_name)->all())->toBe(['Asha'])
        ->and($main->first()['chart_id'])->toBe($this->normal->id)
        ->and($other->map(fn ($r) => $r['student']->first_name)->all())->toBe(['Bala'])
        ->and($other->first()['chart_id'])->toBe($this->akash->id);

    $done = $this->groups->giveToStudents($this->session, $this->mainGroup->id, [$asha->id, $bala->id], $this->one->id);

    expect($done)->toBe(['added' => 1, 'unchanged' => 0, 'refused' => [
        ['student' => 'Bala Test', 'reason' => 'On the "Akashwani" fee chart, not this one.'],
    ]])
        ->and(fpsBilled($bala))->toBe(0.0);
});

it('gives a new admission the main chart\'s groups only', function () {
    fpsExtra();
    $neha = fpsStudent($this->one, 'Neha');

    $done = $this->groups->giveClassGroups($neha, $this->session);

    expect($done['added'])->toBe(1)
        ->and(fpsBilled($neha))->toBe(24000.0)
        ->and(fpsEnrollmentChart($neha))->toBeNull();
});

it('behaves as before with one chart per class', function () {
    $asha = fpsStudent($this->one, 'Asha');

    $row = $this->groups->classPreview($this->session, [$this->one->id])['rows'][0];
    expect($row)->toMatchArray(['charts' => 1, 'chart' => 'Normal', 'students' => 1, 'to_give' => 1, 'total' => 24000.0]);

    $this->groups->assignClasses($this->session);
    expect(fpsBilled($asha))->toBe(24000.0);
});

// =================================================== changeStudentChart

it('moves a student with fees: old chart\'s fees come off, new chart\'s are given', function () {
    fpsExtra();
    $asha = fpsStudent($this->one, 'Asha');
    $this->groups->assignClasses($this->session);
    $old = FeeAssignment::where('student_id', $asha->id)->active()->pluck('id')->all();

    $done = $this->groups->changeStudentChart($this->session, $this->one->id, [$asha->id], $this->akash->id);

    expect($done)->toBe(['moved' => 1, 'unchanged' => 0, 'given' => 1, 'refused' => []])
        ->and(fpsBilled($asha))->toBe(36000.0)
        ->and(FeeAssignment::whereIn('id', $old)->active()->count())->toBe(0)
        ->and(FeeAssignment::where('student_id', $asha->id)->active()->value('fee_group_id'))
        ->toBe(FeeGroup::where('name', 'Class I Fee - Akashwani')->value('id'))
        ->and(fpsEnrollmentChart($asha))->toBe($this->akash->id)
        ->and(ActivityLog::where('action', 'fee.student_chart_changed')->latest('id')->value('summary'))
        ->toBe('Moved 1 student(s) of Class I to the fee chart "Akashwani": Asha Test');

    // Already there: unchanged. Back to the main chart stores NULL.
    expect($this->groups->changeStudentChart($this->session, $this->one->id, [$asha->id], $this->akash->id))
        ->toMatchArray(['moved' => 0, 'unchanged' => 1]);

    $back = $this->groups->changeStudentChart($this->session, $this->one->id, [$asha->id], $this->normal->id);
    expect($back)->toMatchArray(['moved' => 1, 'given' => 1])
        ->and(fpsBilled($asha))->toBe(24000.0)
        ->and(fpsEnrollmentChart($asha))->toBeNull();
});

it('refuses moving a student once money was taken, and changes nothing for them', function () {
    fpsExtra();
    $asha = fpsStudent($this->one, 'Asha');
    $bala = fpsStudent($this->one, 'Bala');
    $this->groups->assignClasses($this->session);
    $this->ledger->payment(FeeDemand::where('student_id', $asha->id)->orderBy('instalment_seq')->first(), 500);

    $done = $this->groups->changeStudentChart($this->session, $this->one->id, [$asha->id, $bala->id], $this->akash->id);

    expect($done)->toBe(['moved' => 1, 'unchanged' => 0, 'given' => 1, 'refused' => [
        ['student' => 'Asha Test', 'reason' => 'Money has already been taken on Class I Fee, so the fee chart cannot change. See Collect fees.'],
    ]])
        ->and(fpsBilled($asha))->toBe(24000.0)
        ->and(fpsEnrollmentChart($asha))->toBeNull()
        ->and(fpsBilled($bala))->toBe(36000.0);
});

it('refuses a chart the class is not on, a student not in the class, and a closed session', function () {
    fpsExtra();
    $asha = fpsStudent($this->one, 'Asha');
    $chitra = fpsStudent($this->two, 'Chitra');

    expect(fpsRefusal(fn () => $this->groups->changeStudentChart($this->session, $this->two->id, [$chitra->id], $this->akash->id)))
        ->toBe('That fee chart is not one of Class II\'s fee charts. Reload the page and choose again.');

    expect($this->groups->changeStudentChart($this->session, $this->one->id, [$chitra->id], $this->akash->id))
        ->toBe(['moved' => 0, 'unchanged' => 0, 'given' => 0, 'refused' => [['student' => 'Chitra Test', 'reason' => 'Not in Class I this session.']]]);

    $this->session->update(['is_locked' => true]);
    expect(fpsRefusal(fn () => $this->groups->changeStudentChart($this->session->fresh(), $this->one->id, [$asha->id], $this->akash->id)))
        ->toContain('session is closed');
});

// ======================================================== remove extra

it('takes a class off its extra chart: refused while billed there, then its students go back to the main chart', function () {
    $extra = fpsExtra();
    $bala = fpsStudent($this->one, 'Bala');
    $this->groups->changeStudentChart($this->session, $this->one->id, [$bala->id], $this->akash->id);
    $this->groups->assignClasses($this->session);

    // The main chart cannot go while the extra one is there.
    expect(fpsRefusal(fn () => $this->chartClasses->remove($this->one->id, $this->session, $this->normal)))
        ->toBe('Class I is also on the "Akashwani" fee chart. Take it off there first.')
        ->and(fpsRefusal(fn () => $this->chartClasses->remove($this->one->id, $this->session, $this->akash)))
        ->toContain('Class I cannot come off "Akashwani": 1 student was given fees through "Class I Fee - Akashwani" this session.');

    // Bala back on Normal (his unpaid Akashwani fees come off); Dev, with no
    // fees yet, stays on Akashwani.
    $this->groups->changeStudentChart($this->session, $this->one->id, [$bala->id], $this->normal->id);
    $dev = fpsStudent($this->one, 'Dev');
    $this->groups->changeStudentChart($this->session, $this->one->id, [$dev->id], $this->akash->id);
    expect(fpsEnrollmentChart($dev))->toBe($this->akash->id);

    $this->chartClasses->remove($this->one->id, $this->session, $this->akash);

    expect(fpsEnrollmentChart($dev))->toBeNull()
        ->and(fpsEnrollmentChart($bala))->toBeNull()
        ->and(fpsBilled($bala))->toBe(24000.0)
        ->and(FeeChartClass::where('fee_chart_id', $this->akash->id)->exists())->toBeFalse()
        ->and(FeeGroup::whereKey($extra->id)->active()->exists())->toBeFalse()
        ->and($this->charts->chartsOf($this->one->id)->pluck('name')->all())->toBe(['Normal'])
        ->and(FeeGroup::whereKey($this->mainGroup->id)->active()->exists())->toBeTrue();

    // Now the chart is empty, it can go.
    $this->charts->delete($this->akash);
    expect(FeeChart::whereKey($this->akash->id)->exists())->toBeFalse();
});

// ============================================================== sheet

it('reads and writes the chart\'s own group for a class on two charts', function () {
    $extra = fpsExtra();

    $onMain = collect($this->sheets->chart($this->session, $this->normal)['rows'])->firstWhere('class_id', $this->one->id);
    $onExtra = collect($this->sheets->chart($this->session, $this->akash)['rows'])->firstWhere('class_id', $this->one->id);
    $key = $this->sheets->chart($this->session, $this->akash)['columns'][0]['key'];

    expect(array_sum($onMain['values']))->toBe(24000.0)
        ->and(array_sum($onExtra['values']))->toBe(36000.0);

    $cells = array_fill_keys(array_keys($onExtra['values']), 10000);
    $checked = $this->sheets->checkGrid([$this->one->id => $cells], $this->session, $this->akash);

    expect($checked['errors'])->toBe([]);

    $this->sheets->apply($checked['preview'], $this->session, $this->akash);

    expect(fchAmountsOf($extra))->toBe(['Tuition Fee' => 40000.0])
        ->and(fchAmountsOf($this->mainGroup))->toBe(['Tuition Fee' => 24000.0])
        ->and($key)->toStartWith('h');
});

it('makes a new group of the chart when the extra class has none there', function () {
    $extra = fpsExtra();
    // The extra group gone (as if removed by hand): the sheet makes a new one for the chart.
    $extra->classes()->detach();
    $this->groups->deleteGroup($extra);

    $values = collect($this->sheets->chart($this->session, $this->akash)['columns'])->mapWithKeys(fn ($c) => [$c['key'] => 3000])->all();
    $checked = $this->sheets->checkGrid([$this->one->id => $values], $this->session, $this->akash);
    expect($checked['errors'])->toBe([]);

    $this->sheets->apply($checked['preview'], $this->session, $this->akash);

    $made = FeeGroup::where('name', 'Class I Fee - Akashwani')->active()->firstOrFail();
    expect($made->fee_chart_id)->toBe((int) $this->akash->id)
        ->and(fchAmountsOf($made))->toBe(['Tuition Fee' => 12000.0])
        ->and(fchAmountsOf($this->mainGroup))->toBe(['Tuition Fee' => 24000.0]);
});
