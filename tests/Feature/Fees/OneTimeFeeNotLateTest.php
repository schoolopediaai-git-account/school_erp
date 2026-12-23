<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| A fee charged once - CBSE registration, registration, admission: a line of
| a one-time plan - is not an instalment (owner, 2026-11-18: "yea koi
| installment nehi hai, so ismain late fee vi nehi lage ga, yea registration
| fees hai"): it reads as its plan ("One time"), is never late or overdue, and never takes a
| late fee - while the quarterly tuition beside it still does.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));
    $this->travelTo('2026-11-18 10:00:00');

    // A late fee of ₹10 a day after 5 days' grace.
    FeeFineRule::create(['school_id' => $this->school->id, 'mode' => 'PER_DAY', 'grace_days' => 5, 'amount' => 10, 'percent' => 0, 'cap_percent' => 100]);

    $fees = app(FeeStructureService::class);
    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-01');
    $once = $fees->savePlan(['code' => 'ONE', 'name' => 'One time', 'cycle' => FeePlan::ONE_TIME]);
    $fees->generateInstalments($once, $this->session, '2026-04-01');

    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 40000, 'fee_plan_id' => $quarterly->id]);
    $this->cbse = $fees->saveHead(['code' => 'CBSE', 'name' => 'CBSE Registration Fee', 'kind_code' => 'OTHER', 'amount' => 350, 'fee_plan_id' => $once->id]);

    $nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'IX', 'sequence' => 90]);
    $groups = app(FeeGroupService::class);
    $group = $groups->saveGroup(['name' => 'IX Fee']);
    $groups->setGroupHead($group, (int) $this->tuition->id, 40000);
    $groups->setGroupHead($group, (int) $this->cbse->id, 350);
    $groups->setClasses($group, [$nine->id]);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aanya', 'last_name' => 'Nigam', 'admission_date' => '2025-04-01']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $nine->id, 'status' => 'ACTIVE',
    ]);
    $groups->assignClasses($this->session, $nine->id);

    $this->calculator = app(FeeCalculationService::class);
});

function oneTimeLine(object $test, string $head): array
{
    $lines = $test->calculator->quote($test->student, '2026-11-18', $test->session->id)['lines'];

    return collect($lines)->first(fn (array $l) => $l['head'] === $head && ($head !== 'Tuition Fee' || (int) $l['instalment'] === 1));
}

it('shows a one-time fee as One-time, never late, with no late fee - the tuition beside it stays late', function () {
    $cbse = oneTimeLine($this, 'CBSE Registration Fee');
    $tuition = oneTimeLine($this, 'Tuition Fee');

    expect($cbse['label'])->toBe('One time')
        ->and($cbse['days_overdue'])->toBe(0)
        ->and($cbse['fine'])->toBe(0.0)
        ->and($cbse['balance'])->toBe(350.0);

    expect($tuition['label'])->toBe('Instalment 1')
        ->and($tuition['days_overdue'])->toBeGreaterThan(0)
        ->and($tuition['fine'])->toBeGreaterThan(0.0);

    // The fee sheet (Collect fees, the student's fees): Due, not Overdue.
    $sheet = collect($this->calculator->sheet($this->student, '2026-11-18', $this->session->id)['lines']);
    expect($sheet->firstWhere('head', 'CBSE Registration Fee'))->toMatchArray(['status' => 'DUE', 'days_overdue' => 0, 'label' => 'One time'])
        ->and($sheet->first(fn ($l) => $l['head'] === 'Tuition Fee' && (int) $l['instalment'] === 1)['status'])->toBe('OVERDUE');
});

it('adds the late fee to a one-time fee when the school ticks it on Fee setup', function () {
    \Livewire\Livewire::test(\App\Livewire\Fees\LateFeeRule::class)
        ->assertSet('fine.one_time', false)
        ->assertSeeHtml('dusk="fine-one-time"')
        // The due dates below: the one-time row reads No late fee until ticked.
        ->assertSeeHtml('dusk="fine-calendar-one-time-none"')
        ->set('fine.one_time', true)
        ->assertDontSeeHtml('dusk="fine-calendar-one-time-none"')
        ->call('saveFineRule')
        ->assertHasNoErrors();

    expect(FeeFineRule::query()->value('fine_on_one_time'))->toBeTruthy();
    FeeFineRule::forget();

    $cbse = oneTimeLine($this, 'CBSE Registration Fee');
    // Due 1 April + 5 days' grace: late from 7 April, ₹10 a day - capped at the fee.
    expect($cbse['label'])->toBe('One time')
        ->and($cbse['days_overdue'])->toBeGreaterThan(0)
        ->and($cbse['fine'])->toBe(350.0);

    // No late fee at all: the tick is dropped with it.
    \Livewire\Livewire::test(\App\Livewire\Fees\LateFeeRule::class)
        ->assertSet('fine.one_time', true)
        ->set('fine.mode', 'NONE')
        ->assertDontSeeHtml('dusk="fine-one-time"')
        ->call('saveFineRule');
    expect(FeeFineRule::query()->value('fine_on_one_time'))->toBeFalsy();
});

it('takes back a late fee posted on a one-time fee before, on the next refresh', function () {
    $demand = FeeDemand::query()->where('student_id', $this->student->id)->where('fee_head_id', $this->cbse->id)->sole();
    // As the nightly run posted it before 2026-11-18.
    app(FeeLedgerService::class)->fine($demand, 2000, '2026-11-01', 'Late fee');

    $this->calculator->refresh($this->student, '2026-11-18', $this->session->id);

    $standing = (float) FeeLedgerEntry::query()->where('fee_demand_id', $demand->id)
        ->where('type', FeeLedgerEntry::FINE)->whereDoesntHave('reversedBy')->sum('amount');
    $reversed = FeeLedgerEntry::query()->where('fee_demand_id', $demand->id)->where('type', FeeLedgerEntry::REVERSAL)->exists();

    expect($reversed || $standing === 0.0)->toBeTrue()
        ->and(oneTimeLine($this, 'CBSE Registration Fee'))->toMatchArray(['fine' => 0.0, 'balance' => 350.0]);
});

it('names a paid one-time fee One time on the student\'s fee record and the receipt, never Instalment 1', function () {
    $demand = FeeDemand::query()->where('student_id', $this->student->id)->where('fee_head_id', $this->cbse->id)->sole();
    $receipt = app(\App\Services\FeeCollectionService::class)->collect($this->student, 350, ['on' => '2026-11-18', 'demand_ids' => [$demand->id], 'in_order' => false]);

    // Known by its plan instalment's id, not by its name.
    expect($demand->fresh()->isOneTimeFee())->toBeTrue();

    \Livewire\Livewire::test(\App\Livewire\Fees\StudentLedger::class, ['student' => $this->student])
        ->assertSee('CBSE Registration Fee — One time')
        ->assertDontSee('CBSE Registration Fee — Instalment 1');

    $html = view('pdf.fee-receipt', [
        'receipt' => $receipt->fresh(['lines.demand', 'student', 'mode', 'bank', 'depositAccount']),
        'school' => $this->school,
        'letterhead' => [],
    ])->render();

    expect($html)->toMatch('/CBSE Registration Fee\s*— One time/')
        ->not->toContain('instalment 1');
});
