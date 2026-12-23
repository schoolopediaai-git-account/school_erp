<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\StudentLedger;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeeDemand;
use App\Models\FeeInstalmentSplit;
use App\Models\FeePlan;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionService;
use App\Services\FeeInstalmentSplitService;
use App\Services\FeeLedgerService;
use App\Services\FeeOverviewService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Pay monthly instead of quarterly (owner 2026-10-13, M08-56..M08-61).
|
| A quarter's balance moves onto one bill line per month with an adjustment
| and charges; the student's ledger total, the billed totals and accounts all
| read the same before and after. Undo puts the quarter back while no month
| has taken money.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-05 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->schoolId = $this->school->id;
    $this->fees = app(FeeStructureService::class);
    $this->ledgerService = app(FeeLedgerService::class);
    $this->sums = app(FeeCalculationService::class);
    $this->splits = app(FeeInstalmentSplitService::class);

    $this->three = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'III', 'name' => 'Class III', 'sequence' => 30]);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION']);
    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission Fee', 'kind_code' => 'ADMISSION', 'charge_once' => true]);

    $plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($plan, $this->session, '2026-04-10', graceDays: 7);

    $structure = $this->fees->saveStructure(['code' => 'III', 'name' => 'Class III', 'fee_plan_id' => $plan->id]);
    $this->version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($this->version, [
        ['head_code' => 'TUI', 'amount' => 30000],
        ['head_code' => 'ADM', 'amount' => 4500, 'instalment_seq' => 1],
    ]);
    $this->fees->setScopes($this->version, [['school_class_id' => $this->three->id]]);
    $this->fees->publish($this->version);

    $this->family = Family::create(['school_id' => $this->school->id]);
    $this->student = splitEnrol('Riya', ['family_id' => $this->family->id, 'admission_date' => '2026-04-01']);

    $this->accountant = $this->userWithRole('accountant');
    $this->clerk = $this->userWithRole('clerk');
});

/** A Class III student, enrolled and billed. */
function splitEnrol(string $name, array $attributes = []): Student
{
    $t = test();
    $student = Student::factory()->create(array_merge([
        'school_id' => $t->schoolId, 'first_name' => $name, 'last_name' => 'Shah', 'category_code' => 'GEN',
    ], $attributes));

    Enrollment::create([
        'school_id' => $t->schoolId, 'academic_session_id' => $t->session->id,
        'student_id' => $student->id, 'school_class_id' => $t->three->id, 'status' => 'ACTIVE',
    ]);

    $t->ledgerService->raiseDemands($t->ledgerService->assign($student, $t->version), '2026-04-01');

    return $student;
}

function splitQuarter(Student $student, int $seq): FeeDemand
{
    return FeeDemand::query()->where('student_id', $student->id)->where('fee_head_id', test()->tuition->id)
        ->where('instalment_seq', $seq)->where('split_part', 0)->firstOrFail();
}

/** @return list<float> */
function splitMonths(FeeDemand $quarter): array
{
    return FeeDemand::query()->where('split_from_id', $quarter->id)->where('status', FeeDemand::OPEN)
        ->orderBy('split_part')->pluck('gross_amount')->map(fn ($a) => (float) $a)->all();
}

function splitPay(Student $student, float $amount, ?array $demandIds = null, string $on = '2026-04-05')
{
    return app(FeeCollectionService::class)->collect($student, $amount, ['demand_ids' => $demandIds, 'mode_code' => 'CASH', 'on' => $on]);
}

// ------------------------------------------------------------------ the split

it('turns a 7,500 quarter into three months of 2,500 on the same day of each month', function () {
    $before = $this->ledgerService->balanceOf($this->student);

    $made = $this->splits->split($this->session, $this->student, 2, false, 'Father paid monthly last year');

    expect($made)->toHaveCount(1);

    $q2 = splitQuarter($this->student, 2)->refresh();
    expect($q2->status)->toBe(FeeDemand::SPLIT)
        ->and((float) $q2->gross_amount)->toBe(0.0)
        ->and($q2->balance())->toBe(0.0)
        ->and(splitMonths($q2))->toBe([2500.0, 2500.0, 2500.0]);

    $dates = FeeDemand::query()->where('split_from_id', $q2->id)->orderBy('split_part')->get()->map(fn ($d) => $d->due_date->toDateString())->all();
    expect($dates)->toBe(['2026-07-10', '2026-08-10', '2026-09-10']);

    // Every quarter from the second on was split; the first is not.
    expect(splitQuarter($this->student, 3)->refresh()->status)->toBe(FeeDemand::SPLIT)
        ->and(splitQuarter($this->student, 4)->refresh()->status)->toBe(FeeDemand::SPLIT)
        ->and(splitQuarter($this->student, 1)->status)->toBe(FeeDemand::OPEN);

    // The ledger total is unchanged, and so is what the reports call billed.
    expect($this->ledgerService->balanceOf($this->student))->toBe($before)
        ->and((float) FeeDemand::query()->where('student_id', $this->student->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount'))->toBe(34500.0);

    // The months are named for what they are.
    $august = FeeDemand::query()->where('split_from_id', $q2->id)->where('split_part', 2)->first();
    expect($august->instalmentLabel())->toBe('August (from Jul-Sep)');
});

it('gives the last month the rupees that do not divide: 1,000 is 333, 333 and 334', function () {
    expect(FeeInstalmentSplitService::shares(1000, 3))->toBe([333.0, 333.0, 334.0])
        ->and(FeeInstalmentSplitService::shares(7500, 3))->toBe([2500.0, 2500.0, 2500.0]);

    // 6,500 paid on a 7,500 quarter leaves 1,000.
    splitPay($this->student, 4500 + 7500 + 6500, null, '2026-04-05');

    $this->splits->split($this->session, $this->student, 2, false, 'Hardship');

    expect(splitMonths(splitQuarter($this->student, 2)))->toBe([333.0, 333.0, 334.0]);
});

it('leaves a fully paid quarter alone, and splits only what is left of a part-paid one', function () {
    // Q1 and the admission fee paid in full, 1,500 of Q2.
    splitPay($this->student, 7500 + 4500 + 1500);
    $before = $this->ledgerService->balanceOf($this->student);

    $this->splits->split($this->session, $this->student, 1, false, 'Hardship');

    expect(splitQuarter($this->student, 1)->refresh()->status)->toBe(FeeDemand::OPEN);

    $q2 = splitQuarter($this->student, 2)->refresh();
    expect(splitMonths($q2))->toBe([2000.0, 2000.0, 2000.0])
        // What stayed on the quarter is what was paid on it.
        ->and((float) $q2->gross_amount)->toBe(1500.0)
        ->and($this->ledgerService->balanceOf($this->student))->toBe($before);

    // The counter's sheet still adds up to the same assigned total.
    $sheet = $this->sums->sheet($this->student, '2026-04-05');
    expect($sheet['totals']['gross'])->toBe(34500.0)
        ->and($sheet['totals']['paid'])->toBe(13500.0)
        ->and($sheet['totals']['relief'])->toBe(0.0)
        ->and($sheet['totals']['balance'])->toBe(21000.0);
});

it('never splits the admission fee or anything charged once', function () {
    $this->splits->split($this->session, $this->student, 1, false, 'Hardship');

    $admission = FeeDemand::query()->where('student_id', $this->student->id)->where('fee_head_id', $this->admission->id)->get();

    expect($admission)->toHaveCount(1)
        ->and($admission->first()->status)->toBe(FeeDemand::OPEN)
        ->and((float) $admission->first()->gross_amount)->toBe(4500.0);
});

it('spreads a concession already on the quarter over the months', function () {
    $concessions = app(FeeConcessionService::class);
    $rule = $concessions->save(['code' => 'STAFF', 'name' => 'Staff ward', 'amount' => 4000, 'reason_code' => 'SIBLING', 'requires_approval' => false]);
    $concessions->grant($this->student, $rule, '2026-04-01');

    $before = $this->ledgerService->balanceOf($this->student);

    // 4,000 a year is 1,000 a quarter, all on tuition: 6,500 left of Q2.
    $this->splits->split($this->session, $this->student, 2, false, 'Staff ward, monthly');

    $q2 = splitQuarter($this->student, 2)->refresh();
    expect(splitMonths($q2))->toBe([2167.0, 2167.0, 2166.0])
        ->and((float) $q2->gross_amount)->toBe(1000.0)
        ->and($this->ledgerService->balanceOf($this->student))->toBe($before);

    // Refreshing does not give the concession a second time on the months.
    $this->sums->refresh($this->student, '2026-04-05');
    expect($this->ledgerService->balanceOf($this->student))->toBe($before);

    $sheet = $this->sums->sheet($this->student, '2026-04-05');
    expect($sheet['totals']['gross'])->toBe(34500.0)
        ->and($sheet['totals']['concession'])->toBe(4000.0);
});

it('gives the months a concession granted after the split', function () {
    $this->splits->split($this->session, $this->student, 2, false, 'Hardship');
    $before = $this->ledgerService->balanceOf($this->student);

    $concessions = app(FeeConcessionService::class);
    $rule = $concessions->save(['code' => 'STAFF', 'name' => 'Staff ward', 'amount' => 4000, 'reason_code' => 'SIBLING', 'requires_approval' => false]);
    $concessions->grant($this->student, $rule, '2026-04-01');
    $this->sums->refresh($this->student, '2026-04-05');

    // 1,000 a quarter, the same as before: 333 + 333 + 334 on each quarter's months.
    expect($this->ledgerService->balanceOf($this->student))->toBe($before - 4000.0);

    $july = FeeDemand::query()->where('split_from_id', splitQuarter($this->student, 2)->id)->where('split_part', 1)->first();
    expect($this->sums->postedConcession($july))->toBe(333.0);
});

it('applies the same instalment to brothers and sisters when ticked, each with their own record', function () {
    $brother = splitEnrol('Kabir', ['family_id' => $this->family->id]);
    $stranger = splitEnrol('Om');

    $preview = $this->splits->preview($this->session, $this->student, 2, true);
    expect(collect($preview['students'])->map(fn ($s) => $s['student']->id)->all())->toBe([$this->student->id, $brother->id]);

    $made = $this->splits->split($this->session, $this->student, 2, true, 'One parent, monthly');

    expect($made)->toHaveCount(2)
        ->and(splitQuarter($brother, 2)->refresh()->status)->toBe(FeeDemand::SPLIT)
        ->and(splitQuarter($stranger, 2)->refresh()->status)->toBe(FeeDemand::OPEN)
        ->and(FeeInstalmentSplit::query()->pluck('student_id')->sort()->values()->all())->toBe(collect([$this->student->id, $brother->id])->sort()->values()->all());
});

it('leaves siblings alone when the tick is off', function () {
    $brother = splitEnrol('Kabir', ['family_id' => $this->family->id]);

    $this->splits->split($this->session, $this->student, 2, false, 'Only her');

    expect(splitQuarter($brother, 2)->refresh()->status)->toBe(FeeDemand::OPEN);
});

it('needs a note, and refuses when nothing can be split', function () {
    expect(fn () => $this->splits->split($this->session, $this->student, 2, false, '  '))->toThrow(DomainRefusal::class);

    splitPay($this->student, 34500);

    expect(fn () => $this->splits->split($this->session, $this->student, 1, false, 'Paid already'))->toThrow(DomainRefusal::class);
});

it('does not split a quarter twice when two people press save', function () {
    $this->splits->split($this->session, $this->student, 2, false, 'First');

    expect(fn () => $this->splits->split($this->session, $this->student, 2, false, 'Second'))->toThrow(DomainRefusal::class);
    expect(FeeDemand::query()->where('split_from_id', splitQuarter($this->student, 2)->id)->count())->toBe(3);
});

it('skips a quarter with a late fee still owed on it, and says so', function () {
    $this->travelTo(Carbon::parse('2026-08-01'));
    $this->sums->refresh($this->student, '2026-08-01');   // Q2 is late: a fine is posted

    $preview = $this->splits->preview($this->session, $this->student, 2, false);

    expect(collect($preview['students'][0]['lines'])->pluck('instalment')->all())->toBe([3, 4])
        ->and($preview['students'][0]['skipped'][0])->toContain('late fee');
});

// ------------------------------------------------------------------ undo

it('puts the quarter back while no month has been paid', function () {
    $before = $this->ledgerService->balanceOf($this->student);
    [$split] = $this->splits->split($this->session, $this->student, 2, false, 'Hardship');

    $this->splits->undo($split, 'Father can pay quarterly again');

    $q2 = splitQuarter($this->student, 2)->refresh();
    expect($q2->status)->toBe(FeeDemand::OPEN)
        ->and((float) $q2->gross_amount)->toBe(7500.0)
        ->and($q2->balance())->toBe(7500.0)
        ->and(FeeDemand::query()->where('split_from_id', $q2->id)->where('status', '!=', FeeDemand::CANCELLED)->count())->toBe(0)
        ->and($split->refresh()->isUndone())->toBeTrue()
        ->and($this->ledgerService->balanceOf($this->student))->toBe($before);

    // And it can be split again, the new months numbered after the old.
    $this->splits->split($this->session, $this->student, 2, false, 'Again');
    expect(splitMonths($q2))->toBe([2500.0, 2500.0, 2500.0])
        ->and((int) FeeDemand::query()->where('split_from_id', $q2->id)->max('split_part'))->toBe(6);
});

it('refuses to put the quarter back once a month has been paid, and allows it after the receipt is cancelled', function () {
    splitPay($this->student, 7500 + 4500);
    [$split] = $this->splits->split($this->session, $this->student, 2, false, 'Hardship');

    $july = FeeDemand::query()->where('split_from_id', splitQuarter($this->student, 2)->id)->where('split_part', 1)->first();
    $receipt = splitPay($this->student, 2500, [$july->id]);

    expect($july->refresh()->balance())->toBe(0.0);
    expect(fn () => $this->splits->undo($split, 'Changed mind'))->toThrow(DomainRefusal::class);
    expect($this->splits->activeSplits($this->session, $this->student)[0]['undoable'])->toBeFalse();

    app(FeeCollectionService::class)->cancel($receipt, 'Wrong student');
    $this->splits->undo($split, 'Changed mind');

    expect(splitQuarter($this->student, 2)->refresh()->balance())->toBe(7500.0);
});

// ------------------------------------------------------------- fines and dues

it('charges a late fee only on the month that is late', function () {
    splitPay($this->student, 7500 + 4500);
    $this->splits->split($this->session, $this->student, 2, false, 'Hardship');
    $months = FeeDemand::query()->where('split_from_id', splitQuarter($this->student, 2)->id)->orderBy('split_part')->get();

    $this->travelTo(Carbon::parse('2026-07-10 10:00:00'));
    splitPay($this->student, 2500, [$months[0]->id], '2026-07-10');

    // 20 August: August (10th + 7 days grace) is late, September is not due.
    $lines = collect($this->sums->quote($this->student, '2026-08-20')['lines'])->keyBy(fn ($l) => $l['demand']->id);

    expect($lines->has($months[0]->id))->toBeFalse()
        ->and($lines[$months[1]->id]['fine'])->toBeGreaterThan(0.0)
        ->and($lines[$months[2]->id]['fine'])->toBe(0.0)
        ->and($lines[$months[1]->id]['label'])->toBe('August (from Jul-Sep)');
});

it('lists the months on the dues list, never the quarter', function () {
    $this->splits->split($this->session, $this->student, 2, false, 'Hardship');

    $lines = app(FeeReportService::class)->linesFor($this->student->id, $this->session->id);

    expect($lines->where('status', FeeDemand::SPLIT))->toHaveCount(0)
        ->and($lines->where('split_part', '>', 0))->toHaveCount(9);

    $row = app(FeeReportService::class)->dues([], '2026-04-05', $this->session->id)->firstWhere('student_id', $this->student->id);
    expect($row['balance'])->toBe(34500.0);
});

it('keeps the class overview billed total the same', function () {
    $before = app(FeeOverviewService::class)->rows($this->session, $this->three->id);
    $this->splits->split($this->session, $this->student, 2, false, 'Hardship');
    $after = app(FeeOverviewService::class)->rows($this->session, $this->three->id);

    $mine = fn ($rows) => collect($rows)->firstWhere(fn ($r) => $r['student']->id === $this->student->id);
    expect($mine($after)['annual'])->toBe($mine($before)['annual'])
        ->and($mine($after)['balance'])->toBe($mine($before)['balance']);
});

// ----------------------------------------------------------------- accounts

it('posts nothing to accounts for a split or an undo, and a month paid posts to the same fee head', function () {
    // Pays a month of Instalment 2 with Instalment 1 unpaid: this is about
    // the books, not the order (Collect fees in order is off here).
    app(FeeCollectionOrderService::class)->save(false);
    $vouchers = Voucher::query()->count();

    [$split] = $this->splits->split($this->session, $this->student, 2, false, 'Hardship');
    $this->splits->undo($split, 'Back');
    $this->splits->split($this->session, $this->student, 2, false, 'Again');

    expect(Voucher::query()->count())->toBe($vouchers);

    $july = FeeDemand::query()->where('split_from_id', splitQuarter($this->student, 2)->id)->where('status', FeeDemand::OPEN)->orderBy('split_part')->first();
    splitPay($this->student, 2500, [$july->id]);

    $tuitionLedger = $this->chart->ledgerForFeeHead($this->tuition->id)->id;
    $credited = collect($this->balances->movements([$tuitionLedger], '2026-04-01', '2027-03-31'))->sum(fn ($m) => -(float) $m['net']);

    expect(Voucher::query()->count())->toBe($vouchers + 1)
        ->and($credited)->toBe(2500.0);
});

// -------------------------------------------------------------- the screens

it('lets the accountant make it monthly from the fee record, and hides it from a clerk', function () {
    $this->actingAs($this->accountant);

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('openSplit')
        ->assertSet('splitOpen', true)
        ->set('splitFromSeq', 2)
        ->set('splitNote', 'Hardship')
        ->call('saveSplit')
        ->assertHasNoErrors()
        ->assertSet('splitOpen', false)
        ->assertSee('August (from Jul-Sep)');

    expect(splitQuarter($this->student, 2)->refresh()->status)->toBe(FeeDemand::SPLIT);

    $this->actingAs($this->clerk);
    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->assertDontSee('Pay monthly')
        ->call('openSplit')
        ->assertForbidden();
});

it('needs a note on the screen', function () {
    $this->actingAs($this->accountant);

    Livewire::test(StudentLedger::class, ['student' => $this->student])
        ->call('openSplit')
        ->set('splitFromSeq', 2)
        ->set('splitNote', '')
        ->call('saveSplit')
        ->assertHasErrors(['splitNote']);

    expect(splitQuarter($this->student, 2)->refresh()->status)->toBe(FeeDemand::OPEN);
});

it('makes it monthly from the Collect fees side panel and puts it back after asking', function () {
    $this->actingAs($this->accountant);

    $component = Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        ->call('openSplit')
        ->set('splitFromSeq', 3)
        ->set('splitNote', 'Hardship')
        ->call('saveSplit')
        ->assertHasNoErrors();

    $split = FeeInstalmentSplit::query()->firstOrFail();

    $component->call('askUndoSplit', $split->id)
        ->assertSet('undoSplitId', $split->id)
        ->set('undoReason', 'Can pay quarterly')
        ->call('confirmUndoSplit')
        ->assertHasNoErrors();

    expect($split->refresh()->isUndone())->toBeTrue()
        ->and(splitQuarter($this->student, 3)->refresh()->status)->toBe(FeeDemand::OPEN);
});

// ---------------------------------------------------------------------- API

it('shows the parent app the months and hides the quarter', function () {
    $this->splits->split($this->session, $this->student, 2, false, 'Hardship');

    Sanctum::actingAs($this->admin, ['*']);

    $dues = $this->getJson("/api/v1/students/{$this->student->id}/fees")->assertOk()->json('data.dues');

    $tuition = collect($dues)->where('head', 'Tuition Fee')->values();
    expect($tuition->pluck('label')->take(4)->all())->toBe(['Instalment 1', 'July (from Jul-Sep)', 'August (from Jul-Sep)', 'September (from Jul-Sep)'])
        ->and($tuition[1]['split'])->toBe(['from' => 'Jul-Sep', 'part' => 1])
        ->and($tuition[1]['amount'])->toBe('2500.00')
        ->and($tuition->where('instalment', 2)->count())->toBe(3);
});

it('splits and undoes over the API for staff with the ability, and refuses others', function () {
    Sanctum::actingAs($this->accountant, ['*']);

    $this->getJson("/api/v1/students/{$this->student->id}/fees/split?from_instalment=2")
        ->assertOk()
        ->assertJsonPath('data.lines', 3);

    $id = $this->postJson("/api/v1/students/{$this->student->id}/fees/split", ['from_instalment' => 2, 'note' => 'Hardship'])
        ->assertCreated()
        ->json('data.0.id');

    $this->postJson("/api/v1/fees/splits/{$id}/undo", [])->assertUnprocessable();
    $this->postJson("/api/v1/fees/splits/{$id}/undo", ['reason' => 'Back'])->assertOk();

    Sanctum::actingAs($this->clerk, ['*']);
    $this->postJson("/api/v1/students/{$this->student->id}/fees/split", ['from_instalment' => 2, 'note' => 'Hardship'])->assertForbidden();
});

it('never reaches another school\'s student', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $outsider = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Zed', 'last_name' => 'Out']);

    $this->actingAs($this->accountant);
    Sanctum::actingAs($this->accountant, ['*']);

    $this->postJson("/api/v1/students/{$outsider->id}/fees/split", ['from_instalment' => 2, 'note' => 'x'])->assertNotFound();
    expect(FeeInstalmentSplit::query()->withoutGlobalScopes()->count())->toBe(0); // scope-exempt: counting across schools
});
