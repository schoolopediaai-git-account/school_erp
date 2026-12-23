<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeGroupHead;
use App\Models\FeeHead;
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
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| A change of a fee group's head reaches the students who already have the
| group (owner, 2026-11-18: "jabtak student ka fees collect nehi hota hai,
| tab tak fees head add karne se yea phir hata ne se us student ke fees
| structure pe wo applicable ho"): a head added is billed to them all; a
| changed amount or a removed head changes those who paid nothing on that
| head, and those who paid keep their bill as it is.
|
| The fixture: Class IX, Tuition Fee ₹40,000 a year quarterly in its group,
| three students given it; CBSE Registration Fee ₹350 one-time, not in the
| group yet.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));
    $this->travelTo('2026-05-15 10:00:00');

    $fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->ledger = app(FeeLedgerService::class);

    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-10');
    $once = $fees->savePlan(['code' => 'ONE', 'name' => 'One-time', 'cycle' => FeePlan::ONE_TIME]);
    $fees->generateInstalments($once, $this->session, '2026-04-10');

    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 40000, 'fee_plan_id' => $quarterly->id]);
    $this->cbse = $fees->saveHead(['code' => 'CBSE', 'name' => 'CBSE Registration Fee', 'kind_code' => 'OTHER', 'amount' => 350, 'fee_plan_id' => $once->id]);

    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'IX', 'sequence' => 90]);
    $this->group = $this->groups->saveGroup(['name' => 'IX Fee']);
    $this->groups->setGroupHead($this->group, (int) $this->tuition->id, 40000);
    $this->groups->setClasses($this->group, [$this->nine->id]);

    $this->students = collect(['Asha', 'Bina', 'Chetan'])->map(function (string $name) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Rao', 'admission_date' => '2025-04-01']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->nine->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    });

    $this->groups->assignClasses($this->session, $this->nine->id);
});

/** What the student is billed for the head now (live lines). */
function spreadBilled(Student $student, FeeHead $head): float
{
    return (float) FeeDemand::query()
        ->where('student_id', $student->id)
        ->where('fee_head_id', $head->id)
        ->where('status', '!=', FeeDemand::CANCELLED)
        ->sum('gross_amount');
}

/** Money taken on the student's first live line of the head. */
function spreadPay(Student $student, FeeHead $head, float $amount): void
{
    $demand = FeeDemand::query()->where('student_id', $student->id)->where('fee_head_id', $head->id)
        ->where('status', FeeDemand::OPEN)->orderBy('due_date')->firstOrFail();

    app(FeeLedgerService::class)->post(FeeLedgerEntry::PAYMENT, $demand, $amount, '2026-05-01', 'Paid at the counter');
}

it('bills a head added to the group to every student who has it, paid or not', function () {
    [$asha, $bina, $chetan] = $this->students->all();
    spreadPay($asha, $this->tuition, 10000);

    expect(spreadBilled($bina, $this->cbse))->toBe(0.0);

    $done = $this->groups->setGroupHead($this->group, (int) $this->cbse->id, 350);

    expect($done)->toMatchArray(['changed' => 3, 'kept' => 0, 'refused' => []])
        ->and(spreadBilled($asha, $this->cbse))->toBe(350.0)
        ->and(spreadBilled($bina, $this->cbse))->toBe(350.0)
        ->and(spreadBilled($chetan, $this->cbse))->toBe(350.0)
        // Nothing else moved.
        ->and(spreadBilled($asha, $this->tuition))->toBe(40000.0);

    // It shows on Collect fees: what Bina owes went up by ₹350.
    $owed = collect(app(FeeCalculationService::class)->quote($bina, '2027-03-31', $this->session->id, false)['lines'])->sum('balance');
    expect((float) $owed)->toBe(40350.0);
});

it('re-bills a changed amount to those who paid nothing on that head, and keeps the bill of who paid', function () {
    [$asha, $bina, $chetan] = $this->students->all();
    spreadPay($asha, $this->tuition, 10000);

    expect($this->groups->headChangeImpact($this->group, (int) $this->tuition->id, FeeGroupService::CHANGE_AMOUNT, 42000))
        ->toBe(['changed' => 2, 'kept' => 1]);

    $done = $this->groups->setGroupHead($this->group, (int) $this->tuition->id, 42000);

    expect($done)->toMatchArray(['changed' => 2, 'kept' => 1])
        ->and(spreadBilled($asha, $this->tuition))->toBe(40000.0)
        ->and(spreadBilled($bina, $this->tuition))->toBe(42000.0)
        ->and(spreadBilled($chetan, $this->tuition))->toBe(42000.0);

    // The old lines are reversed, not deleted.
    expect(FeeDemand::query()->where('student_id', $bina->id)->where('status', FeeDemand::CANCELLED)->count())->toBe(4)
        ->and(FeeLedgerEntry::query()->where('student_id', $bina->id)->where('type', FeeLedgerEntry::REVERSAL)->count())->toBeGreaterThan(0);

    // The same amount again changes nothing.
    expect($this->groups->setGroupHead($this->group, (int) $this->tuition->id, 42000))->toBeNull();
});

it('takes a removed head off those who paid nothing on it; who paid keeps it', function () {
    [$asha, $bina, $chetan] = $this->students->all();
    $this->groups->setGroupHead($this->group, (int) $this->cbse->id, 350);
    spreadPay($chetan, $this->cbse, 350);

    expect($this->groups->headChangeImpact($this->group, (int) $this->cbse->id, FeeGroupService::CHANGE_REMOVE))->toBe(['changed' => 2, 'kept' => 1]);

    $done = $this->groups->removeGroupHead($this->group, (int) $this->cbse->id);

    expect($done)->toMatchArray(['changed' => 2, 'kept' => 1])
        ->and(spreadBilled($asha, $this->cbse))->toBe(0.0)
        ->and(spreadBilled($bina, $this->cbse))->toBe(0.0)
        ->and(spreadBilled($chetan, $this->cbse))->toBe(350.0)
        ->and(FeeGroupHead::query()->where('fee_group_id', $this->group->id)->where('fee_head_id', $this->cbse->id)->exists())->toBeFalse();
});

it('keeps a head waived at the counter as it is', function () {
    [$asha] = $this->students->all();
    $this->groups->setGroupHead($this->group, (int) $this->cbse->id, 350);
    $demand = FeeDemand::query()->where('student_id', $asha->id)->where('fee_head_id', $this->cbse->id)->where('status', FeeDemand::OPEN)->firstOrFail();
    $this->ledger->waive($demand, 350, 'Waived', '2026-05-02');

    $done = $this->groups->removeGroupHead($this->group, (int) $this->cbse->id);

    expect($done)->toMatchArray(['changed' => 2, 'kept' => 1])
        ->and(spreadBilled($asha, $this->cbse))->toBe(350.0);
});

it('saves the class fee chart with the students following, and 0 now takes a billed head out', function () {
    [$asha] = $this->students->all();
    spreadPay($asha, $this->tuition, 10000);
    $sheets = app(FeeSheetService::class);
    $sheet = $sheets->chart($this->session);
    $row = collect($sheet['rows'])->firstWhere('class_id', $this->nine->id);
    $values = $row['values'];

    // Tuition up to ₹42,000 (₹10,500 a quarter) and CBSE ₹350 added.
    foreach (collect($sheet['columns'])->where('head_id', (int) $this->tuition->id) as $column) {
        $values[$column['key']] = 10500;
    }
    foreach (collect($sheet['columns'])->where('head_id', (int) $this->cbse->id) as $column) {
        $values[$column['key']] = 350;
    }

    $check = $sheets->checkGrid([$this->nine->id => $values], $this->session);
    expect($check['errors'])->toBe([])
        // Tuition: 2 re-billed, 1 kept; CBSE: 3 given.
        ->and($check['preview']['spread'])->toBe(['changed' => 5, 'kept' => 1]);

    $saved = $sheets->apply($check['preview'], $this->session);
    expect($saved['spread'])->toMatchArray(['changed' => 5, 'kept' => 1]);

    // 0 for CBSE: no longer refused because students were billed - it comes off them.
    foreach (collect($sheet['columns'])->where('head_id', (int) $this->cbse->id) as $column) {
        $values[$column['key']] = 0;
    }
    $check = $sheets->checkGrid([$this->nine->id => $values], $this->session);
    expect($check['errors'])->toBe([])
        ->and($check['preview']['spread'])->toBe(['changed' => 3, 'kept' => 0]);

    $sheets->apply($check['preview'], $this->session);
    expect($this->students->sum(fn (Student $s) => spreadBilled($s, $this->cbse)))->toBe(0.0);
});

it('gives a head added to the group before this change to its students when Give fees is saved', function () {
    // Added the old way: the group got the head, its students did not.
    FeeGroupHead::create(['fee_group_id' => $this->group->id, 'fee_head_id' => $this->cbse->id, 'amount' => 350, 'sort_order' => 9]);
    expect($this->students->sum(fn (Student $s) => spreadBilled($s, $this->cbse)))->toBe(0.0);

    $done = $this->groups->giveToStudents($this->session, (int) $this->group->id, $this->students->pluck('id')->all(), (int) $this->nine->id);

    expect($done['added'])->toBe(3)
        ->and($this->students->sum(fn (Student $s) => spreadBilled($s, $this->cbse)))->toBe(1050.0);

    // Again: nothing more.
    expect($this->groups->giveToStudents($this->session, (int) $this->group->id, $this->students->pluck('id')->all(), (int) $this->nine->id))
        ->toMatchArray(['added' => 0, 'unchanged' => 3]);
});

it('changes no bill of a closed session', function () {
    $this->session->forceFill(['is_locked' => true])->save();
    expect($this->session->refresh()->isClosed())->toBeTrue();

    expect($this->groups->spreadHeadChange($this->group, (int) $this->cbse->id, FeeGroupService::CHANGE_ADD, $this->session))
        ->toBe(['changed' => 0, 'kept' => 0, 'refused' => []]);
});

it('catches up every group whose heads changed before its students followed, every night (fees:sync-groups)', function () {
    [$asha] = $this->students->all();
    // The old way: CBSE put in the group without its students; a head taken out the same way.
    FeeGroupHead::create(['fee_group_id' => $this->group->id, 'fee_head_id' => $this->cbse->id, 'amount' => 350, 'sort_order' => 9]);

    expect($this->groups->syncAllGroups($this->session, write: false))->toMatchArray(['groups' => 1, 'added' => 3, 'removed' => 0]);
    expect($this->students->sum(fn (Student $s) => spreadBilled($s, $this->cbse)))->toBe(0.0);

    $this->artisan('fees:sync-groups')->assertSuccessful();
    expect($this->students->sum(fn (Student $s) => spreadBilled($s, $this->cbse)))->toBe(1050.0);

    // Tuition taken out of the group behind its back: off the unpaid, kept by who paid.
    spreadPay($asha, $this->tuition, 5000);
    FeeGroupHead::query()->where('fee_group_id', $this->group->id)->where('fee_head_id', $this->tuition->id)->delete();

    $done = $this->groups->syncAllGroups($this->session);
    expect($done)->toMatchArray(['added' => 0, 'removed' => 2, 'kept' => 1])
        ->and(spreadBilled($asha, $this->tuition))->toBe(40000.0)
        ->and($this->students->skip(1)->sum(fn (Student $s) => spreadBilled($s, $this->tuition)))->toBe(0.0);

    // A second run changes nothing.
    expect($this->groups->syncAllGroups($this->session))->toMatchArray(['added' => 0, 'removed' => 0]);
    expect(app(App\Support\Schedule\DailyTasks::class)->find('fees:sync-groups'))->not->toBeNull();
});
