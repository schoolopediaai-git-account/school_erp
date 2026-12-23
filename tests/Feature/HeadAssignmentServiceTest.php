<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeStructure;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeAssignmentService;
use App\Services\FeeCalculationService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| HeadAssignmentService (owner, 2026-09-25): fees given head by head.
|
| The admin picks heads, types an amount, and gives them to the students they
| selected. Underneath each head is an ordinary published add-on version, so
| what the preview says is what the ledger bills, and the collect screen and
| the dues report see it with no change of their own.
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

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->service = app(HeadAssignmentService::class);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1]);
    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission fee', 'kind_code' => 'ADMISSION', 'charge_once' => true, 'sort_order' => 2]);
    $this->bus = $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 3]);

    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan.
    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    $this->travelTo('2026-09-15 10:00:00');
});

function hasEnrol(string $admittedOn, string $first = 'Asha', ?SchoolClass $class = null, bool $section = false): Student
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
        'section_id' => $section ? test()->sectionA->id : null,
        'status' => 'ACTIVE',
    ]);

    return $student;
}

/** What a student was billed on head-wise fees, in the preview's shape. */
function hasBilled(Student $student): array
{
    return FeeDemand::where('student_id', $student->id)
        ->where('status', FeeDemand::OPEN)
        ->with('head')
        ->orderBy('instalment_seq')
        ->orderBy('fee_head_id')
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

function hasShape(array $preview): array
{
    return array_map(fn (array $i) => [
        'due_date' => $i['due_date'],
        'amount' => $i['amount'],
        'heads' => array_map(fn (array $l) => [$l['head'], $l['amount']], $i['lines']),
    ], $preview['instalments']);
}

function hasHeadWise(): int
{
    return FeeStructure::where('origin', FeeStructure::ORIGIN_HEAD)->count();
}

// ------------------------------------------------------------ heads, plans

it('lists every active head, with its kind, charge-once and who it is for', function () {
    $this->fees->saveHead(['code' => 'OLD', 'name' => 'Old head', 'kind_code' => 'OTHER', 'is_active' => false]);

    $heads = $this->service->heads();

    expect($heads->pluck('name')->all())->toBe(['Tuition', 'Admission fee', 'Transport fee'])
        ->and($heads[1])->toMatchArray([
            'id' => $this->admission->id,
            'charge_once' => true,
            'applies_to' => FeeHead::FOR_NEW_ADMISSIONS,
        ])
        ->and($heads[0]['applies_to'])->toBe(FeeHead::FOR_EVERYONE)
        ->and($heads[0]['kind'])->toBeString();
});

it('lists only the plans whose instalments are dated this session', function () {
    $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);

    expect($this->service->plans($this->session)->all())->toBe([[
        'id' => $this->plan->id,
        'name' => 'Quarterly',
        'cycle' => FeePlan::QUARTERLY,
        'instalments' => 4,
        'first_due' => '2026-04-20',
    ]]);
});

// ---------------------------------------------------------------- preview

it('previews the plain split with no student, every head shown', function () {
    $preview = $this->service->preview($this->session, [$this->tuition->id => 40000, $this->admission->id => 15000], $this->plan->id);

    expect($preview['annual'])->toBe(55000.0)
        ->and($preview['per_head'])->toBe([$this->tuition->id => 40000.0, $this->admission->id => 15000.0])
        ->and($preview['skipped_heads'])->toBe([])
        ->and(array_column($preview['instalments'], 'amount'))->toBe([25000.0, 10000.0, 10000.0, 10000.0])
        ->and($preview['instalments'][0]['due_date'])->toBe('2026-04-20');
});

it('previews a continuing student exactly as they are then billed, the new-admission head skipped', function () {
    $student = hasEnrol('2024-06-01');
    $amounts = [$this->tuition->id => 40000, $this->admission->id => 15000];

    $before = [FeeAssignment::count(), FeeDemand::count(), FeeLedgerEntry::count(), hasHeadWise()];
    $preview = $this->service->preview($this->session, $amounts, $this->plan->id, $student);

    expect([FeeAssignment::count(), FeeDemand::count(), FeeLedgerEntry::count(), hasHeadWise()])->toBe($before)
        ->and($preview['annual'])->toBe(40000.0)
        ->and($preview['skipped_heads'])->toBe(['Admission fee']);

    $result = $this->service->assign($this->session, [$student->id], $amounts, $this->plan->id);

    expect($result['assigned'])->toBe(1)
        ->and($result['heads'])->toBe(1)
        ->and($result['skipped'])->toBe([[
            'student' => 'Asha Test', 'head' => 'Admission fee', 'reason' => 'Admission fee is for: New admissions only.',
        ]])
        ->and(hasShape($preview))->toBe(hasBilled($student));
});

it('previews a mid-year joiner from the instalment they join in, and bills a charge-once head once', function () {
    $student = hasEnrol('2026-08-10', 'Bala');
    $amounts = [$this->tuition->id => 40000, $this->admission->id => 15000];

    $preview = $this->service->preview($this->session, $amounts, $this->plan->id, $student);

    expect($preview['instalments'])->toHaveCount(3)
        ->and($preview['instalments'][0]['due_date'])->toBe('2026-08-10')
        ->and($preview['instalments'][0]['amount'])->toBe(25000.0)
        ->and($preview['annual'])->toBe(45000.0)
        ->and($preview['per_head'])->toBe([$this->tuition->id => 30000.0, $this->admission->id => 15000.0]);

    $this->service->assign($this->session, [$student->id], $amounts, $this->plan->id);

    expect(hasShape($preview))->toBe(hasBilled($student))
        ->and(FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->admission->id)->count())->toBe(1);
});

// ----------------------------------------------------------------- assign

it('gives several heads to several students, reusing one version per head, amount and plan', function () {
    $a = hasEnrol('2024-06-01', 'Asha');
    $b = hasEnrol('2024-06-01', 'Bala');

    $result = $this->service->assign($this->session, [$a->id, $b->id], [$this->tuition->id => 40000, $this->bus->id => 12000], $this->plan->id, 'Term start');

    expect($result)->toBe(['assigned' => 2, 'heads' => 4, 'skipped' => []])
        ->and(hasHeadWise())->toBe(2)
        ->and(FeeAssignment::where('student_id', $a->id)->active()->count())->toBe(2)
        ->and((float) FeeDemand::where('student_id', $b->id)->sum('gross_amount'))->toBe(52000.0)
        ->and(FeeAssignment::where('student_id', $a->id)->value('note'))->toBe('Term start');

    // Readable name, marked head-wise, an immutable published add-on.
    $structure = FeeStructure::where('origin', FeeStructure::ORIGIN_HEAD)->whereHas('versions.lines', fn ($q) => $q->where('fee_head_id', $this->bus->id))->first();
    expect($structure->name)->toBe('Transport fee · 12,000 · Quarterly')
        ->and($structure->is_addon)->toBeTrue()
        ->and($structure->versions()->first()->isLocked())->toBeTrue();

    // A later batch at the same amount reuses the same version.
    $c = hasEnrol('2024-06-01', 'Chetan');
    $this->service->assign($this->session, [$c->id], [$this->bus->id => '12,000'], $this->plan->id);

    expect(hasHeadWise())->toBe(2);

    // And a batch at a different amount, for other students, is its own price.
    $d = hasEnrol('2024-06-01', 'Deepa', $this->six);
    $again = $this->service->assign($this->session, [$d->id], [$this->bus->id => 18000], $this->plan->id);

    expect($again['assigned'])->toBe(1)
        ->and(hasHeadWise())->toBe(3)
        ->and((float) FeeDemand::where('student_id', $d->id)->sum('gross_amount'))->toBe(18000.0)
        ->and((float) FeeDemand::where('student_id', $c->id)->sum('gross_amount'))->toBe(12000.0);
});

it('skips and reports a head the student already has, at any amount', function () {
    $a = hasEnrol('2024-06-01', 'Asha');
    $b = hasEnrol('2024-06-01', 'Bala');

    $this->service->assign($this->session, [$a->id], [$this->bus->id => 12000], $this->plan->id);

    $result = $this->service->assign($this->session, [$a->id, $b->id], [$this->bus->id => 15000, $this->tuition->id => 40000], $this->plan->id);

    expect($result['assigned'])->toBe(2)
        ->and($result['heads'])->toBe(3)
        ->and($result['skipped'])->toBe([[
            'student' => 'Asha Test', 'head' => 'Transport fee',
            'reason' => 'Already has Transport fee at ₹12,000. Remove it first to change the amount.',
        ]])
        ->and((float) FeeDemand::where('student_id', $a->id)->where('fee_head_id', $this->bus->id)->sum('gross_amount'))->toBe(12000.0);
});

it('skips a head the old class price list already charges, and leaves that list alone', function () {
    $student = hasEnrol('2024-06-01');

    $structure = $this->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 36000]]);
    $this->fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($version);
    $this->ledger->assignAndBill($student, '2026-09-15', $this->session->id);

    $result = $this->service->assign($this->session, [$student->id], [$this->tuition->id => 40000, $this->bus->id => 12000], $this->plan->id);

    expect($result['heads'])->toBe(1)
        ->and($result['skipped'][0]['reason'])->toBe('Already charged Tuition on the price list "Junior".')
        ->and(FeeAssignment::where('student_id', $student->id)->active()->count())->toBe(2);

    $row = $this->service->roster($this->session)->first();
    expect($row['price_list'])->toBe('Junior')
        ->and(array_column($row['heads'], 'head'))->toBe(['Transport fee']);
});

it('gives a head back after it was removed, on a fresh version', function () {
    $student = hasEnrol('2024-06-01');

    $this->service->assign($this->session, [$student->id], [$this->bus->id => 12000], $this->plan->id);
    $this->service->removeHead($this->session, $this->service->headsFor($this->session, $student->id)->first()['assignment_id'], 'Left the bus');

    $again = $this->service->assign($this->session, [$student->id], [$this->bus->id => 12000], $this->plan->id);

    expect($again['heads'])->toBe(1)
        ->and(hasHeadWise())->toBe(2)
        ->and($this->service->headsFor($this->session, $student->id))->toHaveCount(1);
});

// ----------------------------------------------------------------- roster

it('shows each student with their heads and annual, and filters by head', function () {
    $a = hasEnrol('2024-06-01', 'Asha', section: true);
    $b = hasEnrol('2024-06-01', 'Bala');
    $c = hasEnrol('2026-08-10', 'Chetan', $this->six);

    $this->service->assign($this->session, [$a->id, $b->id], [$this->tuition->id => 40000], $this->plan->id);
    $this->service->assign($this->session, [$a->id, $c->id], [$this->bus->id => 12000], $this->plan->id);

    $roster = $this->service->roster($this->session);

    expect($roster)->toHaveCount(3)
        ->and($roster[0]['student']->id)->toBe($a->id)
        ->and($roster[0]['student']->relationLoaded('photo'))->toBeTrue()
        ->and($roster[0]['enrollment']->relationLoaded('schoolClass'))->toBeTrue()
        ->and(array_column($roster[0]['heads'], 'head'))->toBe(['Tuition', 'Transport fee'])
        ->and($roster[0]['annual'])->toBe(52000.0)
        ->and($roster[0]['is_new'])->toBeFalse()
        ->and($roster[0]['price_list'])->toBeNull()
        // A mid-year joiner is billed three quarters of the bus.
        ->and($roster[2]['is_new'])->toBeTrue()
        ->and($roster[2]['annual'])->toBe(9000.0);

    $onBus = $this->service->roster($this->session, headId: $this->bus->id);
    expect($onBus->map(fn ($r) => $r['student']->id)->all())->toBe([$a->id, $c->id]);

    expect($this->service->roster($this->session, $this->five->id, $this->sectionA->id))->toHaveCount(1)
        ->and($this->service->roster($this->session, search: 'Bala'))->toHaveCount(1);
});

it('lists one student\'s heads with what was billed and paid', function () {
    $student = hasEnrol('2026-08-10');
    $this->service->assign($this->session, [$student->id], [$this->bus->id => 12000], $this->plan->id);

    $demand = FeeDemand::where('student_id', $student->id)->orderBy('instalment_seq')->first();
    $this->ledger->payment($demand, 1000);

    $heads = $this->service->headsFor($this->session, $student->id);

    expect($heads)->toHaveCount(1)
        ->and($heads[0])->toMatchArray([
            'head_id' => $this->bus->id,
            'head' => 'Transport fee',
            'annual' => 12000.0,
            'billed' => 9000.0,
            'paid' => 1000.0,
            'plan' => 'Quarterly',
            'assigned_on' => '2026-09-15',
        ]);
});

// ----------------------------------------------------------------- remove

it('removes a head with a reason, reversing its bill', function () {
    $student = hasEnrol('2024-06-01');
    $this->service->assign($this->session, [$student->id], [$this->bus->id => 12000], $this->plan->id);
    $id = $this->service->headsFor($this->session, $student->id)->first()['assignment_id'];

    expect(fn () => $this->service->removeHead($this->session, $id, '  '))->toThrow(DomainRefusal::class, 'Say why');

    $this->service->removeHead($this->session, $id, 'Stopped using the bus');

    expect(FeeAssignment::find($id)->status)->toBe(FeeAssignment::CANCELLED)
        ->and($this->ledger->balanceOf($student, $this->session->id))->toBe(0.0)
        ->and($this->service->headsFor($this->session, $student->id))->toHaveCount(0);
});

it('refuses to remove a head once money was taken on it', function () {
    $student = hasEnrol('2024-06-01');
    $this->service->assign($this->session, [$student->id], [$this->bus->id => 12000], $this->plan->id);
    $id = $this->service->headsFor($this->session, $student->id)->first()['assignment_id'];

    $this->ledger->payment(FeeDemand::where('fee_assignment_id', $id)->first(), 1000);

    expect(fn () => $this->service->removeHead($this->session, $id, 'Mistake'))
        ->toThrow(DomainRefusal::class, 'Money has already been taken against Transport fee');

    expect(FeeAssignment::find($id)->status)->toBe(FeeAssignment::ACTIVE);
});

// --------------------------------------------------------------- refusals

it('refuses a closed session, a bad amount, no heads, and a bad plan', function () {
    $student = hasEnrol('2024-06-01');
    $ok = [$this->bus->id => 12000];

    $refused = function (callable $call): DomainRefusal {
        try {
            $call();
        } catch (DomainRefusal $refusal) {
            return $refusal;
        }

        throw new RuntimeException('Expected a refusal.');
    };

    expect($refused(fn () => $this->service->assign($this->session, [$student->id], [$this->bus->id => 0], $this->plan->id))->field)
        ->toBe("amounts.{$this->bus->id}")
        ->and($refused(fn () => $this->service->assign($this->session, [$student->id], [$this->bus->id => 'abc'], $this->plan->id))->getMessage())
        ->toBe('Type the amount for Transport fee in rupees.')
        ->and($refused(fn () => $this->service->assign($this->session, [$student->id], [], $this->plan->id))->field)->toBe('heads')
        ->and($refused(fn () => $this->service->assign($this->session, [], $ok, $this->plan->id))->field)->toBe('students')
        ->and($refused(fn () => $this->service->assign($this->session, [$student->id], $ok, 999999))->field)->toBe('planId');

    // A plan with no dates: the billing's own message.
    $monthly = $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);
    expect($refused(fn () => $this->service->preview($this->session, $ok, $monthly->id))->getMessage())
        ->toBe('Instalment 1 of "Monthly" has no due date for this session yet. Set the plan dates before billing.');

    // An inactive head.
    $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'is_active' => false], $this->bus);
    expect($refused(fn () => $this->service->assign($this->session, [$student->id], $ok, $this->plan->id))->getMessage())
        ->toContain('no longer in use');

    // A student not on the roll this session.
    $gone = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Gone', 'last_name' => 'Away']);
    expect($refused(fn () => $this->service->assign($this->session, [$gone->id], [$this->tuition->id => 100], $this->plan->id))->getMessage())
        ->toBe('Gone Away is not on the roll this session.');

    // A closed session.
    $this->session->update(['is_locked' => true]);
    expect($refused(fn () => $this->service->assign($this->session->refresh(), [$student->id], [$this->tuition->id => 100], $this->plan->id))->getMessage())
        ->toContain('session is closed')
        ->and($refused(fn () => $this->service->removeHead($this->session, 1, 'x'))->getMessage())->toContain('session is closed');

    expect(FeeAssignment::count())->toBe(0)
        ->and(hasHeadWise())->toBe(0);
});

// ------------------------------------------------------- the rest of fees

it('shows head-wise demands on the collect screen quote and the dues report', function () {
    $student = hasEnrol('2024-06-01');
    $this->service->assign($this->session, [$student->id], [$this->tuition->id => 40000, $this->bus->id => 12000], $this->plan->id);

    $quote = app(FeeCalculationService::class)->quote($student, '2026-09-15', $this->session->id);

    // April and July quarters are due (and fined, perhaps); October and January are not yet.
    expect(collect($quote['lines'])->pluck('head')->unique()->sort()->values()->all())->toBe(['Transport fee', 'Tuition'])
        ->and(collect($quote['lines'])->sum('gross'))->toBe(52000.0);

    $dues = app(FeeReportService::class)->dues([], '2026-09-15', $this->session->id);
    expect($dues->firstWhere('student_id', $student->id))->not->toBeNull();
});

it('keeps head-wise structures out of the add-on picker', function () {
    $student = hasEnrol('2024-06-01');
    $this->service->assign($this->session, [$student->id], [$this->bus->id => 12000], $this->plan->id);

    expect(app(FeeAssignmentService::class)->liveAddons($this->session))->toHaveCount(0);
});

// ------------------------------------ one head, synced from tick boxes

/** Give a head its amount and plan, as Fee setup step 1 does. */
function hasReady(FeeHead $head, mixed $amount, ?int $planId = null): FeeHead
{
    return test()->fees->saveHead([
        'code' => $head->code,
        'name' => $head->name,
        'kind_code' => $head->kind_code,
        'applies_to_code' => $head->applies_to_code,
        'charge_once' => $head->charge_once,
        'sort_order' => $head->sort_order,
        'amount' => $amount,
        'fee_plan_id' => $planId ?? test()->plan->id,
    ], $head);
}

function hasRefusal(callable $call): DomainRefusal
{
    try {
        $call();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected a refusal.');
}

function hasOldPriceList(Student $student, int $busAmount): void
{
    $structure = test()->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior', 'fee_plan_id' => test()->plan->id]);
    $version = test()->fees->draftVersion($structure, '2026-04-01');
    test()->fees->setLines($version, [['head_code' => 'BUS', 'amount' => $busAmount]]);
    test()->fees->setScopes($version, [['school_class_id' => test()->five->id]]);
    test()->fees->publish($version);
    test()->ledger->assignAndBill($student, '2026-09-15', test()->session->id);
}

it('says which heads are ready to assign: an amount and a plan dated this session', function () {
    hasReady($this->bus, '12,000');
    $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1, 'amount' => 40000], $this->tuition);

    // A plan with no dates this session does not make a head ready.
    $monthly = $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);
    hasReady($this->admission, 15000, $monthly->id);

    $heads = $this->service->heads()->keyBy('id');

    expect($heads[$this->bus->id])->toMatchArray(['amount' => 12000.0, 'plan_id' => $this->plan->id, 'plan' => 'Quarterly', 'ready' => true])
        ->and($heads[$this->tuition->id])->toMatchArray(['amount' => 40000.0, 'plan_id' => null, 'plan' => null, 'ready' => false])
        ->and($heads[$this->admission->id])->toMatchArray(['plan' => 'Monthly', 'ready' => false]);

    // Dated now: ready.
    $this->fees->generateInstalments($monthly, $this->session, '2026-04-10');
    expect($this->service->heads()->firstWhere('id', $this->admission->id)['ready'])->toBeTrue();
});

it('sums a head up with its plain split, or says why it is not ready', function () {
    hasReady($this->bus, 12000);
    hasReady($this->admission, 15000);

    $bus = $this->service->headSummary($this->session, $this->bus->id);

    expect($bus)->toMatchArray([
        'id' => $this->bus->id, 'name' => 'Transport fee', 'amount' => 12000.0, 'charge_once' => false,
        'applies_to' => FeeHead::FOR_EVERYONE, 'plan' => 'Quarterly', 'ready' => true,
        'annual' => 12000.0, 'not_ready_reason' => null,
    ])
        ->and($bus['instalments'])->toBe([
            ['name' => 'Quarter 1', 'due_date' => '2026-04-20', 'amount' => 3000.0],
            ['name' => 'Quarter 2', 'due_date' => '2026-07-20', 'amount' => 3000.0],
            ['name' => 'Quarter 3', 'due_date' => '2026-10-20', 'amount' => 3000.0],
            ['name' => 'Quarter 4', 'due_date' => '2027-01-20', 'amount' => 3000.0],
        ]);

    // A charge-once head falls on the first instalment only.
    $admission = $this->service->headSummary($this->session, $this->admission->id);
    expect($admission['charge_once'])->toBeTrue()
        ->and($admission['applies_to'])->toBe(FeeHead::FOR_NEW_ADMISSIONS)
        ->and($admission['instalments'])->toBe([['name' => 'Quarter 1', 'due_date' => '2026-04-20', 'amount' => 15000.0]])
        ->and($admission['annual'])->toBe(15000.0);

    $tuition = $this->service->headSummary($this->session, $this->tuition->id);
    expect($tuition)->toMatchArray(['ready' => false, 'amount' => null, 'instalments' => [], 'annual' => 0.0, 'not_ready_reason' => 'No amount set']);

    $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'amount' => 40000], $this->tuition);
    expect($this->service->headSummary($this->session, $this->tuition->id))
        ->toMatchArray(['ready' => false, 'amount' => 40000.0, 'annual' => 40000.0, 'not_ready_reason' => 'No due dates chosen']);

    expect(hasRefusal(fn () => $this->service->headSummary($this->session, 999999))->field)->toBe('head');
});

it('lists the roll for one head: who has it, what they were billed and paid, and who is locked', function () {
    hasReady($this->bus, 12000);

    $asha = hasEnrol('2024-06-01', 'Asha', section: true);
    $bala = hasEnrol('2024-06-01', 'Bala');
    $chetan = hasEnrol('2026-08-10', 'Chetan', $this->six);
    $dev = hasEnrol('2024-06-01', 'Dev');

    $this->service->sync($this->session, $this->bus->id, [$asha->id, $bala->id, $chetan->id], [$asha->id, $chetan->id]);

    // Money taken on the bus fee of Asha: she can no longer be unticked.
    $this->ledger->payment(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->bus->id)->orderBy('instalment_seq')->first(), 1000);

    // The old class price list of Dev charges the bus fee.
    hasOldPriceList($dev, 8000);

    $roster = $this->service->headRoster($this->session, $this->bus->id)->keyBy(fn ($r) => $r['student']->first_name);

    expect($roster->keys()->all())->toBe(['Asha', 'Bala', 'Dev', 'Chetan'])
        ->and($roster['Asha'])->toMatchArray(['has' => true, 'amount' => 12000.0, 'paid' => 1000.0, 'locked' => true, 'via_price_list' => null])
        ->and($roster['Asha']['category'])->toBeString()
        ->and($roster['Asha']['assignment_id'])->toBeInt()
        ->and($roster['Bala'])->toMatchArray(['has' => false, 'assignment_id' => null, 'amount' => null, 'paid' => 0.0, 'locked' => false, 'via_price_list' => null])
        // A mid-year joiner was billed three quarters.
        ->and($roster['Chetan'])->toMatchArray(['has' => true, 'amount' => 9000.0, 'paid' => 0.0, 'locked' => false])
        ->and($roster['Dev'])->toMatchArray(['has' => true, 'amount' => 8000.0, 'locked' => true, 'via_price_list' => 'Junior'])
        ->and($roster['Asha']['student']->relationLoaded('photo'))->toBeTrue()
        ->and($roster['Asha']['enrollment']->relationLoaded('schoolClass'))->toBeTrue()
        ->and($roster['Asha']['enrollment']->relationLoaded('section'))->toBeTrue();

    // Filters: class, section, category, house, search.
    $names = fn ($rows) => $rows->map(fn ($r) => $r['student']->first_name)->all();

    Lookup::create(['school_id' => $this->school->id, 'type' => 'house', 'code' => 'TAGORE', 'name' => 'Tagore']);
    app(LookupCatalogue::class)->forget();
    $tagore = app(LookupCatalogue::class)->id('house', 'TAGORE');
    Enrollment::where('student_id', $bala->id)->update(['house_id' => $tagore]);
    $other = collect(app(LookupCatalogue::class)->codes('category'))->reject(fn ($c) => $c === 'GEN')->first();
    Student::whereKey($dev->id)->update(['category_id' => app(LookupCatalogue::class)->id('category', $other)]);

    expect($names($this->service->headRoster($this->session, $this->bus->id, classId: $this->six->id)))->toBe(['Chetan'])
        ->and($names($this->service->headRoster($this->session, $this->bus->id, $this->five->id, $this->sectionA->id)))->toBe(['Asha'])
        ->and($names($this->service->headRoster($this->session, $this->bus->id, categoryCode: $other)))->toBe(['Dev'])
        ->and($names($this->service->headRoster($this->session, $this->bus->id, categoryCode: 'NOPE')))->toBe([])
        ->and($names($this->service->headRoster($this->session, $this->bus->id, houseId: $tagore)))->toBe(['Bala'])
        ->and($this->service->headRoster($this->session, $this->bus->id, houseId: $tagore)->first()['house'])->toBe('Tagore')
        ->and($names($this->service->headRoster($this->session, $this->bus->id, search: 'bal')))->toBe(['Bala']);
});

it('orders the roll by class, section, roll number as a number, then name', function () {
    hasReady($this->bus, 12000);

    $ten = hasEnrol('2024-06-01', 'Anil');
    $two = hasEnrol('2024-06-01', 'Zara');
    hasEnrol('2024-06-01', 'Bina');
    Enrollment::where('student_id', $ten->id)->update(['roll_no' => '10']);
    Enrollment::where('student_id', $two->id)->update(['roll_no' => '2']);

    expect($this->service->headRoster($this->session, $this->bus->id)->map(fn ($r) => $r['student']->first_name)->all())
        ->toBe(['Zara', 'Anil', 'Bina']);
});

it('syncs the ticks: adds the ticked, removes the unticked, leaves the rest and the unlisted alone', function () {
    hasReady($this->bus, 12000);

    $asha = hasEnrol('2024-06-01', 'Asha');
    $bala = hasEnrol('2024-06-01', 'Bala');
    $chetan = hasEnrol('2024-06-01', 'Chetan');
    $dev = hasEnrol('2024-06-01', 'Dev', $this->six);

    // Chetan and Dev already have it.
    $this->service->sync($this->session, $this->bus->id, [$chetan->id, $dev->id], [$chetan->id, $dev->id]);

    // Class V listed: Asha ticked, Bala left unticked, Chetan unticked. Dev (Class VI) is not listed.
    $result = $this->service->sync($this->session, $this->bus->id, [$asha->id, $bala->id, $chetan->id], [$asha->id]);

    expect($result)->toBe(['added' => 1, 'removed' => 1, 'unchanged' => 1, 'refused' => []]);

    $has = fn (Student $s) => $this->service->headRoster($this->session, $this->bus->id)->first(fn ($r) => $r['student']->id === $s->id)['has'];

    expect($has($asha))->toBeTrue()
        ->and($has($bala))->toBeFalse()
        ->and($has($chetan))->toBeFalse()
        ->and($has($dev))->toBeTrue()
        // Billed at the head's amount, on the head's plan.
        ->and((float) FeeDemand::where('student_id', $asha->id)->where('status', FeeDemand::OPEN)->sum('gross_amount'))->toBe(12000.0)
        ->and(FeeDemand::where('student_id', $asha->id)->count())->toBe(4)
        // The bill of Chetan is reversed, never deleted, with the reason kept.
        ->and(FeeDemand::where('student_id', $chetan->id)->where('status', FeeDemand::CANCELLED)->count())->toBe(4)
        ->and($this->ledger->balanceOf($chetan, $this->session->id))->toBe(0.0)
        ->and(FeeAssignment::where('student_id', $chetan->id)->value('note'))->toStartWith('Unticked on Assign to students by ')
        // One head-wise price for everybody at this amount on this plan.
        ->and(hasHeadWise())->toBe(1);
});

it('changes nothing when the same ticks are synced twice', function () {
    hasReady($this->bus, 12000);
    $asha = hasEnrol('2024-06-01', 'Asha');
    $bala = hasEnrol('2024-06-01', 'Bala');

    $first = $this->service->sync($this->session, $this->bus->id, [$asha->id, $bala->id], [$asha->id]);
    $demands = FeeDemand::count();
    $entries = FeeLedgerEntry::count();

    $second = $this->service->sync($this->session, $this->bus->id, [$asha->id, $bala->id], [$asha->id]);

    expect($first)->toMatchArray(['added' => 1, 'unchanged' => 1])
        ->and($second)->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 2, 'refused' => []])
        ->and(FeeDemand::count())->toBe($demands)
        ->and(FeeLedgerEntry::count())->toBe($entries);
});

it('refuses to untick a student who has paid on the head, or whose old price list charges it', function () {
    hasReady($this->bus, 12000);
    $asha = hasEnrol('2024-06-01', 'Asha');
    $dev = hasEnrol('2024-06-01', 'Dev');

    $this->service->sync($this->session, $this->bus->id, [$asha->id], [$asha->id]);
    $this->ledger->payment(FeeDemand::where('student_id', $asha->id)->orderBy('instalment_seq')->first(), 1000);

    hasOldPriceList($dev, 8000);

    $result = $this->service->sync($this->session, $this->bus->id, [$asha->id, $dev->id], []);

    expect($result['removed'])->toBe(0)
        ->and($result['refused'])->toBe([
            ['student' => 'Asha Test', 'reason' => 'Money has already been taken on Transport fee, so it cannot be taken off here.'],
            ['student' => 'Dev Test', 'reason' => 'Transport fee is charged on the price list "Junior", so it cannot be taken off here.'],
        ])
        ->and(FeeAssignment::where('student_id', $asha->id)->active()->count())->toBe(1)
        ->and(FeeAssignment::where('student_id', $dev->id)->active()->count())->toBe(1);

    // Ticked, the price-list student is simply unchanged - never billed twice.
    expect($this->service->sync($this->session, $this->bus->id, [$dev->id], [$dev->id]))
        ->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 1, 'refused' => []]);
});

it('refuses a ticked student the head bills nothing, and one not on the roll', function () {
    hasReady($this->admission, 15000);
    $old = hasEnrol('2024-06-01', 'Asha');
    $new = hasEnrol('2026-04-02', 'Nina');
    $gone = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Gone', 'last_name' => 'Away']);

    $result = $this->service->sync($this->session, $this->admission->id, [$old->id, $new->id, $gone->id], [$old->id, $new->id, $gone->id]);

    expect($result['added'])->toBe(1)
        ->and($result['refused'])->toBe([
            ['student' => 'Asha Test', 'reason' => 'Admission fee is for: New admissions only.'],
            ['student' => 'Gone Away', 'reason' => 'Not on the roll this session.'],
        ])
        ->and(FeeAssignment::where('student_id', $old->id)->count())->toBe(0)
        ->and(FeeAssignment::where('student_id', $new->id)->active()->count())->toBe(1);
});

it('refuses the whole sync for a head that is not ready, and in a closed session', function () {
    $asha = hasEnrol('2024-06-01', 'Asha');

    $refusal = hasRefusal(fn () => $this->service->sync($this->session, $this->bus->id, [$asha->id], [$asha->id]));
    expect($refusal->field)->toBe('head')
        ->and($refusal->getMessage())->toBe('Transport fee cannot be assigned yet: no amount set. Set it in Fee setup.');

    $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'amount' => 12000], $this->bus);
    expect(hasRefusal(fn () => $this->service->sync($this->session, $this->bus->id, [$asha->id], [$asha->id]))->getMessage())
        ->toContain('no due dates chosen');

    expect(hasRefusal(fn () => $this->service->sync($this->session, 999999, [$asha->id], [$asha->id]))->field)->toBe('head');

    hasReady($this->bus, 12000);
    $this->session->update(['is_locked' => true]);

    expect(hasRefusal(fn () => $this->service->sync($this->session->refresh(), $this->bus->id, [$asha->id], [$asha->id]))->getMessage())
        ->toContain('session is closed');

    expect(FeeAssignment::count())->toBe(0);
});
