<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\FeeTcAdjustment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionReportService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\FeeTcAdjustmentService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "TC taken" on Collect fees (owner, 2026-11-19): a student took a TC without
| paying. The ticked dues are closed - owed by nobody, no late fee any more -
| and the record keeps what was assigned at the start and what it came to
| after the TC. Nothing goes to Accounts. Undo brings the dues back.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $feeLedger = app(FeeLedgerService::class);
    $this->tc = app(FeeTcAdjustmentService::class);
    $this->sums = app(FeeCalculationService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Soni', 'category_code' => 'GEN']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
    ]);
    $feeLedger->raiseDemands($feeLedger->assign($this->student, $version), '2026-04-01');

    // The first quarter paid on time; then the student stops paying.
    app(FeeCollectionService::class)->collect($this->student, 10000, ['mode_code' => 'CASH']);
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));

    $this->open = collect($this->sums->sheet($this->student)['lines'])
        ->filter(fn ($l) => $l['balance'] > 0.004)->map(fn ($l) => (int) $l['demand']->id)->values()->all();
});

it('closes the ticked dues and keeps assigned and after-TC figures, posting nothing to Accounts', function () {
    $vouchers = Voucher::query()->withoutGlobalScope('company')->count();
    $before = $this->sums->sheet($this->student);
    $dueFee = collect($before['lines'])->sum(fn ($l) => $l['balance'] - min($l['balance'], (float) ($l['fine_owing'] ?? 0)));

    expect($this->open)->toHaveCount(3);

    $adj = $this->tc->adjust($this->student, $this->open, 'TC taken without paying', $this->admin->id);

    expect($adj->assigned_amount)->toBe('40000.00')
        ->and($adj->paid_amount)->toBe('10000.00')
        ->and((float) $adj->adjusted_fee)->toEqual(round($dueFee, 2))
        ->and((float) $adj->after_tc_amount)->toEqual(round(40000 - $dueFee, 2))
        ->and($adj->lines)->toHaveCount(3);

    expect($this->sums->quote($this->student)['total'])->toEqual(0.0);
    $after = collect($this->sums->sheet($this->student)['lines']);
    expect($after->where('status', 'TC_TAKEN'))->toHaveCount(3)
        ->and($after->sum('balance'))->toEqual(0.0);

    expect(Voucher::query()->withoutGlobalScope('company')->count())->toBe($vouchers);

    // No late fee grows on a closed line.
    $this->travelTo(Carbon::parse('2027-02-15 10:00:00'));
    expect($this->sums->quote($this->student)['total'])->toEqual(0.0);
});

it('refuses a line with nothing left to pay', function () {
    $paid = FeeDemand::query()->where('student_id', $this->student->id)->orderBy('due_date')->firstOrFail();

    expect(fn () => $this->tc->adjust($this->student, [$paid->id], 'TC taken', $this->admin->id))
        ->toThrow(\App\Exceptions\DomainRefusal::class);
    expect(FeeTcAdjustment::query()->count())->toBe(0);
});

it('shows the closed dues on the concession report as Adjusted on TC', function () {
    $this->tc->adjust($this->student, $this->open, 'TC taken without paying', $this->admin->id);

    $report = app(FeeConcessionReportService::class);
    $summary = $report->summary($report->normalise([]));
    $posted = (float) \App\Models\FeeLedgerEntry::query()->where('reference_type', FeeTcAdjustment::LEDGER_REF)->sum('amount');

    expect($summary['TC'])->toEqual(round(-$posted, 2))
        ->and($summary['WAIVER_FEE'])->toEqual(0.0);
});

it('undoes: the dues are owed again and the record stays, marked undone', function () {
    $owed = $this->sums->quote($this->student)['total'];
    $adj = $this->tc->adjust($this->student, $this->open, 'TC taken without paying', $this->admin->id);

    $this->tc->undo($adj, 'Came back to school', $this->admin->id);

    expect($adj->fresh()->isUndone())->toBeTrue()
        ->and($this->tc->standing($this->student))->toBeNull()
        ->and(FeeDemand::query()->whereIn('id', $this->open)->where('status', FeeDemand::OPEN)->count())->toBe(3)
        ->and($this->sums->quote($this->student)['total'])->toEqual($owed);
});

it('takes TC on Collect fees: tick, TC taken, reason, confirm - then Undo', function () {
    $page = Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        ->call('selectAll', true)
        ->call('askTc')
        ->assertSet('tcAsking', true)
        ->assertSee('Fees after TC')
        ->set('tcReason', 'TC taken without paying')
        ->call('confirmTc')
        ->assertSet('tcAsking', false)
        ->assertSet('selected', [])
        ->assertSee('TC taken on');

    expect(FeeTcAdjustment::query()->standing()->count())->toBe(1);

    $page->call('askUndoTc')
        ->set('tcUndoReason', 'Came back to school')
        ->call('confirmUndoTc')
        ->assertDontSee('TC taken on');

    expect(FeeTcAdjustment::query()->standing()->count())->toBe(0);
});

it('keeps TC taken from a role without Adjust fees on TC', function () {
    $this->actingAs($this->userWithRole('accountant'));

    Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        ->call('selectAll', true)
        ->assertDontSeeHtml('dusk="tc-taken"')
        // Refused on the server with a toast (App\Livewire\Attributes\Can): the box never opens.
        ->call('askTc')
        ->assertSet('tcAsking', false)
        ->assertDispatched('toast');
});

it('shows each TC student\'s fee status on Transfer certificates, linked to the TC report and Collect fees', function () {
    app(\App\Services\TransferCertificateService::class)->prepare($this->student, $this->admin);

    // Still owing: a Due link to Collect fees.
    Livewire::test(\App\Livewire\Students\TransferCertificates::class)
        ->assertSee('Fees')
        ->assertSeeHtml(route('fees.collect', ['student' => $this->student->id]))
        ->assertSee('Due');

    // Closed on TC: the amount, linked to the TC report filtered to the student.
    $adj = $this->tc->adjust($this->student, $this->open, 'TC taken without paying', $this->admin->id);

    Livewire::test(\App\Livewire\Students\TransferCertificates::class)
        ->assertSee('Closed on TC')
        ->assertSee(\App\Support\Fees\Money::rupees($adj->adjustedTotal()))
        ->assertSeeHtml(e(route('reports.fees.tc-adjustments', ['search' => $this->student->admission_no])));
});
