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
| A late fee paid with its instalment stays paid (owner, 2026-10-24). The
| late fee is worked out on the fee still unpaid, so once the fee is paid the
| rule says 0 - and refresh() used to read that as "the school lowered its
| late fee" and reversed the ₹200 that had been paid, leaving the line -₹200
| on the next collect. A line still owing its fee is still re-charged when
| the school really lowers its late fee.
|
| The fixture: Class V, quarterly from 20 Apr 2026 with 60 days' grace,
| Tuition 40,000 a year (10,000 a quarter) and Transport 8,000 (2,000 a
| quarter); late fee ₹10 a day after the grace, no cap.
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

if (! function_exists('lfkLine')) {
    /** Tuition Instalment 1's standing: fee, late fee charged, paid, balance. */
    function lfkLine(): array
    {
        $calc = app(FeeCalculationService::class);
        $demand = test()->q1->fresh();
        $balance = (float) FeeLedgerEntry::query()->where('fee_demand_id', $demand->id)->sum('amount');

        return ['fine' => $calc->postedFine($demand), 'paid' => $calc->paidSoFar($demand), 'balance' => round($balance, 2)];
    }
}

it('keeps a late fee paid with its instalment, on the next collect and overnight', function () {
    $calc = app(FeeCalculationService::class);
    $collect = app(FeeCollectionService::class);

    // 29 June: Tuition 1 is 10 days past its grace; the late fee is posted
    // and the whole of it - fee and late fee - is paid.
    $calc->refresh($this->student->fresh(), '2026-06-29');
    $fine = lfkLine()['fine'];
    expect($fine)->toBeGreaterThan(0.0);

    $collect->collect($this->student->fresh(), 10000 + $fine, [
        'demand_ids' => [$this->q1->id], 'mode_code' => 'CASH', 'on' => '2026-06-29',
    ]);
    expect(lfkLine())->toBe(['fine' => $fine, 'paid' => 10000 + $fine, 'balance' => 0.0]);

    // August: another payment (Transport 1), and the nightly accrual.
    $transport = FeeDemand::query()->where('student_id', $this->student->id)
        ->where('fee_head_id', '!=', $this->tuition->id)->where('instalment_seq', 1)->where('split_part', 0)->firstOrFail();
    $owed = collect($calc->quote($this->student->fresh(), '2026-08-10')['lines'])
        ->first(fn (array $l) => (int) $l['demand']->id === $transport->id)['balance'];
    $collect->collect($this->student->fresh(), $owed, ['demand_ids' => [$transport->id], 'mode_code' => 'CASH', 'on' => '2026-08-10']);
    $calc->refresh($this->student->fresh(), '2026-08-11');

    // The late fee stays charged and paid; nothing is reversed, no credit.
    expect(lfkLine())->toBe(['fine' => $fine, 'paid' => 10000 + $fine, 'balance' => 0.0])
        ->and(FeeLedgerEntry::query()->where('fee_demand_id', $this->q1->id)->whereNotNull('reversal_of_id')->count())->toBe(0);
});

it('still charges a lower late fee on a line whose fee is unpaid when the school lowers it', function () {
    $calc = app(FeeCalculationService::class);

    $calc->refresh($this->student->fresh(), '2026-06-29');
    $before = lfkLine()['fine'];

    // Saved the way Fee setup saves it, so the remembered rule is forgotten.
    FeeFineRule::query()->firstOrFail()->update(['amount' => 5]);
    $calc->refresh($this->student->fresh(), '2026-06-29');

    expect(lfkLine()['fine'])->toBe(round($before / 2, 2))
        ->and(lfkLine()['paid'])->toBe(0.0);
});
