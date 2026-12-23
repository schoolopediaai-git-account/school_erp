<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\InstalmentDrawer;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeReceiptLine;
use App\Models\FeeStructureLine;
use App\Models\FeeStructureVersion;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentRteDemand;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeeInstalmentSplitService;
use App\Services\FeeLedgerService;
use App\Services\FeePlanDatesService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Changing the instalments of a plan students are already billed on (owner,
| 2026-10-15). A name is a label and may change. An instalment added or taken
| away works every bill on the plan out again over the new count ("bill ulta
| karo"): each old line is cancelled with its entries reversed, the lines are
| raised again, and each student's yearly total per fee stays the same.
| Money collected on the plan still locks it; what no rule can work out again
| (a fee paid month by month, RTE, a discount typed at the counter) is
| refused with the student named.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->fees = app(FeeStructureService::class);
    $this->dates = app(FeePlanDatesService::class);

    $this->travelTo('2026-05-15 10:00:00');

    // Quarterly: 20 Apr, 20 Jul, 20 Oct, 20 Jan - Tuition ₹12,000 and Exam ₹2,000 a year on it.
    $this->plan = $this->fees->savePlan(['code' => 'QUARTERLY', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);
    $this->plan->refresh();

    $this->tuition = $this->fees->saveHead(['code' => 'TUITION_FEE', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'fee_plan_id' => $this->plan->id]);
    $this->exam = $this->fees->saveHead(['code' => 'EXAM_FEE', 'name' => 'Exam Fee', 'kind_code' => 'EXAM', 'fee_plan_id' => $this->plan->id]);
});

/** A student on Class V's roll this session, on the roll since before it began. */
function ibcStudent(string $first): Student
{
    $student = Student::factory()->create(['school_id' => test()->school->id, 'first_name' => $first, 'category_code' => 'GEN', 'admission_date' => '2023-04-01']);
    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => test()->five->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

/** Bill Class V on Tuition ₹12,000 and Exam ₹2,000 a year, the way the chart does. */
function ibcBillClass(): void
{
    $groups = app(FeeGroupService::class);
    $group = FeeGroup::query()->where('name', 'Class V Fee')->first() ?? $groups->saveGroup(['name' => 'Class V Fee']);
    $groups->setGroupHead($group, (int) test()->tuition->id, 12000);
    $groups->setGroupHead($group, (int) test()->exam->id, 2000);
    $groups->setClasses($group, [test()->five->id]);
    $groups->assignClasses(test()->session);
}

/** Open lines' gross per head for a student: [head name => total]. */
function ibcYearly(Student $student): array
{
    return FeeDemand::query()
        ->where('student_id', $student->id)
        ->where('status', FeeDemand::OPEN)
        ->with('head')
        ->get()
        ->groupBy(fn (FeeDemand $d) => $d->head->name)
        ->map(fn ($lines) => round((float) $lines->sum('gross_amount'), 2))
        ->sortKeys()
        ->all();
}

/**
 * What the ledger says a student owes for the fees themselves: every entry
 * but the late fee. Working the bills out again now posts the late fee on a
 * line already past its date at once (owner, 2026-11-24), which these
 * tests are not about.
 */
function ibcBalance(Student $student): float
{
    return round((float) FeeLedgerEntry::query()->where('student_id', $student->id)->where('type', '!=', FeeLedgerEntry::FINE)->sum('amount'), 2);
}

/** The drawer's rows today, without the last one. */
function ibcRowsWithoutLast(): array
{
    $rows = test()->dates->rows(test()->plan, test()->session);
    array_pop($rows);

    return $rows;
}

/** A role holding only these abilities (Settings → Permissions). */
function ibcClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

// ------------------------------------------------------------------ rename

it('renames an instalment of a billed plan, and no bill changes', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $before = FeeDemand::query()->orderBy('id')->get(['id', 'gross_amount', 'status', 'due_date', 'fee_plan_instalment_id'])->toArray();
    $entries = FeeLedgerEntry::count();

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->assertSeeHtml('dusk="plan-billed"')
        ->assertSee('Changing the instalments works their bills out again; the yearly total stays the same.')
        ->assertSeeHtml('dusk="instalment-name-1"')
        ->set('rows.1.name', 'Second quarter')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('confirming', null)
        ->assertDispatched('fee-setup-changed');

    expect(FeePlanInstalment::where('seq', 2)->value('name'))->toBe('Second quarter')
        ->and(FeeDemand::query()->orderBy('id')->get(['id', 'gross_amount', 'status', 'due_date', 'fee_plan_instalment_id'])->toArray())->toBe($before)
        ->and(FeeLedgerEntry::count())->toBe($entries)
        ->and($this->plan->refresh()->cycle)->toBe(FeePlan::QUARTERLY)
        ->and(ibcBalance($asha))->toBe(14000.0);
});

// ------------------------------------------------------- take one away

it('takes an instalment off a billed plan and bills every student again over three', function () {
    $asha = ibcStudent('Asha');
    $ravi = ibcStudent('Ravi');
    ibcBillClass();

    $rowIds = FeePlanInstalment::query()->orderBy('seq')->pluck('id')->all();

    expect(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->pluck('gross_amount')->map(fn ($a) => (float) $a)->all())
        ->toBe([3000.0, 3000.0, 3000.0, 3000.0]);

    $drawer = Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->assertSeeHtml('dusk="instalment-remove-3"')
        ->assertSeeHtml('dusk="instalment-add"')
        ->call('removeRow', 3)
        ->call('save')
        ->assertSet('confirming', ['students' => 2, 'heads' => ['Exam Fee', 'Tuition Fee'], 'from' => 4, 'to' => 3])
        ->assertSee('Work out the bills again?')
        ->assertSee('2 students\' bills on this plan will be worked out again over 3 instalments (it was 4).')
        ->assertSee('Fees on this plan: Exam Fee, Tuition Fee.')
        ->assertSee('The total for the year stays the same. Nothing collected is touched.');

    // Nothing moved before the confirm.
    expect(FeePlanInstalment::count())->toBe(4)
        ->and(FeeDemand::where('status', FeeDemand::CANCELLED)->count())->toBe(0);

    $drawer->call('confirmSave')
        ->assertSet('open', false)
        ->assertDispatched('fee-setup-changed')
        ->assertDispatched('toast', message: '“Quarterly” saved, with 3 instalments. The chart shows them now. 2 students\' bills were worked out again.');

    $plan = $this->plan->refresh();

    // The plan: three rows, the first three kept in place, now Custom.
    expect($plan->instalment_count)->toBe(3)
        ->and($plan->cycle)->toBe(FeePlan::CUSTOM)
        ->and(FeePlanInstalment::query()->orderBy('seq')->pluck('id')->all())->toBe(array_slice($rowIds, 0, 3));

    foreach ([$asha, $ravi] as $student) {
        // Over three: ₹4,000 a time; the odd paisa of ₹2,000 on the first.
        expect(FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->where('status', FeeDemand::OPEN)->orderBy('instalment_seq')->pluck('gross_amount')->map(fn ($a) => (float) $a)->all())
            ->toBe([4000.0, 4000.0, 4000.0])
            ->and(FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->exam->id)->where('status', FeeDemand::OPEN)->orderBy('instalment_seq')->pluck('gross_amount')->map(fn ($a) => (float) $a)->all())
            ->toBe([666.68, 666.66, 666.66])
            // The yearly total per fee is what it was.
            ->and(ibcYearly($student))->toBe(['Exam Fee' => 2000.0, 'Tuition Fee' => 12000.0])
            ->and(ibcBalance($student))->toBe(14000.0);

        // The fourth quarter is cancelled, never deleted; its old instalment row is gone.
        $fourth = FeeDemand::where('student_id', $student->id)->where('instalment_seq', 4)->get();
        expect($fourth)->toHaveCount(2)
            ->and($fourth->pluck('status')->unique()->all())->toBe([FeeDemand::CANCELLED])
            ->and($fourth->pluck('fee_plan_instalment_id')->unique()->all())->toBe([null])
            ->and($fourth->map(fn ($d) => (float) $d->gross_amount)->all())->toEqualCanonicalizing([3000.0, 500.0]);

        // Every first charge reversed, every line charged afresh: 8 + 8 + 6.
        $mine = FeeLedgerEntry::where('student_id', $student->id);
        expect((clone $mine)->where('type', FeeLedgerEntry::CHARGE)->count())->toBe(14)
            ->and((clone $mine)->where('type', FeeLedgerEntry::REVERSAL)->count())->toBe(8)
            // The late fee on the line already past its date aside (ibcBalance).
            ->and((clone $mine)->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->where('type', '!=', FeeLedgerEntry::FINE)->sum('amount'))->toEqual(14000);
    }

    // Each reopened line points at its instalment, with the new due date.
    $first = FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->where('instalment_seq', 3)->first();
    expect($first->fee_plan_instalment_id)->toBe($rowIds[2])
        ->and($first->due_date->toDateString())->toBe('2026-10-20');

    expect(ActivityLog::where('action', 'fee.plan_rebilled')->count())->toBe(1);
});

it('says what each student owes over the new instalments at the counter', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast());

    $sheet = app(FeeCalculationService::class)->sheet($asha);

    expect($sheet['totals']['gross'])->toEqual(14000)
        ->and(round($sheet['totals']['balance'] - $sheet['totals']['fine'], 2))->toEqual(14000)
        ->and(count($sheet['lines']))->toBe(6);
});

// ---------------------------------------------------------------- add one

it('adds an instalment to a billed plan and bills every student again over five', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $drawer = Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->call('addRow');

    expect($drawer->get('rows'))->toHaveCount(5);

    $drawer->set('rows.4.due_date', '2027-03-20')
        ->set('rows.4.name', 'March')
        ->call('save')
        ->assertSet('confirming', ['students' => 1, 'heads' => ['Exam Fee', 'Tuition Fee'], 'from' => 4, 'to' => 5])
        ->assertSee('One student\'s bill on this plan will be worked out again over 5 instalments (it was 4).')
        ->call('confirmSave')
        ->assertSet('open', false);

    expect($this->plan->refresh()->instalment_count)->toBe(5)
        ->and(FeePlanInstalment::where('seq', 5)->value('name'))->toBe('March')
        ->and(FeeDemand::where('fee_head_id', $this->tuition->id)->where('status', FeeDemand::OPEN)->orderBy('instalment_seq')->pluck('gross_amount')->map(fn ($a) => (float) $a)->all())
        ->toBe([2400.0, 2400.0, 2400.0, 2400.0, 2400.0])
        ->and(FeeDemand::where('fee_head_id', $this->tuition->id)->where('instalment_seq', 5)->value('due_date')->toDateString())->toBe('2027-03-20')
        ->and(ibcYearly($asha))->toBe(['Exam Fee' => 2000.0, 'Tuition Fee' => 12000.0])
        ->and(ibcBalance($asha))->toBe(14000.0)
        ->and(FeeDemand::where('status', FeeDemand::CANCELLED)->count())->toBe(0);
});

it('cancels the confirm without changing anything', function () {
    ibcStudent('Asha');
    ibcBillClass();

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->call('removeRow', 3)
        ->call('save')
        ->assertSet('confirming.students', 1)
        ->call('cancelConfirm')
        ->assertSet('confirming', null)
        ->assertSet('open', true)
        ->assertCount('rows', 3);

    expect(FeePlanInstalment::count())->toBe(4)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::REVERSAL)->count())->toBe(0);
});

// -------------------------------------------------------------- concessions

it('works a concession given by a rule out again over the new instalments', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $concession = FeeConcession::create([
        'school_id' => $this->school->id, 'code' => 'STAFF', 'name' => 'Staff ward', 'amount' => 2000,
        'reason_id' => app(LookupCatalogue::class)->id('concession_reason', 'STAFF_WARD'),
        'requires_approval' => false,
    ]);
    FeeConcessionGrant::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $asha->id,
        'fee_concession_id' => $concession->id, 'valid_from' => '2026-04-01', 'status' => FeeConcessionGrant::ACTIVE,
    ]);

    app(FeeCalculationService::class)->refresh($asha, fines: false);

    $standing = fn () => FeeLedgerEntry::where('student_id', $asha->id)->where('type', FeeLedgerEntry::CONCESSION)->whereDoesntHave('reversedBy');
    $given = round(abs((float) $standing()->sum('amount')), 2);

    expect($given)->toBeGreaterThan(0.0)
        ->and($standing()->count())->toBe(8);

    $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast());

    // The concession is posted again on the new lines - exactly what the
    // rule gives a plan of three (each share is rounded to the rupee by the
    // concession rule, so ₹2,000 over three comes to ₹667 a time).
    $calc = app(FeeCalculationService::class);
    $entitled = round(FeeDemand::where('student_id', $asha->id)->where('status', FeeDemand::OPEN)->get()
        ->sum(fn (FeeDemand $d) => $calc->entitledConcession($d)), 2);

    expect($standing()->count())->toBe(6)
        ->and($standing()->whereHas('demand', fn ($q) => $q->where('status', FeeDemand::CANCELLED))->count())->toBe(0)
        ->and(round(abs((float) $standing()->sum('amount')), 2))->toBe($entitled)
        ->and(abs($entitled - $given))->toBeLessThan(3.0)
        ->and(ibcBalance($asha))->toBe(round(14000 - $entitled, 2))
        ->and(ibcYearly($asha))->toBe(['Exam Fee' => 2000.0, 'Tuition Fee' => 12000.0]);

    // Nothing is left for a second refresh to post.
    expect($calc->refresh($asha, fines: false)['concession'])->toEqual(0);
});

it('refuses, naming the student, when a discount was typed at the counter', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $line = FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->where('instalment_seq', 2)->first();
    app(FeeLedgerService::class)->post(FeeLedgerEntry::CONCESSION, $line, 500, now(), 'Hardship', FeeLedgerEntry::REF_COUNTER_CONCESSION);

    expect(fn () => $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast()))
        ->toThrow(DomainRefusal::class, $asha->fullName().' was given a discount at the counter on Tuition Fee');

    expect(FeePlanInstalment::count())->toBe(4)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::REVERSAL)->count())->toBe(0);
});

// ------------------------------------------------------------------ refused

it('keeps a plan with a receipt standing on it locked', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    app(FeeCollectionService::class)->collect($asha, 3000, ['mode_code' => 'CASH']);
    expect(FeeReceiptLine::count())->toBeGreaterThan(0);

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->assertSeeHtml('dusk="plan-locked"')
        ->assertDontSeeHtml('dusk="instalment-add"')
        ->assertDontSeeHtml('dusk="instalment-remove-3"')
        ->call('removeRow', 3)
        ->assertDispatched('toast', variant: 'error', message: 'Fees have been collected on this plan, so it is locked. To change it, cancel those receipts first.')
        ->assertCount('rows', 4);

    expect(fn () => $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast()))
        ->toThrow(DomainRefusal::class, 'so its dates are locked');

    expect(FeePlanInstalment::count())->toBe(4)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::REVERSAL)->count())->toBe(0);
});

it('refuses, naming the student, when a quarter is paid month by month', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    app(FeeInstalmentSplitService::class)->split($this->session, $asha, 2, false, 'Father paid monthly last year');

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->call('removeRow', 3)
        ->call('save')
        ->assertSet('confirming', null)
        ->assertDispatched('toast', variant: 'error');

    expect(fn () => $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast()))
        ->toThrow(DomainRefusal::class, $asha->fullName().' pays');

    expect(FeePlanInstalment::count())->toBe(4);
});

it('refuses, naming the student, when the government pays part of the fee (RTE)', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $line = FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->where('instalment_seq', 1)->first();
    StudentRteDemand::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $asha->id, 'fee_demand_id' => $line->id]);

    expect(fn () => $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast()))
        ->toThrow(DomainRefusal::class, 'The government pays part of '.$asha->fullName().'\'s fee on this plan (RTE)');

    expect(FeePlanInstalment::count())->toBe(4)
        ->and(FeeDemand::where('status', FeeDemand::CANCELLED)->count())->toBe(0);
});

it('does not bill again a student whose bill was already cancelled', function () {
    $asha = ibcStudent('Asha');
    $ravi = ibcStudent('Ravi');
    ibcBillClass();

    $ledger = app(FeeLedgerService::class);
    FeeAssignment::where('student_id', $ravi->id)->get()->each(fn (FeeAssignment $a) => $ledger->cancelAssignment($a, 'Left the school'));
    $raviEntries = FeeLedgerEntry::where('student_id', $ravi->id)->count();

    expect($this->dates->billedOn($this->plan, $this->session))->toBe(['students' => 1, 'heads' => ['Exam Fee', 'Tuition Fee']]);

    $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast());

    expect(FeeDemand::where('student_id', $ravi->id)->where('status', '!=', FeeDemand::CANCELLED)->count())->toBe(0)
        ->and(FeeLedgerEntry::where('student_id', $ravi->id)->count())->toBe($raviEntries)
        ->and(ibcBalance($ravi))->toBe(0.0)
        ->and(ibcYearly($asha))->toBe(['Exam Fee' => 2000.0, 'Tuition Fee' => 12000.0]);
});

it('is safe to save the same rows twice', function () {
    $asha = ibcStudent('Asha');
    ibcBillClass();

    $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast());
    $entries = FeeLedgerEntry::count();

    // The same three rows again: nothing to add or take away, nothing billed again.
    $this->dates->saveInstalments($this->plan->refresh(), $this->session, $this->dates->rows($this->plan, $this->session));

    expect(FeeLedgerEntry::count())->toBe($entries)
        ->and(ibcBalance($asha))->toBe(14000.0);
});

// -------------------------------------------------------------- permissions

it('needs Delete to take out, and Add to add, an instalment of a billed plan', function () {
    ibcStudent('Asha');
    ibcBillClass();

    $editor = ibcClerk(['fees.setup', 'fees.setup:edit']);

    Livewire::actingAs($editor)->test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->assertDontSeeHtml('dusk="instalment-remove-3"')
        ->assertDontSeeHtml('dusk="instalment-add"')
        ->call('removeRow', 3)
        ->call('save')
        ->assertDispatched('toast', variant: 'error')
        ->assertSet('confirming', null);

    expect(FeePlanInstalment::count())->toBe(4);

    $remover = ibcClerk(['fees.setup', 'fees.setup:delete']);

    Livewire::actingAs($remover)->test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->assertSeeHtml('dusk="instalment-remove-3"')
        ->call('removeRow', 3)
        ->call('save')
        ->assertSet('confirming.to', 3)
        ->call('confirmSave')
        ->assertSet('open', false);

    expect(FeePlanInstalment::count())->toBe(3);
});

it('lets a viewer only look at a billed plan', function () {
    ibcStudent('Asha');
    ibcBillClass();

    $viewer = ibcClerk(['fees.setup']);

    Livewire::actingAs($viewer)->test(InstalmentDrawer::class)
        ->call('openFor', $this->tuition->id)
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="instalment-save"')
        ->assertDontSeeHtml('dusk="instalment-add"')
        ->call('removeRow', 3)
        ->call('save')
        ->assertDispatched('toast', variant: 'error')
        ->call('confirmSave');

    expect(FeePlanInstalment::count())->toBe(4)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::REVERSAL)->count())->toBe(0);
});

it('refuses when the plan billed students in another session too', function () {
    ibcStudent('Asha');
    ibcBillClass();

    $last = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    // Last year's price list on the same plan, billed (locked).
    $copy = FeeStructureVersion::query()->whereNotNull('locked_at')->firstOrFail()->replicate();
    $copy->academic_session_id = $last->id;
    $copy->effective_from = '2025-04-01';
    $copy->save();

    expect(fn () => $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast()))
        ->toThrow(DomainRefusal::class, 'Students were billed on “Quarterly” in 2025-26 too');

    expect(FeePlanInstalment::where('academic_session_id', $this->session->id)->count())->toBe(4)
        ->and($this->plan->refresh()->instalment_count)->toBe(4);
});

it('refuses to take away the instalment a once-a-year charge is pinned to', function () {
    ibcStudent('Asha');
    ibcBillClass();

    FeeStructureLine::query()->where('fee_head_id', $this->exam->id)->update(['instalment_seq' => 4]);

    expect(fn () => $this->dates->saveInstalments($this->plan, $this->session, ibcRowsWithoutLast()))
        ->toThrow(DomainRefusal::class, 'Exam Fee is charged on instalment 4, so the plan needs at least 4 instalments.');

    expect(FeePlanInstalment::count())->toBe(4);
});
