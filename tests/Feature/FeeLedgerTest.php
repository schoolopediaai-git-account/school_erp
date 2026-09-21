<?php

use App\Events\FeeDemandsRaised;
use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeStructureVersion;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Event;

/*
| Demands and the append-only ledger (M08-03, M08-04). Designed in
| docs/design/fees-module.md. Positive means the student owes more, and a
| balance is always a SUM.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);

    $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission', 'kind_code' => 'ADMISSION']);

    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    // Admitted at the start of this session, so the admission fee is theirs
    // to pay and every instalment is theirs to be billed.
    $this->student = Student::factory()->admittedOn('2026-04-01')->create([
        'school_id' => $this->school->id,
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id,
        'school_class_id' => $this->five->id,
        'status' => 'ACTIVE',
    ]);
});

/** A published price list for Class V: 45,496 tuition + 20,000 admission on Q1. */
function juniorVersion(?array $lines = null, ?array $scopes = null): FeeStructureVersion
{
    $structure = test()->fees->saveStructure([
        'code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => test()->plan->id,
    ]);

    $version = test()->fees->draftVersion($structure, '2026-04-01');

    test()->fees->setLines($version, $lines ?? [
        ['head_code' => 'TUI', 'amount' => 45496],
        ['head_code' => 'ADM', 'amount' => 20000, 'instalment_seq' => 1],
    ]);

    test()->fees->setScopes($version, $scopes ?? [['school_class_id' => test()->five->id]]);

    return test()->fees->publish($version);
}

/** One of the school's fee heads, by code. */
function feeHead(string $code): FeeHead
{
    return FeeHead::where('code', $code)->firstOrFail();
}

/** Assigned and billed, ready to take money. */
function billed(): FeeAssignment
{
    $assignment = test()->ledger->assign(test()->student, juniorVersion());
    test()->ledger->raiseDemands($assignment);

    return $assignment->refresh();
}

it('raises one demand per head per instalment, and a charge for each', function () {
    $assignment = test()->ledger->assign($this->student, juniorVersion());
    $raised = $this->ledger->raiseDemands($assignment);

    // Tuition on all four quarters, admission on the first only.
    expect($raised)->toHaveCount(5);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CHARGE)->count())->toBe(5);

    expect($this->ledger->balanceOf($this->student))->toBe(65496.0);
    expect($raised->firstWhere('instalment_seq', 1)->due_date->toDateString())->toBe('2026-04-20');
});

it('locks the structure version the moment somebody is billed on it', function () {
    $version = juniorVersion();

    expect($version->isLocked())->toBeFalse();

    $this->ledger->raiseDemands($this->ledger->assign($this->student, $version));

    expect($version->refresh()->isLocked())->toBeTrue();

    expect(fn () => $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 99999]]))
        ->toThrow(DomainRefusal::class);
});

it('bills nobody twice when the same call is retried', function () {
    $assignment = $this->ledger->assign($this->student, juniorVersion());

    $first = $this->ledger->raiseDemands($assignment);
    $again = $this->ledger->raiseDemands($assignment);

    expect($first)->toHaveCount(5);
    expect($again)->toHaveCount(0);
    expect(FeeDemand::count())->toBe(5);
    expect($this->ledger->balanceOf($this->student))->toBe(65496.0);
});

it('raises no demand for a head priced at zero', function () {
    $version = juniorVersion(lines: [
        ['head_code' => 'TUI', 'amount' => 0],
        ['head_code' => 'ADM', 'amount' => 20000, 'instalment_seq' => 1],
    ]);

    $raised = $this->ledger->raiseDemands($this->ledger->assign($this->student, $version));

    expect($raised)->toHaveCount(1);
    expect($this->ledger->balanceOf($this->student))->toBe(20000.0);
});

it('announces the bill so other modules can act on it', function () {
    Event::fake([FeeDemandsRaised::class]);

    $this->ledger->raiseDemands($this->ledger->assign($this->student, juniorVersion()));

    Event::assertDispatched(FeeDemandsRaised::class, function (FeeDemandsRaised $event) {
        return $event->studentId === $this->student->id
            && count($event->demandIds) === 5
            && $event->totalAmount === 65496.0;
    });
});

it('gives a charge a plus and a payment a minus, whatever the caller passes', function () {
    $assignment = billed();
    $q1 = $assignment->demands->firstWhere('fee_head_id', feeHead('TUI')->id);

    $payment = $this->ledger->payment($q1, 11374);

    expect((float) $payment->amount)->toBe(-11374.0);
    expect((float) $q1->entries()->ofType(FeeLedgerEntry::CHARGE)->first()->amount)->toBe(11374.0);
    expect($q1->balance())->toBe(0.0);
    expect($q1->isSettled())->toBeTrue();
});

it('refuses a negative amount rather than guessing what it meant', function () {
    $q1 = billed()->demands->first();

    expect(fn () => $this->ledger->payment($q1, -500))->toThrow(DomainRefusal::class);
    expect(fn () => $this->ledger->charge($q1, 0))->toThrow(DomainRefusal::class);
});

it('never lets a ledger entry be changed or deleted', function () {
    $entry = billed()->demands->first()->entries()->first();

    expect(fn () => $entry->update(['amount' => 1]))->toThrow(LedgerIsAppendOnly::class);
    expect(fn () => $entry->delete())->toThrow(LedgerIsAppendOnly::class);

    expect((float) $entry->refresh()->amount)->toBe(11374.0);
});

it('undoes an entry by posting its negation, and keeps both', function () {
    $q1 = billed()->demands->first();
    $entry = $q1->entries()->first();

    $reversal = $this->ledger->reverse($entry, 'Billed on the wrong structure');

    expect((float) $reversal->amount)->toBe(-11374.0);
    expect($reversal->reversal_of_id)->toBe($entry->id);
    expect($q1->balance())->toBe(0.0);
    expect($q1->entries()->count())->toBe(2);

    // Reversing twice is the same reversal, not a second one.
    expect($this->ledger->reverse($entry, 'again')->id)->toBe($reversal->id);
    expect(fn () => $this->ledger->reverse($reversal, 'and again'))->toThrow(DomainRefusal::class);
    expect(fn () => $this->ledger->reverse($entry, '  '))->toThrow(DomainRefusal::class);
});

it('lists what is still owed, oldest due first, and drops what is settled', function () {
    $assignment = billed();

    // Clear the first quarter's tuition only.
    $q1Tuition = $assignment->demands
        ->where('instalment_seq', 1)
        ->firstWhere('fee_head_id', feeHead('TUI')->id);

    $this->ledger->payment($q1Tuition, 11374);

    $owing = $this->ledger->outstanding($this->student);

    expect($owing)->toHaveCount(4);
    expect($owing->first()->due_date->toDateString())->toBe('2026-04-20');   // the admission fee
    expect($owing->last()->due_date->toDateString())->toBe('2027-01-20');
    expect(round($owing->sum('balance'), 2))->toBe(54122.0);
});

it('counts overdue days from the end of the grace, not the due date', function () {
    $q1 = billed()->demands->first();

    expect($q1->fineStartsOn()->toDateString())->toBe('2026-04-27');
    expect($q1->daysOverdue('2026-04-25'))->toBe(0);
    expect($q1->daysOverdue('2026-04-27'))->toBe(0);
    expect($q1->daysOverdue('2026-05-07'))->toBe(10);
});

it('keeps the due date it was billed on when the calendar later moves', function () {
    $assignment = billed();
    $q2 = $assignment->demands->firstWhere('instalment_seq', 2);

    $instalment = $this->plan->instalments()->where('seq', 2)->first();
    $this->fees->moveInstalment($instalment, '2026-09-30');

    expect($q2->refresh()->due_date->toDateString())->toBe('2026-07-20');
});

it('unwinds a cancelled assignment instead of erasing it', function () {
    $assignment = billed();

    $this->ledger->cancelAssignment($assignment, 'Admitted into the wrong class');

    expect($this->ledger->balanceOf($this->student))->toBe(0.0);
    expect($assignment->refresh()->status)->toBe(FeeAssignment::CANCELLED);
    expect($assignment->demands->pluck('status')->unique()->all())->toBe([FeeDemand::CANCELLED]);

    // The charges are still there, each with its reversal beside it.
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CHARGE)->count())->toBe(5);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::REVERSAL)->count())->toBe(5);
});

it('will not cancel an assignment that has already taken money', function () {
    $assignment = billed();
    $this->ledger->payment($assignment->demands->first(), 1000);

    expect(fn () => $this->ledger->cancelAssignment($assignment, 'wrong class'))
        ->toThrow(DomainRefusal::class);

    expect(fn () => $this->ledger->cancelAssignment($assignment, ''))
        ->toThrow(DomainRefusal::class);
});

it('puts a student on the price list their class and category match', function () {
    juniorVersion();

    $assignment = $this->ledger->assignByScope($this->student);

    expect($assignment)->not->toBeNull();
    expect($assignment->source)->toBe(FeeAssignment::AUTO);
    expect($assignment->enrollment_id)->not->toBeNull();

    // Asking twice gives the same assignment, not a second one.
    expect($this->ledger->assignByScope($this->student)->id)->toBe($assignment->id);
});

it('says nothing rather than guessing when the school has not priced a student', function () {
    juniorVersion(scopes: [['school_class_id' => $this->six->id]]);

    expect($this->ledger->assignByScope($this->student))->toBeNull();
});

it('refuses to price a student who is not enrolled in the session', function () {
    juniorVersion();

    $stranger = Student::factory()->create(['school_id' => $this->school->id]);

    expect(fn () => $this->ledger->assignByScope($stranger))->toThrow(DomainRefusal::class);
});

it('will not put anybody on a draft price list', function () {
    $structure = $this->fees->saveStructure(['code' => 'D', 'name' => 'Draft', 'fee_plan_id' => $this->plan->id]);
    $draft = $this->fees->draftVersion($structure, '2026-04-01');

    expect(fn () => $this->ledger->assign($this->student, $draft))->toThrow(DomainRefusal::class);
});

it('needs a reason for a waiver and for an adjustment, and lets an adjustment go either way', function () {
    $q1 = billed()->demands->first();

    expect(fn () => $this->ledger->waive($q1, 500, ''))->toThrow(DomainRefusal::class);
    expect(fn () => $this->ledger->adjust($q1, 500, ''))->toThrow(DomainRefusal::class);
    expect(fn () => $this->ledger->adjust($q1, 0, 'nothing'))->toThrow(DomainRefusal::class);

    expect((float) $this->ledger->waive($q1, 500, 'Fee committee, 12 May')->amount)->toBe(-500.0);
    expect((float) $this->ledger->adjust($q1, -200, 'Duplicate charge')->amount)->toBe(-200.0);
    expect((float) $this->ledger->adjust($q1, 300, 'Under-billed in April')->amount)->toBe(300.0);

    expect($q1->balance())->toBe(10974.0);
});

it('shows the statement in the order the money moved, not the order it was typed', function () {
    // The bill was raised on 1 April; the payment came in on 2 May. A charge
    // takes the day it was raised, not the day it falls due - the demand
    // carries the due date, and the day-book needs the day of the movement.
    $assignment = $this->ledger->assign($this->student, juniorVersion());
    $this->ledger->raiseDemands($assignment, '2026-04-01');

    $this->ledger->payment($assignment->demands->first(), 5000, '2026-05-02');

    $statement = $this->ledger->statementFor($this->student);

    expect($statement)->toHaveCount(6);
    expect($statement->first()->type)->toBe(FeeLedgerEntry::CHARGE);
    expect($statement->first()->value_date->toDateString())->toBe('2026-04-01');
    expect($statement->last()->type)->toBe(FeeLedgerEntry::PAYMENT);
    expect($statement->last()->value_date->toDateString())->toBe('2026-05-02');
});
