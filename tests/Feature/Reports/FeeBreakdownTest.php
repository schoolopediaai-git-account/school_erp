<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeGroup;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeeOverviewService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\PreviousYearDuesService;
use App\Services\Reports\Breakdowns\FeeBreakdown;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;

/*
| Reports -> Students · class-wise, "Fees": every student on the roll as paid
| in full, paid part, nothing paid or no fees due - read from the ledger the
| way Fee dues and Who pays what read it, so the three never disagree.
|
| The clock is 15 Sep 2026. Junior fee: Computer ₹2,400 half-yearly (₹1,200
| due 10 Apr and 10 Oct) and Tuition ₹12,000 quarterly (₹3,000 due 20 Apr,
| 20 Jul, 20 Oct, 20 Jan). So ₹7,200 has fallen due; the session is ₹14,400.
| Taking money at the counter first posts the late fee on the lines past their
| grace (₹720 here: 120 + 300 + 300), so a student who came to the counter owes
| ₹7,920 by today and ₹15,120 for the session; Chan, who never came, ₹7,200.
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

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->user);

    $fees = app(FeeStructureService::class);
    $groups = app(FeeGroupService::class);

    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-20', graceDays: 7);
    $half = $fees->savePlan(['code' => 'HLF', 'name' => 'Half-yearly', 'cycle' => FeePlan::TERMLY]);
    $fees->generateInstalments($half, $this->session, '2026-04-10');

    $tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1, 'amount' => 12000, 'fee_plan_id' => $quarterly->id]);
    $computer = $fees->saveHead(['code' => 'CMP', 'name' => 'Computer', 'kind_code' => 'OTHER', 'sort_order' => 2, 'amount' => 2400, 'fee_plan_id' => $half->id]);

    $this->group = $groups->saveGroup(['name' => 'JUNIOR FEE']);
    $groups->setGroupHead($this->group, $computer->id);
    $groups->setGroupHead($this->group, $tuition->id);

    $this->travelTo('2026-09-15 10:00:00');

    $this->asha = fbEnrol('Asha', $this->five, $this->sectionA, '1');
    $this->bina = fbEnrol('Bina', $this->five, $this->sectionA, '2');
    $this->dia = fbEnrol('Dia', $this->five, $this->sectionA, '3');
    $this->chan = fbEnrol('Chan', $this->five, $this->sectionB, '1');
    $this->zoya = fbEnrol('Zoya', $this->six, $this->sectionA, '1');

    fbGive($this->group, $this->asha, $this->bina, $this->chan, $this->zoya);

    $collection = app(FeeCollectionService::class);
    $collection->collect($this->asha, 7920);   // everything fallen due, late fee included
    $collection->collect($this->bina, 3000);   // part of it
    $collection->cancel($collection->collect($this->zoya, 3000), 'Wrong student'); // not paid after all
    // Chan: billed, nothing paid. Dia: no fees at all.

    $this->breakdown = app(FeeBreakdown::class);
});

function fbEnrol(string $first, SchoolClass $class, ?Section $section, ?string $roll): Student
{
    $student = Student::factory()->admittedOn('2024-06-01')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $section?->id,
        'roll_no' => $roll, 'status' => 'ACTIVE',
    ]);

    return $student;
}

function fbGive(FeeGroup $group, Student ...$students): void
{
    $ids = array_map(fn (Student $s) => $s->id, $students);
    app(FeeGroupService::class)->syncGroup(test()->session, $group->id, $ids, $ids);
}

/** @return list<int> */
function fbIds(string $value, array $filters = ['upto' => 'today'], ?int $classId = null, ?int $sectionId = null): array
{
    return test()->breakdown->students(test()->user, $filters, $value, $classId, $sectionId)->pluck('students.id')->map(fn ($id) => (int) $id)->all();
}

it('declares its key, label, the upto filter and the four values with none muted', function () {
    expect($this->breakdown->key())->toBe('fees')
        ->and($this->breakdown->label())->toBe('Fees')
        ->and(array_keys($this->breakdown->filters()))->toBe(['upto'])
        ->and($this->breakdown->filters()['upto']['options'])->toBe(['today' => 'Due till today', 'session' => 'Whole session'])
        ->and($this->breakdown->defaults())->toBe(['upto' => 'today'])
        ->and($this->breakdown->values([]))->toBe([
            'paid' => 'Paid in full', 'part' => 'Paid part', 'unpaid' => 'Nothing paid', 'none' => 'No fees due',
        ])
        ->and($this->breakdown->mutedValues())->toBe(['none']);
});

it('counts students by class and by section, due till today', function () {
    $today = ['upto' => 'today'];

    expect($this->breakdown->counts($this->user, $today, null, null, 'class'))->toEqualCanonicalizing([
        $this->five->id => ['paid' => 1, 'part' => 1, 'unpaid' => 1, 'none' => 1],
        $this->six->id => ['unpaid' => 1],
    ])->and($this->breakdown->counts($this->user, $today, $this->five->id, null, 'section'))->toEqualCanonicalizing([
        $this->sectionA->id => ['paid' => 1, 'part' => 1, 'none' => 1],
        $this->sectionB->id => ['unpaid' => 1],
    ])->and($this->breakdown->counts($this->user, $today, $this->five->id, $this->sectionB->id, 'section'))->toBe([
        $this->sectionB->id => ['unpaid' => 1],
    ]);
});

it('lists the students in each value in class, section and roll order', function () {
    expect(fbIds('paid'))->toBe([$this->asha->id])
        ->and(fbIds('part'))->toBe([$this->bina->id])
        ->and(fbIds('unpaid'))->toBe([$this->chan->id, $this->zoya->id])
        ->and(fbIds('none'))->toBe([$this->dia->id])
        ->and(fbIds('unpaid', classId: $this->six->id))->toBe([$this->zoya->id])
        ->and(fbIds('nonsense'))->toBe([]);
});

it('counts every line of the session with Whole session', function () {
    $session = ['upto' => 'session'];

    // Asha paid all that has fallen due, but not October or January.
    expect(fbIds('paid', $session))->toBe([])
        ->and(fbIds('part', $session))->toBe([$this->asha->id, $this->bina->id])
        ->and($this->breakdown->counts($this->user, $session, null, null, 'class')[$this->five->id])
        ->toEqualCanonicalizing(['part' => 2, 'unpaid' => 1, 'none' => 1]);
});

it('shows due, paid and balance in rupees, agreeing with Who pays what and Fee dues', function () {
    $students = Student::query()->whereIn('id', [$this->asha->id, $this->bina->id, $this->zoya->id, $this->dia->id])->get();
    $today = $this->breakdown->listColumns(['upto' => 'today'], $students);
    $whole = $this->breakdown->listColumns(['upto' => 'session'], $students);

    expect(array_keys($today))->toBe(['Due', 'Paid', 'Balance'])
        ->and($today['Due'][$this->asha->id])->toBe('₹7,920.00')
        ->and($today['Paid'][$this->asha->id])->toBe('₹7,920.00')
        ->and($today['Balance'][$this->asha->id])->toBe('₹0.00')
        ->and($today['Due'][$this->bina->id])->toBe('₹7,920.00')
        ->and($today['Paid'][$this->bina->id])->toBe('₹3,000.00')
        ->and($today['Balance'][$this->bina->id])->toBe('₹4,920.00')
        // The cancelled receipt is not paid.
        ->and($today['Paid'][$this->zoya->id])->toBe('₹0.00')
        ->and($today['Balance'][$this->zoya->id])->toBe('₹7,920.00')
        ->and($today['Due'][$this->dia->id])->toBe('₹0.00')
        ->and($whole['Due'][$this->asha->id])->toBe('₹15,120.00')
        ->and($whole['Balance'][$this->asha->id])->toBe('₹7,200.00');

    // The same figures as the other fee screens.
    $overview = app(FeeOverviewService::class)->rows($this->session)->keyBy(fn ($r) => $r['student']->id);
    $dues = app(FeeReportService::class)->dues([], now(), $this->session->id)->keyBy('student_id');

    foreach ([$this->asha, $this->bina, $this->zoya] as $student) {
        expect($today['Balance'][$student->id])->toBe(Money::rupees($overview[$student->id]['due']))
            ->and($whole['Paid'][$student->id])->toBe(Money::rupees($overview[$student->id]['paid']))
            ->and($whole['Balance'][$student->id])->toBe(Money::rupees($dues[$student->id]['balance']));
    }

    expect($this->breakdown->listColumns(['upto' => 'today'], []))->toBe(['Due' => [], 'Paid' => [], 'Balance' => []]);
});

it('counts a previous year pending fees line as owed', function () {
    app(PreviousYearDuesService::class)->add($this->dia, ['amount' => '2500', 'for_year' => '2025-26'], (int) auth()->id());

    $columns = $this->breakdown->listColumns(['upto' => 'today'], [$this->dia->fresh()]);

    expect(fbIds('unpaid'))->toContain($this->dia->id)
        ->and($columns['Balance'][$this->dia->id])->toBe('₹2,500.00');
});

it('leaves a student off once they are no longer on the roll', function () {
    $this->chan->enrollments()->update(['status' => 'LEFT']);

    expect(fbIds('unpaid'))->toBe([$this->zoya->id])
        ->and($this->breakdown->counts($this->user, ['upto' => 'today'], $this->five->id, null, 'section'))
        ->not->toHaveKey($this->sectionB->id);
});

it('reads only the bill lines of the session picked in the top bar', function () {
    // Last year, picked in the top bar: none of this year's lines or
    // payments belong to it (BelongsToSession has no read scope).
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    $columns = $this->breakdown->listColumns(['upto' => 'session'], [$this->asha, $this->bina]);

    expect($columns['Due'][$this->asha->id])->toBe('₹0.00')
        ->and($columns['Paid'][$this->asha->id])->toBe('₹0.00')
        ->and($columns['Balance'][$this->bina->id])->toBe('₹0.00');
});
