<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| Who is billed what (M08-02, M08-03).
|
| Three things every private and convent school's fees depend on, and the
| first cut of this module got wrong in the same quiet way - by billing
| everybody on the price list for everything on it:
|
|   - a mid-year admission pays from the instalment they join in (owner,
|     2026-09-19); the rule was a constant nobody read
|   - an admission fee is paid at admission, not again every April
|   - Class XI Science does not pay what Class XI Commerce pays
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
    $this->eleven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'Class XI', 'sequence' => 110]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission fee', 'kind_code' => 'ADMISSION', 'charge_once' => true]);

    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan.
    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $this->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'ADM', 'amount' => 15000, 'instalment_seq' => 1],
    ]);
    $this->fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($version);
});

/** On the roll of a class this session, admitted on a date. */
function joined(SchoolClass $class, string $admittedOn, ?string $stream = null, string $category = 'GEN'): Student
{
    $student = Student::factory()->admittedOn($admittedOn)->create([
        'school_id' => test()->school->id,
        'category_code' => $category,
    ]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
        'stream_code' => $stream,
        'status' => 'ACTIVE',
    ]);

    return $student;
}

/** Assign by scope and raise the bill. */
function bill(Student $student): void
{
    $ledger = test()->ledger;
    $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');
}

/** Which instalments a student was billed on, per head code. */
function billedOn(Student $student, string $headCode): array
{
    return FeeDemand::where('student_id', $student->id)
        ->whereHas('head', fn ($q) => $q->where('code', $headCode))
        ->orderBy('instalment_seq')
        ->pluck('instalment_seq')
        ->all();
}

// ------------------------------------------------------------- who pays it

it('makes an admission fee a new-admissions head unless told otherwise', function () {
    expect($this->admission->applies_to)->toBe(FeeHead::FOR_NEW_ADMISSIONS);
    expect($this->tuition->applies_to)->toBe(FeeHead::FOR_EVERYONE);

    $annual = $this->fees->saveHead([
        'code' => 'ANN', 'name' => 'Annual charges', 'kind_code' => 'OTHER', 'applies_to_code' => 'CONTINUING',
    ]);

    expect($annual->applies_to)->toBe(FeeHead::FOR_CONTINUING);
});

it('refuses a who-pays value the school does not have', function () {
    expect(fn () => $this->fees->saveHead([
        'code' => 'X', 'name' => 'X', 'kind_code' => 'OTHER', 'applies_to_code' => 'NOBODY',
    ]))->toThrow(DomainRefusal::class);
});

it('keeps who pays a head when it is saved again without saying', function () {
    $again = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission fee (new)', 'kind_code' => 'ADMISSION'], $this->admission);

    expect($again->applies_to)->toBe(FeeHead::FOR_NEW_ADMISSIONS);
});

it('charges the admission fee to a new admission and not to a child already here', function () {
    $new = joined($this->five, '2026-04-02');
    $old = joined($this->five, '2022-04-05');

    bill($new);
    bill($old);

    expect(billedOn($new, 'ADM'))->toBe([1]);
    expect(billedOn($old, 'ADM'))->toBe([]);

    // Tuition is everybody's.
    expect(billedOn($old, 'TUI'))->toBe([1, 2, 3, 4]);
    expect($this->ledger->balanceOf($old))->toBe(40000.0);
    expect($this->ledger->balanceOf($new))->toBe(55000.0);
});

it('counts a child admitted in February as new to the session starting in April', function () {
    // Admissions for next year open in the winter. This child has never been
    // on a roll here; the session they were admitted for is this one.
    $february = joined($this->five, '2026-02-10');

    expect($this->ledger->isNewAdmission($february, $this->session))->toBeTrue();

    bill($february);

    expect(billedOn($february, 'ADM'))->toBe([1]);
});

it('never counts a child enrolled in an earlier session as new, whatever the date says', function () {
    $last = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    $child = joined($this->five, '2026-02-10');

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $last->id,
        'student_id' => $child->id,
        'school_class_id' => $this->five->id,
        'status' => 'ACTIVE',
    ]);

    expect($this->ledger->isNewAdmission($child, $this->session))->toBeFalse();
});

it('charges a continuing-students head to the child already here and not to the new one', function () {
    $annual = $this->fees->saveHead([
        'code' => 'ANN', 'name' => 'Annual charges', 'kind_code' => 'OTHER', 'applies_to_code' => 'CONTINUING',
    ]);

    $structure = $this->fees->saveStructure(['code' => 'SENIOR', 'name' => 'Senior', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['fee_head_id' => $annual->id, 'amount' => 6000, 'instalment_seq' => 1],
        ['head_code' => 'ADM', 'amount' => 15000, 'instalment_seq' => 1],
    ]);
    $this->fees->setScopes($version, [['school_class_id' => $this->eleven->id]]);
    $this->fees->publish($version);

    $new = joined($this->eleven, '2026-04-02');
    $old = joined($this->eleven, '2021-04-05');

    bill($new);
    bill($old);

    expect(billedOn($new, 'ANN'))->toBe([]);
    expect(billedOn($new, 'ADM'))->toBe([1]);
    expect(billedOn($old, 'ANN'))->toBe([1]);
    expect(billedOn($old, 'ADM'))->toBe([]);
});

// ----------------------------------------------------------- when they join

it('bills a mid-year admission from the quarter they join in, and no earlier', function () {
    // 3 October: the October quarter and the January one. April and July
    // happened before this child existed here.
    $october = joined($this->five, '2026-10-03');

    bill($october);

    expect(billedOn($october, 'TUI'))->toBe([3, 4]);
    expect($this->ledger->balanceOf($october))->toBe(20000.0 + 15000.0);
});

it('moves a once-a-year charge to the joining instalment rather than dropping it', function () {
    $october = joined($this->five, '2026-10-03');

    bill($october);

    // The admission fee sits on the first quarter in the price list, which
    // this child skipped - it is still owed, on the quarter they joined in.
    expect(billedOn($october, 'ADM'))->toBe([3]);
});

it('makes nobody late before they arrived', function () {
    // Joined 25 October; the October quarter was due on the 20th.
    $late = joined($this->five, '2026-10-25');

    bill($late);

    $q3 = FeeDemand::where('student_id', $late->id)->where('instalment_seq', 3)->get();

    expect($q3->pluck('due_date')->map->toDateString()->unique()->all())->toBe(['2026-10-25']);

    // The January quarter keeps its own date.
    expect(FeeDemand::where('student_id', $late->id)->where('instalment_seq', 4)->value('due_date')->toDateString())
        ->toBe('2027-01-20');
});

it('counts a quarter as starting on the first of its month, not on its due date', function () {
    // 15 September is inside the July quarter (July to September), even
    // though the July instalment fell due two months earlier.
    $september = joined($this->five, '2026-09-15');

    bill($september);

    expect(billedOn($september, 'TUI'))->toBe([2, 3, 4]);
    expect(FeeDemand::where('student_id', $september->id)->where('instalment_seq', 2)->value('due_date')->toDateString())
        ->toBe('2026-09-15');
});

it('bills a child admitted before the session opened for the whole year', function () {
    $march = joined($this->five, '2026-03-12');

    bill($march);

    expect(billedOn($march, 'TUI'))->toBe([1, 2, 3, 4]);
});

// ------------------------------------------------------------------ streams

it('prices Class XI Science apart from the rest of Class XI', function () {
    $structure = $this->fees->saveStructure(['code' => 'XI', 'name' => 'Class XI', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 60000]]);
    $this->fees->setScopes($version, [['school_class_id' => $this->eleven->id]]);
    $this->fees->publish($version);

    $science = $this->fees->saveStructure(['code' => 'XI_SCI', 'name' => 'Class XI Science', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($science, '2026-04-01');
    $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 72000]]);
    $this->fees->setScopes($version, [['school_class_id' => $this->eleven->id, 'stream_code' => 'SCI']]);
    $this->fees->publish($version);

    $scientist = joined($this->eleven, '2022-04-05', stream: 'SCI');
    $accountant = joined($this->eleven, '2022-04-05', stream: 'COM');

    bill($scientist);
    bill($accountant);

    expect($this->ledger->balanceOf($scientist))->toBe(72000.0);
    expect($this->ledger->balanceOf($accountant))->toBe(60000.0);
});

it('ranks class and stream above class and category', function () {
    foreach ([
        ['XI_SCI', ['school_class_id' => $this->eleven->id, 'stream_code' => 'SCI'], 72000],
        ['XI_EWS', ['school_class_id' => $this->eleven->id, 'category_code' => 'EWS'], 20000],
    ] as [$code, $scope, $amount]) {
        $structure = $this->fees->saveStructure(['code' => $code, 'name' => $code, 'fee_plan_id' => $this->plan->id]);
        $version = $this->fees->draftVersion($structure, '2026-04-01');
        $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => $amount]]);
        $this->fees->setScopes($version, [$scope]);
        $this->fees->publish($version);
    }

    // Science and EWS both: the stream row is the more specific, by the
    // stated order - class, then stream, then category. A school that wants
    // the EWS amount for Science too adds the row that says both.
    $both = joined($this->eleven, '2022-04-05', stream: 'SCI', category: 'EWS');

    $sci = $this->eleven->id;
    $version = $this->fees->versionFor($sci, $both->category_id, '2026-04-01', $this->session->id, $both->enrollments()->value('stream_id'));

    expect($version->structure->code)->toBe('XI_SCI');
});
