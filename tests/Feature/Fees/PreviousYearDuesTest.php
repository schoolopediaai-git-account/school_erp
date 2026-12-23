<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\PreviousYearDuesService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| Previous year pending fees (owner, 2026-10-24): what a student did not pay
| last year becomes one line on this year's fees, collected at Collect fees
| like any other. Bringing last year's unpaid lines forward closes them there
| (CARRIED, a carry_forward entry) so the money is owed once, not twice;
| removing the new line while it is unpaid opens them again.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-24 10:00:00'));
    $this->setUpAccounts();

    $this->current = AcademicSession::query()->where('name', '2026-27')->firstOrFail();
    $this->previous = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    $this->context = app(SchoolContext::class);
    $this->service = app(PreviousYearDuesService::class);
    $this->calculator = app(FeeCalculationService::class);
    $this->counter = app(FeeCollectionService::class);
    $this->feeLedger = app(FeeLedgerService::class);

    $fees = app(FeeStructureService::class);
    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->previous, '2025-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2025-04-01', $this->previous);
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 20000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Yashvi', 'last_name' => 'Lalwani', 'category_code' => 'GEN']);

    foreach ([$this->previous, $this->current] as $session) {
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $session->id,
            'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
        ]);
    }

    // Last year: billed ₹20,000 in four quarters, ₹6,000 paid.
    $this->context->useSession($this->previous);
    $assignment = $this->feeLedger->assign($this->student, $version);
    $this->feeLedger->raiseDemands($assignment, '2025-04-01');
    $this->oldReceipt = $this->counter->collect($this->student, 6000, ['mode_code' => 'CASH', 'on' => '2025-05-01']);
    $this->context->useSession($this->current);

    $this->oldOwed = fn (): float => $this->calculator->quote($this->student, today(), $this->previous->id)['total'];

    $this->addCarried = function (array $extra = []): int {
        $suggestion = $this->service->suggestion($this->student);

        return $this->service->add($this->student, [
            'amount' => $suggestion['amount'], 'for_year' => '2025-26', 'carry' => true, ...$extra,
        ], $this->admin->id);
    };
});

// ------------------------------------------------------------- suggestion

it('suggests the previous session and what is still owed there', function () {
    $owed = ($this->oldOwed)();
    $suggestion = $this->service->suggestion($this->student);

    expect($owed)->toBeGreaterThan(14000.0)
        ->and($suggestion['session_id'])->toBe($this->previous->id)
        ->and($suggestion['session_name'])->toBe('2025-26')
        ->and($suggestion['amount'])->toBe(number_format($owed, 2, '.', ''))
        // The first quarter is paid in full; the other three still owe.
        ->and($suggestion['demand_ids'])->toHaveCount(3);
});

it('suggests nothing when there is no earlier session, or nothing is owed in it', function () {
    $empty = ['session_id' => null, 'session_name' => null, 'amount' => '0.00', 'demand_ids' => []];

    $this->context->useSession($this->previous);
    expect($this->service->suggestion($this->student))->toBe($empty);

    $this->counter->collect($this->student, ($this->oldOwed)(), ['mode_code' => 'CASH']);
    $this->context->useSession($this->current);

    expect($this->service->suggestion($this->student))->toBe($empty);
});

// -------------------------------------------------------- bringing forward

it('brings last year forward: one line this year, the old lines closed as carried', function () {
    $owed = ($this->oldOwed)();
    $demandId = ($this->addCarried)(['note' => 'Father will pay in two parts']);

    $line = FeeDemand::query()->findOrFail($demandId);
    $head = FeeHead::query()->findOrFail($line->fee_head_id);
    $row = FeePreviousYearDue::query()->where('fee_demand_id', $demandId)->firstOrFail();

    expect($line->academic_session_id)->toBe($this->current->id)
        ->and($line->isOneOff())->toBeTrue()
        ->and($line->status)->toBe(FeeDemand::OPEN)
        ->and((float) $line->gross_amount)->toBe($owed)
        ->and($line->due_date->toDateString())->toBe('2026-10-24')
        ->and($head->system_key)->toBe('previous_year_dues')
        ->and($head->code)->toBe('PREV_DUES')
        ->and($row->for_year)->toBe('2025-26')
        ->and($row->from_session_id)->toBe($this->previous->id)
        ->and((float) $row->carried_amount)->toBe($owed)
        ->and($row->note)->toBe('Father will pay in two parts');

    // Owed once: this year, not last year as well.
    $old = FeeDemand::query()->where('academic_session_id', $this->previous->id)->get();
    expect($old->every(fn (FeeDemand $d) => $d->status === FeeDemand::CARRIED || $d->balance() <= 0.004))->toBeTrue()
        ->and(round($old->sum(fn (FeeDemand $d) => $d->balance()), 2))->toEqual(0.0)
        ->and($old->where('status', FeeDemand::CARRIED))->toHaveCount(3)
        ->and(($this->oldOwed)())->toEqual(0.0)
        ->and($this->calculator->quote($this->student, today())['total'])->toEqual($owed);

    // Each carry entry names the line it went to.
    $carries = FeeLedgerEntry::query()->ofType(FeeLedgerEntry::CARRY_FORWARD)->get();
    expect($carries)->not->toBeEmpty()
        ->and($carries->every(fn (FeeLedgerEntry $e) => $e->reference_type === 'previous_year_due' && $e->reference_id === $row->id && (float) $e->amount < 0 && $e->academic_session_id === $this->previous->id))->toBeTrue()
        ->and(round(-(float) $carries->sum('amount'), 2))->toEqual($owed);

    // Last year's receipt and its payment are untouched.
    expect($this->oldReceipt->fresh()->cancelled_at)->toBeNull()
        ->and((float) FeeLedgerEntry::query()->ofType(FeeLedgerEntry::PAYMENT)->where('academic_session_id', $this->previous->id)->sum('amount'))->toEqual(-6000.0);

    expect(ActivityLog::query()->where('action', 'fee.previous_dues.added')->first()?->summary)
        ->toContain('2025-26')->toContain('Yashvi');
});

it('carries exactly what the suggestion showed, after a waiver cleared a late line', function () {
    // Last year's late fees are posted, then the last quarter's fee is waived
    // straight on the ledger: its unpaid late fee is owed by nobody any more.
    $this->calculator->refresh($this->student, today(), $this->previous->id);
    $q4 = FeeDemand::query()->where('academic_session_id', $this->previous->id)->where('instalment_seq', 4)->firstOrFail();
    expect($this->calculator->postedFine($q4))->toBeGreaterThan(0.0);
    $this->feeLedger->waive($q4, 5000, 'Chairman', today());

    $suggestion = $this->service->suggestion($this->student);
    $demandId = ($this->addCarried)();

    // One figure: what the clerk was shown is what was brought forward (owner, 2026-11-24).
    expect((float) FeePreviousYearDue::query()->where('fee_demand_id', $demandId)->value('carried_amount'))->toBe((float) $suggestion['amount'])
        ->and($this->calculator->postedFine($q4->fresh()))->toEqual(0.0)
        ->and($q4->fresh()->balance())->toEqual(0.0);
});

it('shows carried lines as owing nothing on last year’s sheet, dues and defaulters', function () {
    $dues = app(FeeReportService::class);
    expect($dues->dues([], today(), $this->previous->id))->toHaveCount(1);

    ($this->addCarried)();

    $sheet = $this->calculator->sheet($this->student, today(), $this->previous->id);
    $carried = collect($sheet['lines'])->where('status', 'CARRIED');

    expect($carried)->not->toBeEmpty()
        ->and($carried->every(fn (array $l) => $l['balance'] === 0.0 && $l['carried'] > 0))->toBeTrue()
        ->and($sheet['totals']['balance'])->toEqual(0.0)
        ->and($sheet['totals']['paid'])->toEqual(6000.0)
        ->and($dues->dues([], today(), $this->previous->id))->toHaveCount(0)
        ->and($dues->defaulters([], today(), $this->previous->id))->toHaveCount(0)
        // This year's dues list has it.
        ->and($dues->dues([], today(), $this->current->id))->toHaveCount(1);
});

it('charges no late fee on a carried line, nor on the new one', function () {
    $demandId = ($this->addCarried)();

    $carriedIds = FeeDemand::query()->where('status', FeeDemand::CARRIED)->pluck('id');
    $fines = fn () => FeeLedgerEntry::query()->whereIn('fee_demand_id', [...$carriedIds, $demandId])->ofType(FeeLedgerEntry::FINE)->count();
    $before = $fines();

    $this->travelTo(Carbon::parse('2027-01-15 10:00:00'));
    $this->calculator->refresh($this->student, today(), $this->previous->id);
    $now = $this->calculator->refresh($this->student, today(), $this->current->id);

    expect($fines())->toBe($before)
        ->and($now['fine'])->toEqual(0.0)
        ->and($this->calculator->dueFine(FeeDemand::query()->findOrFail($demandId)))->toEqual(0.0);

    foreach (FeeDemand::query()->where('academic_session_id', $this->previous->id)->get() as $old) {
        expect($this->calculator->dueFine($old))->toEqual(0.0);
    }
});

it('adds a year from before this system without carrying anything', function () {
    $demandId = $this->service->add($this->student, ['amount' => '2,500', 'for_year' => '2024-25', 'carry' => false], $this->admin->id);

    $row = FeePreviousYearDue::query()->where('fee_demand_id', $demandId)->firstOrFail();

    expect($row->from_session_id)->toBeNull()
        ->and((float) $row->amount)->toBe(2500.0)
        ->and((float) $row->carried_amount)->toBe(0.0)
        ->and(FeeLedgerEntry::query()->ofType(FeeLedgerEntry::CARRY_FORWARD)->count())->toBe(0)
        // Last year still owes what it owed.
        ->and(($this->oldOwed)())->toBeGreaterThan(14000.0)
        ->and($this->service->lines($this->student))->toHaveCount(1)
        ->and($this->service->lines($this->student)[0])->toMatchArray([
            'id' => $demandId, 'for_year' => '2024-25', 'label' => 'Previous year pending fees (2024-25)',
            'amount' => '2500.00', 'carried' => '0.00', 'paid' => '0.00', 'outstanding' => '2500.00', 'removable' => true,
        ]);
});

// ---------------------------------------------------------------- refusals

it('refuses an amount of nothing, a negative or a word', function (mixed $amount) {
    expect(fn () => $this->service->add($this->student, ['amount' => $amount, 'for_year' => '2024-25'], $this->admin->id))
        ->toThrow(DomainRefusal::class);

    expect(FeePreviousYearDue::query()->count())->toBe(0);
})->with([['0'], ['0.00'], ['-500'], ['abc'], [''], [null], ['12.345']]);

it('refuses a line with no year', function () {
    try {
        $this->service->add($this->student, ['amount' => '500', 'for_year' => '  '], $this->admin->id);
        $this->fail('Expected a refusal.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('for_year');
    }
});

it('refuses a second line for the same year while the first still owes', function () {
    ($this->addCarried)();

    try {
        $this->service->add($this->student, ['amount' => '500', 'for_year' => ' 2025-26 ', 'carry' => false], $this->admin->id);
        $this->fail('Expected a refusal.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('for_year');
    }

    expect(FeePreviousYearDue::query()->count())->toBe(1);
});

it('refuses to bring forward when nothing is owed, or there is no earlier year', function () {
    $this->context->useSession($this->previous);
    expect(fn () => $this->service->add($this->student, ['amount' => '500', 'for_year' => '2024-25', 'carry' => true], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'no earlier year');

    $this->counter->collect($this->student, ($this->oldOwed)(), ['mode_code' => 'CASH']);
    $this->context->useSession($this->current);

    expect(fn () => $this->service->add($this->student, ['amount' => '500', 'for_year' => '2025-26', 'carry' => true], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'Nothing is owed for 2025-26');

    expect(FeePreviousYearDue::query()->count())->toBe(0)
        ->and(FeeDemand::query()->where('academic_session_id', $this->current->id)->count())->toBe(0);
});

it('refuses to bring the same lines forward twice', function () {
    ($this->addCarried)();

    expect(fn () => $this->service->add($this->student, ['amount' => '500', 'for_year' => 'Old dues', 'carry' => true], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'Nothing is owed');
});

it('keeps last year’s carried lines from being cancelled from under the new line', function () {
    ($this->addCarried)();

    $assignment = FeeDemand::query()->where('academic_session_id', $this->previous->id)->firstOrFail()->assignment;

    expect(fn () => $this->feeLedger->cancelAssignment($assignment, 'Wrong price list'))
        ->toThrow(DomainRefusal::class, 'Previous year pending fees');
});

// --------------------------------------------------- collecting, removing

it('collects the line on the normal Collect fees flow, with a fee receipt', function () {
    $demandId = ($this->addCarried)();
    $amount = (float) FeeDemand::query()->findOrFail($demandId)->gross_amount;

    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH', 'demand_ids' => [$demandId]]);

    expect($receipt)->toBeInstanceOf(FeeReceipt::class)
        ->and($receipt->academic_session_id)->toBe($this->current->id)
        ->and($receipt->lines->pluck('fee_demand_id')->all())->toBe([$demandId])
        ->and((float) $receipt->fine_amount)->toEqual(0.0)
        ->and($this->service->lines($this->student)[0])->toMatchArray([
            'paid' => '5000.00', 'outstanding' => number_format($amount - 5000, 2, '.', ''), 'removable' => false,
        ]);
});

it('will not remove a line once anything is paid on it', function () {
    $demandId = ($this->addCarried)();
    $this->counter->collect($this->student, 1000, ['mode_code' => 'CASH', 'demand_ids' => [$demandId]]);

    expect(fn () => $this->service->remove($demandId, 'Added by mistake', $this->admin->id))
        ->toThrow(DomainRefusal::class, 'already been paid');

    expect(FeeDemand::query()->findOrFail($demandId)->status)->toBe(FeeDemand::OPEN)
        ->and(FeeDemand::query()->where('academic_session_id', $this->previous->id)->where('status', FeeDemand::CARRIED)->count())->toBeGreaterThan(0);
});

it('removes an unpaid line and puts last year back as it was', function () {
    $before = ($this->oldOwed)();
    $demandId = ($this->addCarried)();

    $this->service->remove($demandId, 'Parent paid at the old office', $this->admin->id);

    $row = FeePreviousYearDue::query()->where('fee_demand_id', $demandId)->firstOrFail();

    expect(FeeDemand::query()->findOrFail($demandId)->status)->toBe(FeeDemand::CANCELLED)
        ->and($this->calculator->quote($this->student, today())['total'])->toEqual(0.0)
        ->and(FeeDemand::query()->where('academic_session_id', $this->previous->id)->where('status', FeeDemand::CARRIED)->count())->toBe(0)
        ->and(($this->oldOwed)())->toEqual($before)
        ->and($row->removed_at)->not->toBeNull()
        ->and($row->removed_by)->toBe($this->admin->id)
        ->and($row->removed_reason)->toBe('Parent paid at the old office')
        ->and($this->service->lines($this->student))->toBe([])
        // Every carry entry stands reversed, nothing deleted.
        ->and(FeeLedgerEntry::query()->ofType(FeeLedgerEntry::CARRY_FORWARD)->whereDoesntHave('reversedBy')->count())->toBe(0)
        ->and(FeeLedgerEntry::query()->ofType(FeeLedgerEntry::CARRY_FORWARD)->count())->toBeGreaterThan(0)
        ->and(ActivityLog::query()->where('action', 'fee.previous_dues.removed')->first()?->summary)->toContain('Parent paid at the old office');

    // Removing twice does nothing more; the year can be added again.
    $this->service->remove($demandId, 'Again', $this->admin->id);
    $again = ($this->addCarried)();
    expect((float) FeeDemand::query()->findOrFail($again)->gross_amount)->toEqual($before);

    // An opened-again old line takes a late fee again, as it did before.
    $this->service->remove($again, 'Testing', $this->admin->id);
    $this->travelTo(Carbon::parse('2027-01-15 10:00:00'));
    $old = FeeDemand::query()->where('academic_session_id', $this->previous->id)->open()->get()->first(fn (FeeDemand $d) => $d->balance() > 0);
    expect($this->calculator->dueFine($old))->toBeGreaterThan(0.0);
});

it('refuses to remove without a reason, or a line that is not one of these', function () {
    $demandId = ($this->addCarried)();

    expect(fn () => $this->service->remove($demandId, '  ', $this->admin->id))->toThrow(DomainRefusal::class);

    $tuition = FeeDemand::query()->where('academic_session_id', $this->previous->id)->value('id');
    expect(fn () => $this->service->remove((int) $tuition, 'Wrong', $this->admin->id))
        ->toThrow(DomainRefusal::class, 'not a previous year pending fees line');
});

// ---------------------------------------------------------------- schools

it('keeps each school to its own lines', function () {
    $demandId = ($this->addCarried)();

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $session = AcademicSession::create(['school_id' => $other->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
    (function () use ($other, $session) {
        $this->school = $other;
        $this->session = $session;
        $this->sessionResolved = true;
    })->call($this->context);
    app(LookupCatalogue::class)->forget();

    expect(FeePreviousYearDue::query()->count())->toBe(0)
        ->and($this->service->previousSession())->toBeNull()
        ->and($this->service->lines($this->student))->toBe([])
        // A student of the first school cannot be given a line from here.
        ->and(fn () => $this->service->add($this->student, ['amount' => '500', 'for_year' => '2024-25'], $this->admin->id))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->remove($demandId, 'Wrong', $this->admin->id))->toThrow(DomainRefusal::class);
});

// --------------------------------------------------------------- abilities

it('gives adding and removing to the admin, the principal and the accountant', function () {
    foreach (['admin', 'principal', 'accountant'] as $role) {
        expect(Abilities::defaults($role))->toContain('fees.previous_dues');
    }

    foreach (['clerk', 'teacher', 'receptionist', 'parent'] as $role) {
        expect(Abilities::defaults($role))->not->toContain('fees.previous_dues');
    }

    expect(Abilities::all())->toContain('fees.previous_dues');
});
