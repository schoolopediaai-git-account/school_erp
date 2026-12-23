<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeOverviewService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;

/*
| FeeOverviewService (owner, 2026-09-26): "Who pays what" - every student on
| the roll, the heads they carry and where each came from, and what the year
| comes to. Read-only; the figures must agree with Collect fees and Fee dues.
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
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->groups = app(FeeGroupService::class);
    $this->service = app(FeeOverviewService::class);

    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan.
    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    // Half-yearly, due on the 10th: Apr, Oct.
    $this->half = $this->fees->savePlan(['code' => 'HLF', 'name' => 'Half-yearly', 'cycle' => FeePlan::TERMLY]);
    $this->fees->generateInstalments($this->half, $this->session, '2026-04-10');

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1, 'amount' => 12000, 'fee_plan_id' => $this->plan->id]);
    $this->computer = $this->fees->saveHead(['code' => 'CMP', 'name' => 'Computer', 'kind_code' => 'OTHER', 'sort_order' => 2, 'amount' => 2400, 'fee_plan_id' => $this->half->id]);
    $this->bus = $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 4, 'amount' => 8000, 'fee_plan_id' => $this->plan->id]);

    $this->travelTo('2026-09-15 10:00:00');
});

function ovEnrol(string $first, ?SchoolClass $class = null, ?Section $section = null, ?string $roll = null, string $admittedOn = '2024-06-01'): Student
{
    $student = Student::factory()->admittedOn($admittedOn)->create([
        'school_id' => test()->school->id,
        'first_name' => $first,
        'last_name' => 'Test',
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $student->id,
        'school_class_id' => ($class ?? test()->five)->id,
        'section_id' => $section?->id,
        'roll_no' => $roll,
        'status' => 'ACTIVE',
    ]);

    return $student;
}

/** "CLASS (I-V) FEE": Computer ₹2,400 (half-yearly) listed before Tuition ₹12,000 (quarterly). */
function ovJunior(): FeeGroup
{
    $group = test()->groups->saveGroup(['name' => 'CLASS (I-V) FEE']);
    test()->groups->setGroupHead($group, test()->computer->id);
    test()->groups->setGroupHead($group, test()->tuition->id);

    return $group;
}

function ovGive(FeeGroup $group, Student ...$students): void
{
    $ids = array_map(fn (Student $s) => $s->id, $students);
    test()->groups->syncGroup(test()->session, $group->id, $ids, $ids);
}

function ovGiveHead(Student $student): void
{
    app(HeadAssignmentService::class)->sync(test()->session, test()->bus->id, [$student->id], [$student->id]);
}

/** An old class price list (origin SETUP): Tuition ₹20,000 a year for Class V. */
function ovOldPriceList(Student $student): void
{
    $structure = test()->fees->saveStructure(['code' => 'CLV', 'name' => 'Class V 2026-27', 'fee_plan_id' => test()->plan->id]);
    $version = test()->fees->draftVersion($structure, '2026-04-01');
    test()->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 20000]]);
    test()->fees->setScopes($version, [['school_class_id' => test()->five->id]]);
    test()->fees->publish($version);
    test()->ledger->assignAndBill($student, '2026-09-15', test()->session->id);
}

/** A row's heads as the office reads them: name, amount and where from (ids aside). */
function ovHeads(array $row): array
{
    return array_map(fn (array $h) => ['head' => $h['head'], 'amount' => $h['amount'], 'via' => $h['via']], $row['heads']);
}

function ovRow(Student $student): array
{
    return test()->service->rows(test()->session)->first(fn ($r) => $r['student']->id === $student->id);
}

// ------------------------------------------------------------------ the heads

it('lists a group\'s heads in the group\'s order, via the group, with what was billed', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);

    $row = ovRow($asha);

    expect($row['groups'])->toBe([['id' => $group->id, 'name' => 'CLASS (I-V) FEE']])
        ->and(ovHeads($row))->toBe([
            ['head' => 'Computer', 'amount' => 2400.0, 'via' => 'CLASS (I-V) FEE'],
            ['head' => 'Tuition', 'amount' => 12000.0, 'via' => 'CLASS (I-V) FEE'],
        ])
        ->and($row['annual'])->toBe(14400.0)
        ->and($row['paid'])->toBe(0.0)
        // Fallen due by 15 Sep: Computer Apr 1,200, Tuition Apr + Jul 6,000.
        ->and($row['due'])->toBe(7200.0)
        ->and($row['balance'])->toBe(14400.0)
        ->and($row['is_new'])->toBeFalse()
        ->and($row['student']->relationLoaded('photo'))->toBeTrue()
        ->and($row['enrollment']->relationLoaded('schoolClass'))->toBeTrue()
        ->and($row['enrollment']->relationLoaded('section'))->toBeTrue();
});

it('lists a head given on its own, and one from an old class price list, after the group', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    $bala = ovEnrol('Bala');

    ovGive($group, $asha);
    ovGiveHead($asha);
    ovOldPriceList($bala);

    expect(ovHeads(ovRow($asha)))->toBe([
        ['head' => 'Computer', 'amount' => 2400.0, 'via' => 'CLASS (I-V) FEE'],
        ['head' => 'Tuition', 'amount' => 12000.0, 'via' => 'CLASS (I-V) FEE'],
        ['head' => 'Transport fee', 'amount' => 8000.0, 'via' => FeeOverviewService::GIVEN_ON_ITS_OWN],
    ])
        ->and(ovRow($asha)['annual'])->toBe(22400.0);

    expect(ovHeads(ovRow($bala)))->toBe([['head' => 'Tuition', 'amount' => 20000.0, 'via' => 'Class V 2026-27']]);
    expect(ovRow($bala))->toMatchArray([
        'groups' => [],
        'annual' => 20000.0,
        'due' => 10000.0,
        'balance' => 20000.0,
    ]);
});

it('bills a mid-year joiner what they were actually billed, and flags new admissions as Fee setup does', function () {
    $group = ovJunior();
    $late = ovEnrol('Kiran', admittedOn: '2026-08-05');
    $old = ovEnrol('Om');
    ovGive($group, $late, $old);

    $late = ovRow($late);

    // Joined in the July quarter: three tuition quarters, both computer halves.
    expect(ovHeads($late))->toBe([
        ['head' => 'Computer', 'amount' => 2400.0, 'via' => 'CLASS (I-V) FEE'],
        ['head' => 'Tuition', 'amount' => 9000.0, 'via' => 'CLASS (I-V) FEE'],
    ]);

    foreach ($this->service->rows($this->session) as $row) {
        expect($row['is_new'])->toBe($this->ledger->isNewAdmission($row['student'], $this->session));
    }

    expect($late['is_new'])->toBeTrue()
        ->and(ovRow($old)['is_new'])->toBeFalse();
});

it('shows a student with nothing, and filters on none and some', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    $bala = ovEnrol('Bala');
    ovGive($group, $asha);

    expect(ovRow($bala))->toMatchArray(['groups' => [], 'heads' => [], 'annual' => 0.0, 'paid' => 0.0, 'due' => 0.0, 'balance' => 0.0]);

    $names = fn (string $show) => $this->service->rows($this->session, show: $show)->map(fn ($r) => $r['student']->first_name)->all();

    expect($names('all'))->toBe(['Asha', 'Bala'])
        ->and($names('none'))->toBe(['Bala'])
        ->and($names('some'))->toBe(['Asha']);
});

it('leaves out an assignment that was taken off', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);

    // Unticked: every assignment of the group is cancelled and its bill reversed.
    $this->groups->syncGroup($this->session, $group->id, [$asha->id], []);
    expect(FeeAssignment::where('student_id', $asha->id)->where('status', FeeAssignment::CANCELLED)->count())->toBe(2);

    expect(ovRow($asha))->toMatchArray(['groups' => [], 'heads' => [], 'annual' => 0.0, 'due' => 0.0, 'balance' => 0.0])
        ->and($this->service->rows($this->session, show: 'none')->pluck('student.id')->all())->toBe([$asha->id]);
});

// ------------------------------------------------------------------- money

it('agrees with Collect fees and Fee dues after a part payment', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);

    app(FeeCollectionService::class)->collect($asha, 5000);

    $row = ovRow($asha);
    $quote = app(FeeCalculationService::class)->quote($asha, now(), $this->session->id);
    $fallenDue = collect($quote['lines'])->filter(fn ($l) => $l['due_date']->lte(today()))->sum('balance');
    $dues = app(FeeReportService::class)->dues([], now(), $this->session->id)->firstWhere('student_id', $asha->id);

    expect($row['annual'])->toBe(14400.0)
        ->and($row['paid'])->toBe(5000.0)
        ->and($row['due'])->toBe(round($fallenDue, 2))
        ->and($row['due'])->toBeGreaterThan(0.0)
        ->and($row['balance'])->toBe($dues['balance'])
        ->and($row['balance'])->toBe($quote['total']);
});

it('counts a waiver off, and does not count a cancelled receipt as paid', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);

    $collection = app(FeeCollectionService::class);
    $receipt = $collection->collect($asha, 3000);
    $collection->cancel($receipt, 'Wrong student');
    $collection->waiveOff($asha, 1000, 'Hardship');

    $row = ovRow($asha);
    $dues = app(FeeReportService::class)->dues([], now(), $this->session->id)->firstWhere('student_id', $asha->id);

    expect($row['paid'])->toBe(0.0)
        ->and($row['balance'])->toBe($dues['balance'])
        ->and($row['balance'])->toBe(app(FeeCalculationService::class)->quote($asha, now(), $this->session->id)['total']);
});

// ----------------------------------------------------------------- filters

it('filters by class, section, search and group, and keeps class, section, roll and name order', function () {
    $junior = ovJunior();
    $senior = $this->groups->saveGroup(['name' => 'CLASS (VI-VIII) FEE']);
    $this->groups->setGroupHead($senior, $this->tuition->id, 18000);

    $zoya = ovEnrol('Zoya', $this->six, $this->sectionA, '1');
    $amit = ovEnrol('Amit', $this->five, null, null);
    $ravi = ovEnrol('Ravi', $this->five, $this->sectionA, '10');
    $bina = ovEnrol('Bina', $this->five, $this->sectionA, '2');
    $chan = ovEnrol('Chan', $this->five, $this->sectionB, '1');
    $dia = ovEnrol('Dia', $this->five, $this->sectionA, null);

    ovGive($junior, $ravi, $bina);
    ovGive($senior, $zoya);

    $names = fn (...$args) => $this->service->rows($this->session, ...$args)->map(fn ($r) => $r['student']->first_name)->all();

    expect($names())->toBe(['Bina', 'Ravi', 'Dia', 'Chan', 'Amit', 'Zoya'])
        ->and($names(classId: $this->six->id))->toBe(['Zoya'])
        ->and($names(classId: $this->five->id, sectionId: $this->sectionA->id))->toBe(['Bina', 'Ravi', 'Dia'])
        ->and($names(sectionId: $this->sectionA->id))->toBe(['Bina', 'Ravi', 'Dia', 'Zoya'])
        ->and($names(search: 'avi'))->toBe(['Ravi'])
        ->and($names(search: 'nobody'))->toBe([])
        ->and($names(groupId: $junior->id))->toBe(['Bina', 'Ravi'])
        ->and($names(groupId: $senior->id))->toBe(['Zoya'])
        ->and($names(classId: $this->five->id, groupId: $senior->id))->toBe([])
        ->and($names(classId: $this->five->id, show: 'none'))->toBe(['Dia', 'Chan', 'Amit']);
});

it('adds the roll up', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    $bala = ovEnrol('Bala');
    ovEnrol('Chetan');
    $dev = ovEnrol('Dev', $this->six);

    ovGive($group, $asha, $bala, $dev);
    ovGiveHead($asha);
    app(FeeCollectionService::class)->collect($bala, 2000);

    $rows = $this->service->rows($this->session);

    expect($this->service->totals($this->session))->toBe([
        'students' => 4,
        'with_fees' => 3,
        'without' => 1,
        'annual' => 51200.0,
        // Fees + late fee - concession - waive off (FeeStandingFigures), student by student.
        'payable' => round((float) $rows->sum('payable'), 2),
        'paid' => 2000.0,
        'due' => round((float) $rows->sum('due'), 2),
    ])
        ->and($this->service->totals($this->session, classId: $this->six->id))->toMatchArray(['students' => 1, 'with_fees' => 1, 'without' => 0, 'annual' => 14400.0, 'due' => 7200.0])
        ->and($this->service->totals($this->session, groupId: $group->id)['students'])->toBe(3)
        ->and($this->service->totals($this->session, search: 'nobody'))->toBe(['students' => 0, 'with_fees' => 0, 'without' => 0, 'annual' => 0.0, 'payable' => 0.0, 'paid' => 0.0, 'due' => 0.0]);
});

// ------------------------------------------------------------- performance

it('asks the database the same number of times for 3 students or 20', function () {
    $group = ovJunior();

    $give = function (int $from, int $count) use ($group) {
        $students = [];

        for ($i = $from; $i < $from + $count; $i++) {
            $students[] = $s = ovEnrol('Student'.$i, $i % 2 ? $this->five : $this->six, $i % 3 ? $this->sectionA : null, (string) $i, $i % 4 ? '2024-06-01' : '2026-03-01');
        }

        ovGive($group, ...$students);
        ovGiveHead($students[0]);
        app(FeeCollectionService::class)->collect($students[1], 1500);
    };

    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->service->rows($this->session);
        $this->service->totals($this->session);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    $give(0, 3);
    $this->service->rows($this->session); // warm the lookup caches
    $few = $count();

    $give(3, 17);
    ovOldPriceList(Student::where('first_name', 'Student5')->first());
    $many = $count();

    expect($this->service->rows($this->session))->toHaveCount(20)
        ->and($many)->toBe($few)
        ->and($few)->toBeLessThanOrEqual(34); // 16 per call: roll, student, photo, class, section, assignments, versions, structures, groups, bill lines, heads, ledger, group order, earlier enrolments, and Payable's bill lines and ledger (FeeStandingFigures)
});

// -------------------------------------------------------------- unassigning

it('unassigns a whole group given by mistake, reversing its charges', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);

    $row = ovRow($asha);
    expect($row['has_payment'])->toBeFalse()
        ->and($row['heads'])->toHaveCount(2)
        ->and($row['heads'][0]['group_id'])->toBe($group->id);

    // Any head of the group takes the whole group off.
    $done = $this->service->unassign($this->session, $asha->id, $row['heads'][1]['assignment_id']);

    expect($done)->toBe(['removed' => 2, 'label' => 'CLASS (I-V) FEE'])
        ->and(FeeAssignment::where('student_id', $asha->id)->active()->count())->toBe(0)
        // Reversed, not deleted.
        ->and(FeeAssignment::where('student_id', $asha->id)->count())->toBe(2)
        ->and(ovRow($asha)['heads'])->toBe([])
        ->and(ovRow($asha)['balance'])->toBe(0.0);
});

it('unassigns one head given on its own, leaving the group alone', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);
    ovGiveHead($asha);

    $own = collect(ovRow($asha)['heads'])->firstWhere('via', FeeOverviewService::GIVEN_ON_ITS_OWN);
    $done = $this->service->unassign($this->session, $asha->id, $own['assignment_id']);

    expect($done['removed'])->toBe(1)
        ->and(ovRow($asha)['groups'])->toHaveCount(1)
        ->and(collect(ovRow($asha)['heads'])->pluck('via')->unique()->all())->toBe(['CLASS (I-V) FEE']);
});

it('refuses to unassign anything once a fee is collected, until the receipt is cancelled', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    ovGive($group, $asha);

    $collection = app(FeeCollectionService::class);
    $receipt = $collection->collect($asha, 1000);
    $assignmentId = ovRow($asha)['heads'][0]['assignment_id'];

    expect(ovRow($asha)['has_payment'])->toBeTrue();
    expect(fn () => $this->service->unassign($this->session, $asha->id, $assignmentId))
        ->toThrow(DomainRefusal::class, 'Asha Test has a fee collection entry this session');

    // Receipt cancelled: the payment is reversed, and the fee can come off.
    $collection->cancel($receipt, 'Taken by mistake');

    expect(ovRow($asha)['has_payment'])->toBeFalse()
        ->and($this->service->unassign($this->session, $asha->id, $assignmentId)['removed'])->toBe(2);

    // The cancelled receipt's payment is not reversed a second time: every
    // line nets to nothing, and nothing is left owing.
    $net = FeeLedgerEntry::whereIn('fee_demand_id', FeeDemand::where('student_id', $asha->id)->pluck('id'))->sum('amount');
    expect(round((float) $net, 2))->toBe(0.0)
        ->and(app(FeeCalculationService::class)->quote($asha)['total'])->toEqual(0);
});

it('will not unassign another student\'s fee or one already taken off', function () {
    $group = ovJunior();
    $asha = ovEnrol('Asha');
    $bala = ovEnrol('Bala');
    ovGive($group, $asha);
    $id = ovRow($asha)['heads'][0]['assignment_id'];

    expect(fn () => $this->service->unassign($this->session, $bala->id, $id))
        ->toThrow(DomainRefusal::class, 'not on this student');

    $this->service->unassign($this->session, $asha->id, $id);

    expect(fn () => $this->service->unassign($this->session, $asha->id, $id))
        ->toThrow(DomainRefusal::class, 'not on this student');
});
