<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeStructureVersion;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeAssignmentService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| FeeAssignmentService, below the screen (M08-23).
|
| The preview a clerk sees before putting a child on a price list must be the
| bill the child then gets - same instalments, same amounts, same due dates -
| so it is read from the plan raiseDemands writes. And add-ons (the bus) sit
| on top of the price list: added and taken off one child at a time, never
| mistaken for the list itself, never cancelled when the list changes.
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

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->service = app(FeeAssignmentService::class);

    $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission fee', 'kind_code' => 'ADMISSION', 'charge_once' => true]);
    $this->fees->saveHead(['code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT']);

    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan.
    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    $this->junior = fasList('JUNIOR', 'Junior', [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'ADM', 'amount' => 15000, 'instalment_seq' => 1],
    ], $this->five);

    $this->senior = fasList('SENIOR', 'Senior', [['head_code' => 'TUI', 'amount' => 48000]], $this->five, specific: false);

    $this->bus = fasList('BUSA', 'Bus route A', [['head_code' => 'BUS', 'amount' => 12000]], null);
    $this->hostel = fasList('HOSTEL', 'Hostel', [['head_code' => 'BUS', 'amount' => 30000]], null);

    $this->travelTo('2026-09-15 10:00:00');
});

/**
 * A published price list; an add-on when no class is given.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function fasList(string $code, string $name, array $lines, ?SchoolClass $class, bool $specific = true): FeeStructureVersion
{
    $fees = test()->fees;
    $structure = $fees->saveStructure([
        'code' => $code, 'name' => $name, 'fee_plan_id' => test()->plan->id, 'is_addon' => $class === null,
    ]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, $lines);

    if ($class !== null) {
        // Senior covers Class V less specifically (any class) so Junior is the match.
        $fees->setScopes($version, [$specific ? ['school_class_id' => $class->id] : ['school_class_id' => null]]);
    }

    $fees->publish($version);

    return $version->refresh();
}

function fasEnrol(string $admittedOn, string $first = 'Asha'): Student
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
        'school_class_id' => test()->five->id,
        'status' => 'ACTIVE',
    ]);

    return $student;
}

/** What was actually billed, in the preview's shape. */
function fasBilled(FeeAssignment $assignment): array
{
    return FeeDemand::where('fee_assignment_id', $assignment->id)
        ->with('head')
        ->orderBy('instalment_seq')
        ->orderBy('id')
        ->get()
        ->groupBy('instalment_seq')
        ->map(fn ($demands) => [
            'due_date' => $demands->first()->due_date->toDateString(),
            'amount' => round((float) $demands->sum('gross_amount'), 2),
            'heads' => $demands->map(fn (FeeDemand $d) => [$d->head->name, (float) $d->gross_amount])->all(),
        ])
        ->values()
        ->all();
}

function fasShape(array $preview): array
{
    return array_map(fn (array $i) => [
        'due_date' => $i['due_date'],
        'amount' => $i['amount'],
        'heads' => array_map(fn (array $l) => [$l['head'], $l['amount']], $i['lines']),
    ], $preview['instalments']);
}

// ---------------------------------------------------------------- preview

it('previews a continuing student exactly as they are then billed, admission fee skipped', function () {
    $student = fasEnrol('2024-06-01');

    $preview = $this->service->preview($this->session, $student, $this->junior->id);

    expect($preview['version_id'])->toBe($this->junior->id)
        ->and($preview['name'])->toBe('Junior')
        ->and($preview['annual'])->toBe(40000.0)
        ->and($preview['skipped_heads'])->toBe(['Admission fee'])
        ->and($preview['instalments'])->toHaveCount(4)
        ->and($preview['instalments'][0]['name'])->toBeString()
        ->and($preview['first_due'])->toBe('2026-04-20')
        ->and($preview['first_amount'])->toBe(10000.0);

    $assignment = $this->service->change($this->session, $student, $this->junior->id, 'Test');

    expect(fasShape($preview))->toBe(fasBilled($assignment))
        ->and((float) FeeDemand::where('fee_assignment_id', $assignment->id)->sum('gross_amount'))->toBe($preview['annual']);
});

it('previews a mid-year new admission from the joining instalment, admission fee moved there', function () {
    $student = fasEnrol('2026-08-10', 'Bala');

    $preview = $this->service->preview($this->session, $student, $this->junior->id);

    // Joins in the July quarter: three quarters of tuition plus the admission
    // fee, first due the day they joined rather than 20 July.
    expect($preview['skipped_heads'])->toBe([])
        ->and($preview['instalments'])->toHaveCount(3)
        ->and($preview['first_due'])->toBe('2026-08-10')
        ->and($preview['first_amount'])->toBe(25000.0)
        ->and($preview['annual'])->toBe(45000.0);

    $raised = $this->ledger->assignAndBill($student, '2026-09-15', $this->session->id);
    $assignment = FeeAssignment::findOrFail($raised->first()->fee_assignment_id);

    expect(fasShape($preview))->toBe(fasBilled($assignment));
});

it('writes nothing when previewing', function () {
    $student = fasEnrol('2024-06-01');

    $before = [FeeAssignment::count(), FeeDemand::count(), FeeLedgerEntry::count()];

    $this->service->preview($this->session, $student, $this->junior->id);
    $this->service->preview($this->session, $student, $this->bus->id);

    expect([FeeAssignment::count(), FeeDemand::count(), FeeLedgerEntry::count()])->toBe($before)
        ->and($this->junior->refresh()->isLocked())->toBeFalse();
});

it('previews an add-on too, and refuses a version that is not live this session', function () {
    $student = fasEnrol('2024-06-01');

    expect($this->service->preview($this->session, $student, $this->bus->id)['annual'])->toBe(12000.0);

    $draft = $this->fees->draftVersion($this->junior->structure, '2026-10-01');

    expect(fn () => $this->service->preview($this->session, $student, $draft->id))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->preview($this->session, $student, 999999))->toThrow(DomainRefusal::class);
});

// ----------------------------------------------------------------- add-ons

it('lists the live add-ons, not the ordinary lists', function () {
    $addons = $this->service->liveAddons($this->session);

    expect($addons->all())->toBe([
        ['id' => $this->bus->id, 'name' => 'Bus route A', 'annual' => 12000.0],
        ['id' => $this->hostel->id, 'name' => 'Hostel', 'annual' => 30000.0],
    ])
        ->and($this->service->liveLists($this->session)->pluck('name')->all())->toBe(['Junior', 'Senior']);
});

it('adds an add-on and bills it, once, however often it is asked', function () {
    $student = fasEnrol('2024-06-01');

    $first = $this->service->addAddon($this->session, $student, $this->bus->id);
    $again = $this->service->addAddon($this->session, $student, $this->bus->id);

    expect($again->id)->toBe($first->id)
        ->and($first->source)->toBe(FeeAssignment::MANUAL)
        ->and(FeeAssignment::where('student_id', $student->id)->count())->toBe(1)
        ->and(FeeDemand::where('fee_assignment_id', $first->id)->count())->toBe(4)
        ->and((float) FeeDemand::where('fee_assignment_id', $first->id)->sum('gross_amount'))->toBe(12000.0)
        ->and(FeeLedgerEntry::ofType(FeeLedgerEntry::CHARGE)->count())->toBe(4);

    $mine = $this->service->addonsFor($this->session, $student->id);

    expect($mine)->toHaveCount(1)
        ->and($mine->first()->relationLoaded('version'))->toBeTrue()
        ->and($mine->first()->version->structure->name)->toBe('Bus route A');
});

it('refuses an ordinary list as an add-on, a closed session, and a child not on the roll', function () {
    $student = fasEnrol('2024-06-01');

    expect(fn () => $this->service->addAddon($this->session, $student, $this->junior->id))
        ->toThrow(DomainRefusal::class, 'Pick an add-on that is live this session.');

    $stranger = Student::factory()->admittedOn('2024-06-01')->create(['school_id' => $this->school->id, 'category_code' => 'GEN']);

    expect(fn () => $this->service->addAddon($this->session, $stranger, $this->bus->id))
        ->toThrow(DomainRefusal::class, 'is not on the roll this session');

    $this->session->update(['is_locked' => true]);

    expect(fn () => $this->service->addAddon($this->session->refresh(), $student, $this->bus->id))
        ->toThrow(DomainRefusal::class, 'is closed');

    expect(FeeAssignment::count())->toBe(0);
});

it('takes an add-on off with a reason, reversing its charges', function () {
    $student = fasEnrol('2024-06-01');
    $bus = $this->service->addAddon($this->session, $student, $this->bus->id);

    expect(fn () => $this->service->removeAddon($this->session, $bus, '   '))->toThrow(DomainRefusal::class);

    $gone = $this->service->removeAddon($this->session, $bus, 'Stopped using the bus');

    expect($gone->status)->toBe(FeeAssignment::CANCELLED)
        ->and($gone->note)->toBe('Stopped using the bus')
        ->and($this->ledger->balanceOf($student, $this->session->id))->toBe(0.0)
        ->and($this->service->addonsFor($this->session, $student->id))->toHaveCount(0);
});

it('refuses to take an add-on off once money has been taken on it', function () {
    $student = fasEnrol('2024-06-01');
    $bus = $this->service->addAddon($this->session, $student, $this->bus->id);

    $this->ledger->payment($bus->demands()->first(), 1000);

    expect(fn () => $this->service->removeAddon($this->session, $bus->refresh(), 'Left the route'))
        ->toThrow(DomainRefusal::class, 'Refund it');

    expect($bus->refresh()->isActive())->toBeTrue();
});

it('will not take the price list off through removeAddon, nor an add-on through remove', function () {
    $student = fasEnrol('2024-06-01');
    $list = $this->service->change($this->session, $student, $this->junior->id, 'Test');
    $bus = $this->service->addAddon($this->session, $student, $this->bus->id);

    expect(fn () => $this->service->removeAddon($this->session, $list, 'x'))->toThrow(DomainRefusal::class, 'not an add-on')
        ->and(fn () => $this->service->remove($this->session, $bus, 'x'))->toThrow(DomainRefusal::class, 'is an add-on');
});

// ---------------------------------------- add-ons and the current price list

it('never shows an add-on as the current list, and change or remove of the list leaves it alone', function () {
    $student = fasEnrol('2024-06-01');

    $bus = $this->service->addAddon($this->session, $student, $this->bus->id);

    // Only on the bus: no price list yet.
    expect($this->service->currentFor($this->session, $student->id))->toBeNull();

    $row = $this->service->roster($this->session)->firstWhere('student_id', $student->id);

    expect($row['current'])->toBeNull()
        ->and($row['state'])->toBe(FeeAssignmentService::NOT_ASSIGNED)
        ->and($row['addons'])->toBe(['Bus route A']);

    // The bus does not count as "already on a list" for Assign matching.
    $result = $this->service->assignMatching($this->session, [$student->id]);
    expect($result['assigned'])->toBe(1);

    $junior = $this->service->currentFor($this->session, $student->id);
    expect($junior->fee_structure_version_id)->toBe($this->junior->id);

    $senior = $this->service->change($this->session, $student, $this->senior->id, 'Moved up');
    expect($junior->refresh()->isActive())->toBeFalse()
        ->and($bus->refresh()->isActive())->toBeTrue()
        ->and($this->service->currentFor($this->session, $student->id)->id)->toBe($senior->id);

    $this->service->remove($this->session, $senior, 'Left the scheme');
    expect($bus->refresh()->isActive())->toBeTrue()
        ->and($this->service->currentFor($this->session, $student->id))->toBeNull()
        ->and($this->service->addonsFor($this->session, $student->id)->pluck('id')->all())->toBe([$bus->id]);
});

it('carries each student’s add-ons on the roster, and an empty list for the rest', function () {
    $asha = fasEnrol('2024-06-01', 'Asha');
    $bala = fasEnrol('2024-06-01', 'Bala');

    $this->service->addAddon($this->session, $asha, $this->bus->id);
    $this->service->addAddon($this->session, $asha, $this->hostel->id);

    $rows = $this->service->roster($this->session)->keyBy('student_id');

    expect($rows[$asha->id]['addons'])->toBe(['Bus route A', 'Hostel'])
        ->and($rows[$bala->id]['addons'])->toBe([])
        ->and(array_keys($rows[$bala->id]))->toBe([
            'student_id', 'enrollment_id', 'name', 'admission_no', 'roll_no', 'class', 'category',
            'current', 'matching', 'problem', 'state', 'addons',
        ]);
});
