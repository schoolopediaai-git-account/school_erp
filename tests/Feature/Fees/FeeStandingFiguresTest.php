<?php

use App\Livewire\Reports\FeeCollectionSummary;
use App\Livewire\Reports\FeeHeadWiseCollection;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\LwtcStudent;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeHeadWiseCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStandingFigures;
use App\Services\FeeStructureService;
use App\Services\FeeTcAdjustmentService;
use App\Services\LwtcService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| One formula on two pages (owner, 2026-12-15): Fee collection summary and Fee
| collection head-wise read Payable, Concession, Waive off, Adjusted on TC,
| Paid and Balance from FeeStandingFigures, so for the same session, dates,
| class and Students filter their totals are equal - with a waive off, a
| concession, a late fee, a TC adjust, a cancelled receipt and an LWTC
| student in the data. Paid is the receipts between the dates (LWTC ones
| too); Balance is Payable less the fees and late fee received in them.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-10-20 10:00:00');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->five->sections()->attach([$a->id => ['school_id' => $this->school->id, 'is_active' => true]]);
    $this->six->sections()->attach([$a->id => ['school_id' => $this->school->id, 'is_active' => true]]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id]);
    $fees->saveHead(['code' => 'ADM', 'name' => 'Admission', 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id, 'charge_once' => true]);

    $structure = $fees->saveStructure(['code' => 'SCHOOL', 'name' => 'Whole school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'ADM', 'amount' => 5000, 'instalment_seq' => 1],
    ]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $enrol = function (string $first, SchoolClass $class) use ($a): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $a->id, 'status' => 'ACTIVE',
        ]);
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->yashvi = $enrol('Yashvi', $this->five);
    $this->kabir = $enrol('Kabir', $this->five);
    $this->ira = $enrol('Ira', $this->six);
    $this->zara = $enrol('Zara', $this->six);
    $this->leela = $enrol('Leela', $this->six);

    $ledger = app(FeeLedgerService::class);
    $collect = app(FeeCollectionService::class);
    $line = fn (Student $s, int $seq, string $head = 'TUI') => FeeDemand::query()->where('student_id', $s->id)
        ->where('instalment_seq', $seq)->whereHas('head', fn ($q) => $q->where('code', $head))->firstOrFail();

    // Yashvi: 15,000 paid; a 300 late fee on her second quarter.
    $collect->collect($this->yashvi, 15000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $ledger->fine($line($this->yashvi, 2), 300, '2026-07-30', 'Late fee');

    // Kabir: second quarter waived off in full, 2,000 concession on the third.
    $ledger->waive($line($this->kabir, 2), 10000, 'Hardship', '2026-07-01');
    $ledger->concession($line($this->kabir, 3), 2000, '2026-07-01', 'Sibling');

    // Ira: her only receipt cancelled - it counts nothing.
    $collect->cancel($collect->collect($this->ira, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-10']), 'Wrong student');

    // Zara: paid the first quarter, then took a TC - the last two quarters closed.
    $collect->collect($this->zara, 15000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    app(FeeTcAdjustmentService::class)->adjust($this->zara, [$line($this->zara, 3)->id, $line($this->zara, 4)->id], 'TC taken', $this->admin->id, '2026-10-01');

    // Leela: paid 5,000, then left without a TC (LWTC) and paid 2,000 more on an LWTC receipt.
    $collect->collect($this->leela, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $lwtc = app(LwtcService::class);
    $lwtc->mark([$this->leela->id], '2026-09-01', null, $this->admin->id);
    $row = LwtcStudent::query()->where('student_id', $this->leela->id)->firstOrFail();
    $lwtc->setDue($row, 20000, $this->admin->id);
    $lwtc->receive($row, ['amount' => 2000, 'mode_code' => 'CASH', 'received_at' => '2026-09-05 11:00'], $this->admin->id);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** The figures both pages must agree on. */
function standingTotals(array $totals): array
{
    $figures = array_map(fn ($v) => (float) $v, array_intersect_key($totals, array_flip(['payable', 'paid', 'concession', 'waiver', 'tc', 'rte', 'balance', 'received_fee', 'received_fine', 'advance', 'lwtc'])));
    ksort($figures);

    return $figures;
}

function bothPages(object $test, string $students = 'active', ?SchoolClass $class = null, array $dates = ['2026-04-01', '2026-10-20']): array
{
    $summary = app(FeeCollectionSummaryService::class)->report($test->session, $class ? [$class->id] : [], null, $students, '', null, $dates[0], $dates[1]);
    $headWise = app(FeeHeadWiseCollectionService::class)->report([
        'from' => $dates[0], 'to' => $dates[1], 'class_id' => $class?->id, 'students' => $students,
    ]);

    return [$summary, $headWise];
}

it('gives both pages the same Payable, Paid, Concession, Waive off, TC and Balance for every Students choice and class', function () {
    foreach (['active', 'tc', 'lwtc'] as $students) {
        foreach ([null, $this->five, $this->six] as $class) {

            foreach ([['2026-04-01', '2026-10-20'], ['2026-04-01', '2026-04-10'], ['2026-09-01', '2026-09-30']] as $dates) {
                [$summary, $headWise] = bothPages($this, $students, $class, $dates);
                $label = "students={$students} class=".($class?->code ?? 'all').' dates='.implode('..', $dates);

                expect(standingTotals($headWise['totals']))->toBe(standingTotals($summary['totals']), $label)
                    // Head-wise's Paid column is its receipts' total.
                    ->and($headWise['totals']['total'])->toBe($summary['totals']['paid'], $label)
                    ->and($headWise['totals']['strength'])->toBe(count($summary['rows']), $label);
            }
        }
    }
});

it('works the figures out by the owner’s rules', function () {
    [$summary, $headWise] = bothPages($this);
    $row = fn (Student $s) => collect($summary['rows'])->first(fn (array $r) => $r['student']->id === $s->id);

    // The LWTC student is not on the roll, so not counted by default.
    expect(collect($summary['rows'])->pluck('student.id')->all())->not->toContain($this->leela->id)
        ->and(collect($headWise['groups'])->pluck('rows')->flatten(1)->pluck('student.id')->all())->not->toContain($this->leela->id);

    // Yashvi: 45,000 + 300 late fee; 15,000 paid; Balance = Payable - paid.
    expect($row($this->yashvi)['payable'])->toBe(45300.0)
        ->and($row($this->yashvi)['paid'])->toBe(15000.0)
        ->and($row($this->yashvi)['balance'])->toBe(30300.0);

    // Kabir: 45,000 - 10,000 waive off - 2,000 concession.
    expect($row($this->kabir)['payable'])->toBe(33000.0)
        ->and($row($this->kabir)['waiver'])->toBe(10000.0)
        ->and($row($this->kabir)['concession'])->toBe(2000.0)
        ->and($row($this->kabir)['paid'])->toBe(0.0)
        ->and($row($this->kabir)['balance'])->toBe(33000.0);

    // Ira: a cancelled receipt pays nothing.
    expect($row($this->ira)['paid'])->toBe(0.0)
        ->and($row($this->ira)['balance'])->toBe($row($this->ira)['payable']);

    // Zara: dues closed on TC are their own figure and NOT taken off
    // Payable, so Balance (Payable - received) still holds them.
    $zara = $row($this->zara);
    expect($zara['tc'])->toBeGreaterThan(0.0)
        ->and($zara['payable'])->toBe(round($zara['fee'] + $zara['fine'], 2))
        ->and($zara['paid'])->toBe(15000.0)
        ->and($zara['balance'])->toBe(round($zara['payable'] - 15000.0, 2));

    // The LWTC choice lists Leela: her fee receipt and her LWTC receipt are
    // both Paid; only the fee receipt comes off her Balance.
    [$left, $leftHeadWise] = bothPages($this, 'lwtc');
    $leela = collect($leftHeadWise['groups'])->pluck('rows')->flatten(1)->firstWhere('student.id', $this->leela->id);
    expect(array_column(array_column($left['rows'], 'student'), 'id'))->toBe([$this->leela->id])
        ->and($leela['lwtc'])->toBe(2000.0)
        ->and($leela['total'])->toBe(7000.0)
        ->and($left['rows'][0]['paid'])->toBe(7000.0)
        ->and($leela['balance'])->toBe(round($leela['payable'] - 5000.0, 2));
});

it('narrows Paid and Balance by the dates, never Payable, Concession or Waive off', function () {
    [$summaryAll, $all] = bothPages($this);
    [$summary, $september] = bothPages($this, 'active', null, ['2026-09-01', '2026-09-30']);

    expect($all['totals']['total'])->toBe(30000.0)
        ->and($summaryAll['totals']['paid'])->toBe(30000.0)
        ->and($september['totals']['total'])->toBe(0.0)
        ->and($summary['totals']['paid'])->toBe(0.0)
        ->and($summary['totals']['balance'])->toBe($summary['totals']['payable'])
        ->and($summary['totals']['payable'])->toBe($summaryAll['totals']['payable'])
        ->and($summary['totals']['concession'])->toBe($summaryAll['totals']['concession'])
        ->and($summary['totals']['waiver'])->toBe($summaryAll['totals']['waiver']);
});

it('shows the same note under the same figure on both pages', function () {
    $summary = Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-10-20'])->test(FeeCollectionSummary::class);
    $headWise = Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-10-20'])->test(FeeHeadWiseCollection::class);

    foreach (['payable', 'paid', 'concession', 'waiver', 'balance'] as $figure) {
        $summary->assertSee(FeeStandingFigures::note($figure));
        $headWise->assertSee(FeeStandingFigures::note($figure));
    }

    $summary->assertSee(FeeStandingFigures::note('tc'))->assertSee(FeeStandingFigures::note('rte'));

    // The dates on both; the Students filter on both, Active by default.
    $summary->assertSet('from', '2026-04-01')->assertSet('to', '2026-10-20')
        ->assertSet('students', 'active')->set('students', 'lwtc')->assertSee('Leela Test');
    $headWise->assertSet('students', 'active')->set('students', 'nonsense')->assertSet('students', 'active');
});
