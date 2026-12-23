<?php

use App\Livewire\Reports\FeeCollectionSummary;
use App\Livewire\Reports\TcFeeAdjustmentReport;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\FeeCollectionService;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\FeeTcAdjustmentService;
use App\Services\TcFeeAdjustmentReportService;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| TC fee adjustments report: one line per "TC taken" on Collect fees, with
| the figures kept on the adjustment; undone ones hidden unless asked for and
| never counted.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    // Before the first instalment falls due: no late fee anywhere.
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);
    $this->counter = app(FeeCollectionService::class);
    $this->tc = app(FeeTcAdjustmentService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $enrol = function (string $first, SchoolClass $class) use ($version) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Lalwani', 'category_code' => 'GEN']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
        ]);
        $this->feeLedger->raiseDemands($this->feeLedger->assign($student, $version), '2026-04-01');

        return $student;
    };

    $this->student = $enrol('Yashvi', $this->five);
    $this->other = $enrol('Kabir', $this->six);

    $this->sbi = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Fees A/c', 'kind' => 'bank', 'account_no' => '30123456789', 'is_active' => true]);

    // Yashvi paid the first quarter, then took a TC owing the other three.
    $this->counter->collect($this->student, 10000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);

    $open = fn (Student $s) => FeeDemand::query()->where('student_id', $s->id)->where('status', FeeDemand::OPEN)
        ->orderBy('due_date')->pluck('id')->map(fn ($id) => (int) $id)->all();

    $this->yashviTc = $this->tc->adjust($this->student, array_slice($open($this->student), 1), 'Left without paying', $this->admin->id, '2026-04-10');
    // Kabir took a TC owing all four; that one was undone later.
    $this->kabirTc = $this->tc->adjust($this->other, $open($this->other), 'Moved to another town', $this->admin->id, '2026-04-10');
    $this->tc->undo($this->kabirTc, 'Pressed by mistake', $this->admin->id);
});

it('lists an adjustment with the figures kept when the dues were closed', function () {
    $rows = app(TcFeeAdjustmentReportService::class)->rowsFor(
        app(TcFeeAdjustmentReportService::class)->query([])->get()
    );

    expect($rows)->toHaveCount(1);
    $row = $rows[$this->yashviTc->id];

    expect($row['student'])->toBe('Yashvi Lalwani')
        ->and($row['class'])->toBe('Class V')
        ->and($row['section'])->toBe('A')
        ->and($row['assigned_amount'])->toEqual(40000.0)
        ->and($row['paid_amount'])->toEqual(10000.0)
        ->and($row['adjusted_fee'])->toEqual(30000.0)
        ->and($row['adjusted_fine'])->toEqual(0.0)
        ->and($row['after_tc_amount'])->toEqual(10000.0)
        ->and($row['reason'])->toBe('Left without paying')
        ->and($row['done_by'])->toBe($this->admin->name)
        ->and($row['tc_no'])->toBe('On paper')
        ->and($row['undone'])->toBeFalse();

    Livewire::test(TcFeeAdjustmentReport::class)
        ->assertOk()
        ->assertSee('Yashvi Lalwani')
        ->assertSee('Left without paying')
        ->assertSee('30,000.00')
        ->assertSee('On paper')
        ->assertViewHas('summary', fn (array $s) => $s['students'] === 1 && $s['adjusted_fee'] === 30000.0 && $s['after_tc_amount'] === 10000.0);
});

it('hides undone adjustments, and shows them greyed and uncounted with the checkbox', function () {
    Livewire::test(TcFeeAdjustmentReport::class)
        ->assertDontSee('Kabir Lalwani')
        ->set('undone', true)
        ->assertSee('Kabir Lalwani')
        ->assertSee('Undone 10 Apr 2026 — Pressed by mistake')
        ->assertSeeHtml('data-undone')
        // Undone is never counted.
        ->assertViewHas('summary', fn (array $s) => $s['students'] === 1 && $s['adjusted_fee'] === 30000.0 && $s['undone'] === 1);
});

it('narrows by class, and empties the section when the class changes', function () {
    Livewire::test(TcFeeAdjustmentReport::class)
        ->set('undone', true)
        ->set('class', $this->six->id)
        ->assertSee('Kabir Lalwani')
        ->assertDontSee('Yashvi Lalwani')
        ->set('section', $this->a->id)
        ->set('class', $this->five->id)
        ->assertSet('section', null)
        ->assertSee('Yashvi Lalwani')
        ->assertDontSee('Kabir Lalwani');
});

it('searches by name, and says so when nothing matches', function () {
    Livewire::test(TcFeeAdjustmentReport::class)
        ->set('search', 'Nobody')
        ->assertSee('No TC fee adjustments in this range')
        ->assertDontSee('wire:click="export"', false);
});

it('downloads Excel and PDF named after the range, with the figures in the workbook', function () {
    Livewire::test(TcFeeAdjustmentReport::class)
        ->call('export')
        ->assertFileDownloaded('tc-fee-adjustments-2026-04-01-to-2026-04-10.xlsx');

    Livewire::test(TcFeeAdjustmentReport::class)
        ->call('printList')
        ->assertRedirectContains('/print/');

    // Undone shown too: listed, but kept out of the Total line.
    $file = tempnam(sys_get_temp_dir(), 'tcadj').'.xlsx';
    app(TcFeeAdjustmentReportService::class)->writeWorkbook($file, ['include_undone' => true]);
    $read = iterator_to_array(Sheet::rows($file), false);
    @unlink($file);

    expect($read[0][0])->toBe('Student')
        ->and($read[0][8])->toBe('Adjusted on TC');

    $body = array_values(array_filter(array_slice($read, 1), fn ($r) => ! Sheet::isBlankRow($r)));
    $total = array_pop($body);

    expect(collect($body)->pluck(0)->sort()->values()->all())->toBe(['Kabir Lalwani', 'Yashvi Lalwani'])
        ->and($total[0])->toBe('Total')
        ->and((float) $total[5])->toBe(40000.0)
        ->and((float) $total[8])->toBe(30000.0)
        ->and((float) $total[10])->toBe(10000.0);
});

it('refuses the page and the component to a role without Fee dues, and lists it in the menu for one with it', function () {
    $teacher = $this->userWithRole('teacher');

    $this->actingAs($teacher)->get('/reports/fees/tc-adjustments')->assertForbidden();
    Livewire::test(TcFeeAdjustmentReport::class)->assertForbidden();
    $this->actingAs($teacher)->get('/dashboard')->assertOk()->assertDontSee(route('reports.fees.tc-adjustments'), false);

    $accountant = $this->userWithRole('accountant');
    $this->actingAs($accountant)->get('/reports/fees/tc-adjustments')->assertOk()->assertSee('TC fee adjustments');
    $this->actingAs($accountant)->get('/dashboard')->assertOk()->assertSee(route('reports.fees.tc-adjustments'), false);
});

it('shows the whole session in Payable terms, matching the collection summary', function () {
    // Two students at 40,000 each; Yashvi's 30,000 closed on TC (Kabir's was undone).
    // Payable = fees + late fee - concession - waive off: TC is not taken off
    // it (owner, 2026-12-15); what is left after TC is shown beside it.
    Livewire::test(TcFeeAdjustmentReport::class)
        ->assertViewHas('session', fn (array $s) => $s['payable'] === 80000.0 && $s['adjusted'] === 30000.0
            && $s['after'] === 50000.0 && $s['tc'] === 0.0 && $s['students'] === 1)
        ->assertSee('After TC adjustment')
        ->assertSee('Fees + late fee − concession − waive off.')
        ->assertSee('80,000.00')
        ->assertSee('50,000.00');

    // The same figure as Payable on the Fee collection summary (active students).
    $summary = app(FeeCollectionSummaryService::class)->report($this->session);
    expect($summary['totals']['payable'])->toEqual(80000.0)
        ->and($summary['totals']['tc'])->toEqual(30000.0);
});

it('shows the dues closed on TC on the collection summary in a column of their own, not taken off Payable', function () {
    $report = app(FeeCollectionSummaryService::class)->report($this->session);
    $yashvi = collect($report['rows'])->first(fn ($r) => $r['student']->id === $this->student->id);

    // Owner, 2026-12-15: Payable = fees + late fee - concession - waive off;
    // Balance = Payable - fees and late fee received in the dates.
    expect($yashvi['tc'])->toEqual(30000.0)
        ->and($yashvi['waiver'])->toEqual(0.0)
        ->and($yashvi['concession'])->toEqual(0.0)
        ->and($yashvi['payable'])->toEqual(40000.0)
        ->and($yashvi['paid'])->toEqual(10000.0)
        ->and($yashvi['balance'])->toEqual(30000.0)
        ->and($report['totals']['tc'])->toEqual(30000.0);

    Livewire::test(FeeCollectionSummary::class)
        ->assertSee('Adjusted on TC')
        ->assertSeeHtml('dusk="tc-adjustments-link"')
        ->assertSeeHtml(route('reports.fees.tc-adjustments'));
});
