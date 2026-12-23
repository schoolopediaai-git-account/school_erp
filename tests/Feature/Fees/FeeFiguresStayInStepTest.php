<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeAccrualService;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeCounterConcessionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| Every fee figure is the same on every page right after a change (owner,
| 2026-11-24): the pages add up the ledger, so a waiver, a counter
| concession or a cancelled receipt must post its effect on the late fee at
| once, and the nightly run must reach every session still owing.
|
| Fixture as LateFeeAfterReliefTest: Tuition 10,000 a quarter from 20 Apr
| with 60 days' grace, ₹10 a day late fee.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-08-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->where('is_current', true)->firstOrFail();
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 60);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    FeeFineRule::query()->create(['mode' => 'PER_DAY', 'amount' => 10, 'percent' => 0, 'cap_percent' => null, 'grace_days' => 0]);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Rahul', 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
    ]);

    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');
    $this->version = $version;
    $this->five = $five;

    $this->q1 = FeeDemand::query()->where('student_id', $this->student->id)
        ->where('fee_head_id', $this->tuition->id)->where('instalment_seq', 1)->firstOrFail();
});

if (! function_exists('fsFine')) {
    function fsFine(): float
    {
        return app(FeeCalculationService::class)->postedFine(test()->q1->fresh());
    }

    function fsLedger(): float
    {
        return round((float) FeeLedgerEntry::query()->where('fee_demand_id', test()->q1->id)->sum('amount'), 2);
    }

    /** What Collect fees asks for on the first quarter, 0 when it is not listed. */
    function fsQuote(): float
    {
        $line = collect(app(FeeCalculationService::class)->quote(test()->student->fresh(), now())['lines'])
            ->first(fn (array $l) => (int) $l['demand']->id === (int) test()->q1->id);

        return $line === null ? 0.0 : (float) $line['balance'];
    }
}

it('posts the late fee cut at once when a counter waiver clears the fee', function () {
    app(FeeCalculationService::class)->refresh($this->student->fresh(), now());
    expect(fsFine())->toBeGreaterThan(0.0);

    app(FeeCollectionService::class)->waiveOff($this->student->fresh(), 10000, 'Chairman', now(), [$this->q1->id]);

    // No nightly run: the ledger already reads what the counter does.
    expect(fsFine())->toBe(0.0)
        ->and(fsLedger())->toBe(0.0)
        ->and(fsQuote())->toBe(0.0);
});

it('posts the late fee cut at once when a counter concession clears the fee', function () {
    app(FeeCalculationService::class)->refresh($this->student->fresh(), now());
    expect(fsFine())->toBeGreaterThan(0.0);

    app(FeeCounterConcessionService::class)->give($this->student->fresh(), FeeCounterConcessionService::AMOUNT, 10000, 'Staff ward', [$this->q1->id]);

    expect(fsFine())->toBe(0.0)
        ->and(fsLedger())->toBe(0.0)
        ->and(fsQuote())->toBe(0.0);
});

it('brings the late fee up to today when a receipt is cancelled', function () {
    $this->travelTo(Carbon::parse('2026-08-09 10:00:00'));
    $receipt = app(FeeCollectionService::class)->collect($this->student->fresh(), 10000, [
        'demand_ids' => [$this->q1->id], 'mode_code' => 'CASH', 'on' => '2026-08-09',
    ]);
    $before = fsFine();

    $this->travelTo(Carbon::parse('2026-08-10 10:00:00'));
    app(FeeCollectionService::class)->cancel($receipt->fresh(), 'Wrong student');

    // A day more late fee is posted now, and the ledger matches the counter.
    expect(fsFine())->toBe(round($before + 10, 2))
        ->and(fsLedger())->toBe(fsQuote());
});

it('accrues every session that still owes, not only the current one', function () {
    $this->session->update(['is_current' => false]);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => true,
    ]);

    $this->artisan('fees:accrue', ['--on' => '2026-08-10'])->assertSuccessful();

    expect(fsFine())->toBeGreaterThan(0.0);
});

it('counts a student whose late fee went down, not only up', function () {
    app(FeeCalculationService::class)->refresh($this->student->fresh(), now());
    expect(fsFine())->toBeGreaterThan(0.0);

    // Posted straight to the ledger, with nothing worked out after it.
    app(FeeLedgerService::class)->waive($this->q1->fresh(), 10000, 'Chairman', now());

    $this->artisan('fees:accrue', ['--on' => '2026-08-10', '--session' => $this->session->id])
        ->expectsOutputToContain('across 1 students')
        ->assertSuccessful();

    expect(fsFine())->toBe(0.0);
});

it('accrues in steps that pick up where the last one stopped', function () {
    $second = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Verma', 'category_code' => 'GEN',
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $second->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE',
    ]);
    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assign($second, $this->version), '2026-04-01');

    $accrual = app(FeeAccrualService::class);
    $cursor = $accrual->start('2026-08-10', $this->session->id);

    // A step with no time left still does one student, then stops.
    $cursor = $accrual->step($cursor, 0);
    expect($accrual->finished($cursor))->toBeFalse()
        ->and($cursor['done'])->toBe(1)
        ->and(fsFine())->toBeGreaterThan(0.0);

    $cursor = $accrual->step($cursor, 0);
    $cursor = $accrual->step($cursor, 0);
    expect($accrual->finished($cursor))->toBeTrue()
        ->and($cursor['done'])->toBe(2)
        ->and($accrual->summary($cursor)[0])->toContain('across 2 students');
});

it('leaves a student whose fee rows are locked for the next run, and carries on', function () {
    $this->mock(FeeCalculationService::class, function ($mock) {
        $mock->shouldReceive('refresh')->andThrow(
            new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'),
        );
    });

    $this->artisan('fees:accrue', ['--on' => '2026-08-10', '--session' => $this->session->id])
        ->expectsOutputToContain('1 student(s) were busy with other fee work')
        ->assertSuccessful();
});
