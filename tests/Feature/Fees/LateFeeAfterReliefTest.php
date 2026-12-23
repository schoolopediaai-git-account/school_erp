<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| A fee waived is not owed, so it is never late (owner, 2026-11-24): the late
| fee is worked out on the fee unpaid after waivers, and a line whose fee is
| cleared with a waiver or concession drops its unpaid late fee - the part
| paid stays. A fee cleared by payments alone keeps its late fee owing.
|
| Fixture as LateFeeKeptWhenPaidTest: Tuition 10,000 a quarter from 20 Apr
| with 60 days' grace, ₹10 a day late fee.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-05-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->where('is_current', true)->firstOrFail();
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 60);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'TRN', 'amount' => 8000],
    ]);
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

    $this->q1 = FeeDemand::query()->where('student_id', $this->student->id)
        ->where('fee_head_id', $this->tuition->id)->where('instalment_seq', 1)->where('split_part', 0)->firstOrFail();
});

if (! function_exists('lfrFine')) {
    function lfrFine(): float
    {
        return app(FeeCalculationService::class)->postedFine(test()->q1->fresh());
    }
}

it('takes the unpaid late fee off a line cleared with a fee waiver', function () {
    $calc = app(FeeCalculationService::class);

    $calc->refresh($this->student->fresh(), '2026-06-29');
    expect(lfrFine())->toBeGreaterThan(0.0);

    app(FeeCollectionService::class)->collect($this->student->fresh(), 6000, [
        'demand_ids' => [$this->q1->id], 'mode_code' => 'CASH', 'on' => '2026-06-29',
    ]);
    app(FeeLedgerService::class)->waive($this->q1->fresh(), 4000, 'Chairman', Carbon::parse('2026-06-30'));

    // Read before refresh: nothing owed on the line.
    $line = collect($calc->sheet($this->student->fresh(), '2026-08-10')['lines'])
        ->first(fn (array $l) => (int) $l['demand']->id === $this->q1->id);
    expect($line['fine'])->toBe(0.0)->and($line['balance'])->toBe(0.0);

    // And the ledger follows on refresh: no late fee, no credit.
    $calc->refresh($this->student->fresh(), '2026-08-10');
    expect(lfrFine())->toBe(0.0)
        ->and(round((float) FeeLedgerEntry::query()->where('fee_demand_id', $this->q1->id)->sum('amount'), 2))->toBe(0.0);
});

it('never charges a late fee on a fee waived in full', function () {
    app(FeeLedgerService::class)->waive($this->q1->fresh(), 10000, 'Chairman', Carbon::parse('2026-05-10'));

    app(FeeCalculationService::class)->refresh($this->student->fresh(), '2026-08-10');

    expect(lfrFine())->toBe(0.0);
});

it('keeps the late fee owing on a fee cleared by payments alone', function () {
    $calc = app(FeeCalculationService::class);

    $calc->refresh($this->student->fresh(), '2026-06-29');
    $fine = lfrFine();

    app(FeeCollectionService::class)->collect($this->student->fresh(), 10000, [
        'demand_ids' => [$this->q1->id], 'mode_code' => 'CASH', 'on' => '2026-06-29',
    ]);
    $calc->refresh($this->student->fresh(), '2026-08-10');

    expect(lfrFine())->toBe($fine);
});
