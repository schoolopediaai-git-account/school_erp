<?php

use App\Livewire\Fees\LateFeeRule;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Fee setup → Late fee → "Remove unpaid late fees" and "Work out late fees
| now" (owner, 2026-11-24: "jis student ka fine paid ho cukha hai wo chorke
| baki sara ... fine hata na hai", and a button to add them again by the
| new rule - also for a school that starts the ERP mid-session).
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

    // ₹10 a day after 5 days' grace, no cap to speak of.
    FeeFineRule::create(['school_id' => $this->school->id, 'mode' => 'PER_DAY', 'grace_days' => 5, 'amount' => 10, 'percent' => 0, 'cap_percent' => 100]);

    $fees = app(FeeStructureService::class);
    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-01');
    $tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 40000, 'fee_plan_id' => $quarterly->id]);

    $nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'IX', 'sequence' => 90]);
    $groups = app(FeeGroupService::class);
    $group = $groups->saveGroup(['name' => 'IX Fee']);
    $groups->setGroupHead($group, (int) $tuition->id, 40000);
    $groups->setClasses($group, [$nine->id]);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aanya', 'last_name' => 'Nigam', 'admission_date' => '2025-04-01']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $nine->id, 'status' => 'ACTIVE',
    ]);
    $groups->assignClasses($this->session, $nine->id);

    $this->calculator = app(FeeCalculationService::class);
    $this->calculator->refresh($this->student, now(), $this->session->id);

    $this->demands = FeeDemand::query()->where('student_id', $this->student->id)->orderBy('due_date')->get();
});

function lateFeeOn(object $test, int $i): float
{
    FeeFineRule::forget();

    return $test->calculator->postedFine($test->demands[$i]->fresh());
}

it('takes off every unpaid late fee, keeps the one paid, and adds none back until asked', function () {
    $firstFine = lateFeeOn($this, 0);
    expect($firstFine)->toBeGreaterThan(0.0)
        ->and(lateFeeOn($this, 1))->toBeGreaterThan(0.0);

    // The first instalment paid in full, its late fee with it.
    app(FeeCollectionService::class)->collect($this->student, 10000 + $firstFine, [
        'on' => '2026-11-18', 'demand_ids' => [$this->demands[0]->id], 'in_order' => false,
    ]);
    expect($this->calculator->finePaidSoFar($this->demands[0]))->toBe($firstFine);

    $screen = Livewire::test(LateFeeRule::class)
        ->assertSeeHtml('dusk="fines-on"')
        ->call('askRemoveFines')
        ->assertSeeHtml('dusk="confirm-remove-fines"')
        // Instalments 2 and 3 are late; the paid one is not counted.
        ->assertSet('removing.lines', 2)
        ->assertSet('removing.students', 1)
        ->call('removeFines')
        ->assertSet('removing', null)
        ->assertDispatched('toast', variant: 'success')
        ->assertSeeHtml('dusk="fines-off"');

    expect(lateFeeOn($this, 0))->toBe($firstFine)
        ->and(lateFeeOn($this, 1))->toBe(0.0)
        ->and(lateFeeOn($this, 2))->toBe(0.0)
        ->and(FeeFineRule::current()->is_active)->toBeFalse();

    // A refresh (Collect fees, the nightly run) adds nothing while stopped.
    $this->travelTo('2026-12-20 10:00:00');
    $this->calculator->refresh($this->student, now(), $this->session->id);
    $quote = collect($this->calculator->quote($this->student, now(), $this->session->id)['lines']);
    expect(lateFeeOn($this, 1))->toBe(0.0)
        ->and($quote->sum('fine'))->toBe(0.0);

    // Work out late fees now: on again, by the rule, for everybody.
    $screen->call('askApplyFines')
        ->assertSeeHtml('dusk="confirm-apply-fines"')
        ->call('applyFines')
        ->assertSet('applying', false)
        ->assertSeeHtml('dusk="fines-on"');

    expect(FeeFineRule::current()->is_active)->toBeTrue()
        ->and(lateFeeOn($this, 1))->toBeGreaterThan(0.0)
        ->and(lateFeeOn($this, 0))->toBe($firstFine);
});

it('takes a waived late fee off with its waiver, so the fee is not let off instead', function () {
    $fine = lateFeeOn($this, 1);
    app(\App\Services\FeeLedgerService::class)->waive($this->demands[1], $fine, FeeCalculationService::FINE_WAIVED.' hardship', now());
    $before = $this->demands[1]->fresh()->balance();

    app(\App\Services\FeeFineResetService::class)->removeUnpaid();

    expect(lateFeeOn($this, 1))->toBe(0.0)
        ->and($this->calculator->fineWaivedSoFar($this->demands[1]->fresh()))->toBe(0.0)
        // Fine and waiver both gone: what is owed is the fee, as before.
        ->and($this->demands[1]->fresh()->balance())->toBe($before);
});
