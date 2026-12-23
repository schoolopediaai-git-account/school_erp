<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupHead;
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
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| FeeGroupService (owner, 2026-09-25): fee groups - "Fees Master" and "Fees
| Assign" of the school's old ERP.
|
| A group bundles heads, each at its own amount inside the group; students are
| given the whole group, and underneath each head is an ordinary head-wise
| assignment carrying `fee_group_id`.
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

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);
    $this->service = app(FeeGroupService::class);

    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan.
    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);

    // Half-yearly, due on the 10th: Apr, Oct.
    $this->half = $this->fees->savePlan(['code' => 'HLF', 'name' => 'Half-yearly', 'cycle' => FeePlan::TERMLY]);
    $this->fees->generateInstalments($this->half, $this->session, '2026-04-10');

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1, 'amount' => 12000, 'fee_plan_id' => $this->plan->id]);
    $this->computer = $this->fees->saveHead(['code' => 'CMP', 'name' => 'Computer', 'kind_code' => 'OTHER', 'sort_order' => 2, 'amount' => 2400, 'fee_plan_id' => $this->half->id]);
    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission fee', 'kind_code' => 'ADMISSION', 'charge_once' => true, 'sort_order' => 3, 'amount' => 5000, 'fee_plan_id' => $this->plan->id]);
    $this->bus = $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 4, 'amount' => 8000, 'fee_plan_id' => $this->plan->id]);

    $this->travelTo('2026-09-15 10:00:00');
});

function fgEnrol(string $admittedOn, string $first = 'Asha', ?SchoolClass $class = null, bool $section = false): Student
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

/** "CLASS (I-V) FEE": Tuition ₹12,000 (quarterly) and Computer ₹2,400 (half-yearly). */
function fgJunior(): FeeGroup
{
    $group = test()->service->saveGroup(['name' => 'CLASS (I-V) FEE']);
    test()->service->setGroupHead($group, test()->tuition->id);
    test()->service->setGroupHead($group, test()->computer->id);

    return $group;
}

function fgRefusal(callable $call): DomainRefusal
{
    try {
        $call();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected a refusal.');
}

function fgHas(FeeGroup $group, Student $student): array
{
    return test()->service->groupRoster(test()->session, $group->id)->first(fn ($r) => $r['student']->id === $student->id);
}

// ---------------------------------------------------------------- the group

it('adds, renames and lists groups, each head at the head\'s default amount', function () {
    $junior = fgJunior();
    $senior = $this->service->saveGroup(['name' => '  CLASS  (VI-VIII) FEE ']);

    expect($senior->name)->toBe('CLASS (VI-VIII) FEE')
        ->and($senior->sort_order)->toBeGreaterThan($junior->sort_order);

    $groups = $this->service->groups($this->session);

    expect($groups->pluck('name')->all())->toBe(['CLASS (I-V) FEE', 'CLASS (VI-VIII) FEE'])
        ->and($groups[0])->toMatchArray([
            'id' => $junior->id,
            'annual' => 14400.0,
            'ready' => true,
            'not_ready_reason' => null,
            'assigned' => 0,
        ])
        ->and($groups[0]['heads'])->toBe([
            ['head_id' => $this->tuition->id, 'head' => 'Tuition', 'amount' => 12000.0, 'plan' => 'Quarterly', 'charge_once' => false],
            ['head_id' => $this->computer->id, 'head' => 'Computer', 'amount' => 2400.0, 'plan' => 'Half-yearly', 'charge_once' => false],
        ]);

    $renamed = $this->service->saveGroup(['name' => 'CLASS (I-IV) FEE'], $junior);
    expect($renamed->name)->toBe('CLASS (I-IV) FEE')
        ->and(FeeGroup::count())->toBe(2);

    // No session given: the current one.
    expect($this->service->groups()->first()['ready'])->toBeTrue();
});

it('refuses a missing, long or duplicate name', function () {
    fgJunior();

    expect(fgRefusal(fn () => $this->service->saveGroup(['name' => '  ']))->field)->toBe('name')
        ->and(fgRefusal(fn () => $this->service->saveGroup([]))->field)->toBe('name')
        ->and(fgRefusal(fn () => $this->service->saveGroup(['name' => str_repeat('x', 81)]))->field)->toBe('name')
        ->and(fgRefusal(fn () => $this->service->saveGroup(['name' => 'CLASS (I-V) FEE']))->getMessage())
        ->toBe('There is already a fee group called "CLASS (I-V) FEE".');

    // 80 exactly is fine; renaming a group to its own name is fine.
    $long = $this->service->saveGroup(['name' => str_repeat('x', 80)]);
    expect($this->service->saveGroup(['name' => str_repeat('x', 80)], $long)->id)->toBe($long->id);
});

it('sets a head\'s amount in the group, typed with commas or ₹, and the same head differently in two groups', function () {
    $junior = fgJunior();
    $senior = $this->service->saveGroup(['name' => 'CLASS (VI-VIII) FEE']);

    $this->service->setGroupHead($senior, $this->tuition->id, '₹18000');
    $this->service->setGroupHead($junior, $this->computer->id, '3,000');

    $amounts = fn (FeeGroup $g) => $this->service->groups($this->session)->firstWhere('id', $g->id)['heads'];

    expect(array_column($amounts($junior), 'amount', 'head'))->toBe(['Tuition' => 12000.0, 'Computer' => 3000.0])
        ->and(array_column($amounts($senior), 'amount', 'head'))->toBe(['Tuition' => 18000.0])
        // The head's own default is untouched.
        ->and((float) $this->tuition->refresh()->amount)->toBe(12000.0)
        ->and(FeeGroupHead::count())->toBe(3);

    // Setting it again with no amount leaves the group's own amount alone.
    $this->service->setGroupHead($senior, $this->tuition->id);
    expect(array_column($amounts($senior), 'amount', 'head'))->toBe(['Tuition' => 18000.0]);

    // Taking a head out.
    $this->service->removeGroupHead($junior, $this->computer->id);
    expect(array_column($amounts($junior), 'head'))->toBe(['Tuition']);
});

it('refuses a zero, negative, textual or huge amount, an inactive or unknown head, and no default', function () {
    $group = $this->service->saveGroup(['name' => 'G']);

    expect(fgRefusal(fn () => $this->service->setGroupHead($group, $this->tuition->id, '0'))->field)->toBe('amount')
        ->and(fgRefusal(fn () => $this->service->setGroupHead($group, $this->tuition->id, -5))->field)->toBe('amount')
        ->and(fgRefusal(fn () => $this->service->setGroupHead($group, $this->tuition->id, 'twelve'))->field)->toBe('amount')
        ->and(fgRefusal(fn () => $this->service->setGroupHead($group, $this->tuition->id, '99999999'))->field)->toBe('amount')
        ->and(fgRefusal(fn () => $this->service->setGroupHead($group, 999999))->field)->toBe('head');

    $old = $this->fees->saveHead(['code' => 'OLD', 'name' => 'Old head', 'kind_code' => 'OTHER', 'amount' => 100, 'is_active' => false]);
    expect(fgRefusal(fn () => $this->service->setGroupHead($group, $old->id))->field)->toBe('head');

    $blank = $this->fees->saveHead(['code' => 'BLK', 'name' => 'Blank', 'kind_code' => 'OTHER']);
    expect(fgRefusal(fn () => $this->service->setGroupHead($group, $blank->id))->getMessage())
        ->toBe('Blank has no amount set. Type its amount in this group.');

    $this->service->setGroupHead($group, $blank->id, 750);
    expect(FeeGroupHead::where('fee_group_id', $group->id)->count())->toBe(1);
});

it('says why a group is not ready yet', function () {
    $group = $this->service->saveGroup(['name' => 'G']);
    $reason = fn () => $this->service->groups($this->session)->firstWhere('id', $group->id)['not_ready_reason'];

    expect($reason())->toBe('No heads in this group yet');

    // A head with no plan.
    $lab = $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab', 'kind_code' => 'OTHER', 'amount' => 900]);
    $this->service->setGroupHead($group, $lab->id);
    expect($reason())->toBe('Lab has no due dates');

    // A plan not dated this session.
    $monthly = $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);
    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab', 'kind_code' => 'OTHER', 'fee_plan_id' => $monthly->id], $lab);
    expect($reason())->toBe('Lab has no due dates in this session (Monthly)');

    $this->fees->generateInstalments($monthly, $this->session, '2026-04-10');
    expect($reason())->toBeNull();

    // A head retired after it was put in.
    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab', 'kind_code' => 'OTHER', 'is_active' => false], $lab);
    expect($reason())->toBe('Lab is no longer in use');

    // A zero amount written some other way.
    $this->fees->saveHead(['code' => 'LAB', 'name' => 'Lab', 'kind_code' => 'OTHER'], $lab);
    FeeGroupHead::where('fee_group_id', $group->id)->update(['amount' => 0]);
    expect($reason())->toBe('Lab has no amount in this group');

    $summary = $this->service->groupSummary($this->session, $group->id);
    expect($summary['ready'])->toBeFalse()
        ->and($summary['instalments'])->toBe([])
        ->and($summary['not_ready_reason'])->toBe('Lab has no amount in this group');
});

it('sums a group up with its heads split over their own plans, merged by due date', function () {
    $group = fgJunior();

    $summary = $this->service->groupSummary($this->session, $group->id);

    expect($summary)->toMatchArray(['id' => $group->id, 'name' => 'CLASS (I-V) FEE', 'annual' => 14400.0, 'ready' => true, 'not_ready_reason' => null])
        ->and(array_map(fn ($i) => [$i['due_date'], $i['amount'], array_map(fn ($l) => [$l['head'], $l['amount']], $i['lines'])], $summary['instalments']))
        ->toBe([
            ['2026-04-10', 1200.0, [['Computer', 1200.0]]],
            ['2026-04-20', 3000.0, [['Tuition', 3000.0]]],
            ['2026-07-20', 3000.0, [['Tuition', 3000.0]]],
            ['2026-10-10', 1200.0, [['Computer', 1200.0]]],
            ['2026-10-20', 3000.0, [['Tuition', 3000.0]]],
            ['2027-01-20', 3000.0, [['Tuition', 3000.0]]],
        ]);

    // Two heads on one plan share their due dates.
    $this->service->setGroupHead($group, $this->bus->id);
    $april = $this->service->groupSummary($this->session, $group->id)['instalments'][1];

    expect($april['due_date'])->toBe('2026-04-20')
        ->and($april['amount'])->toBe(5000.0)
        ->and(array_column($april['lines'], 'head'))->toBe(['Tuition', 'Transport fee']);

    expect(fgRefusal(fn () => $this->service->groupSummary($this->session, 999999))->field)->toBe('group');
});

// ------------------------------------------------------------------- roster

it('lists the roll for one group: has, partial, billed, paid, locked, and filters', function () {
    $group = fgJunior();

    $asha = fgEnrol('2024-06-01', 'Asha', section: true);
    $bala = fgEnrol('2024-06-01', 'Bala');
    $chetan = fgEnrol('2024-06-01', 'Chetan', $this->six);
    $dev = fgEnrol('2024-06-01', 'Dev');

    // Dev already has Computer on its own, so the group gives him only Tuition.
    app(HeadAssignmentService::class)->sync($this->session, $this->computer->id, [$dev->id], [$dev->id]);

    $result = $this->service->syncGroup($this->session, $group->id, [$asha->id, $chetan->id, $dev->id], [$asha->id, $chetan->id, $dev->id]);
    expect($result['added'])->toBe(3);

    $this->ledger->payment(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->orderBy('instalment_seq')->first(), 1000);

    $roster = $this->service->groupRoster($this->session, $group->id)->keyBy(fn ($r) => $r['student']->first_name);

    expect($roster->keys()->all())->toBe(['Asha', 'Bala', 'Dev', 'Chetan'])
        ->and($roster['Asha'])->toMatchArray(['has' => true, 'partial' => false, 'amount' => 14400.0, 'paid' => 1000.0, 'locked' => true])
        ->and($roster['Asha']['assignment_ids'])->toHaveCount(2)
        ->and($roster['Bala'])->toMatchArray(['has' => false, 'partial' => false, 'amount' => null, 'paid' => 0.0, 'locked' => false, 'assignment_ids' => []])
        ->and($roster['Chetan'])->toMatchArray(['has' => true, 'partial' => false, 'amount' => 14400.0, 'locked' => false])
        ->and($roster['Dev'])->toMatchArray(['has' => true, 'partial' => true, 'amount' => 12000.0, 'locked' => false])
        ->and($roster['Dev']['assignment_ids'])->toHaveCount(1)
        ->and($roster['Asha']['category'])->toBeString()
        ->and($roster['Asha']['enrollment']->relationLoaded('schoolClass'))->toBeTrue();

    $names = fn ($rows) => $rows->map(fn ($r) => $r['student']->first_name)->all();

    Lookup::create(['school_id' => $this->school->id, 'type' => 'house', 'code' => 'TAGORE', 'name' => 'Tagore']);
    app(LookupCatalogue::class)->forget();
    $tagore = app(LookupCatalogue::class)->id('house', 'TAGORE');
    Enrollment::where('student_id', $bala->id)->update(['house_id' => $tagore]);
    $other = collect(app(LookupCatalogue::class)->codes('category'))->reject(fn ($c) => $c === 'GEN')->first();
    Student::whereKey($dev->id)->update(['category_id' => app(LookupCatalogue::class)->id('category', $other)]);

    expect($names($this->service->groupRoster($this->session, $group->id, classId: $this->six->id)))->toBe(['Chetan'])
        ->and($names($this->service->groupRoster($this->session, $group->id, $this->five->id, $this->sectionA->id)))->toBe(['Asha'])
        ->and($names($this->service->groupRoster($this->session, $group->id, categoryCode: $other)))->toBe(['Dev'])
        ->and($names($this->service->groupRoster($this->session, $group->id, categoryCode: 'NOPE')))->toBe([])
        ->and($names($this->service->groupRoster($this->session, $group->id, houseId: $tagore)))->toBe(['Bala'])
        ->and($names($this->service->groupRoster($this->session, $group->id, search: 'bal')))->toBe(['Bala']);
});

it('does not call a continuing student partial for a new-admissions head of the group', function () {
    $group = fgJunior();
    $this->service->setGroupHead($group, $this->admission->id);

    $old = fgEnrol('2024-06-01', 'Asha');
    $new = fgEnrol('2026-04-02', 'Nina');

    $result = $this->service->syncGroup($this->session, $group->id, [$old->id, $new->id], [$old->id, $new->id]);

    expect($result['added'])->toBe(2)
        ->and($result['refused'])->toBe([['student' => 'Asha Test', 'reason' => 'Admission fee is for: New admissions only.']])
        ->and(fgHas($group, $old))->toMatchArray(['has' => true, 'partial' => false, 'amount' => 14400.0])
        ->and(fgHas($group, $new))->toMatchArray(['has' => true, 'partial' => false, 'amount' => 19400.0]);
});

// --------------------------------------------------------------------- sync

it('syncs the ticks: each head at its group amount on its own plan, the unticked taken off, the unlisted untouched', function () {
    $junior = fgJunior();
    $senior = $this->service->saveGroup(['name' => 'CLASS (VI-VIII) FEE']);
    $this->service->setGroupHead($senior, $this->tuition->id, 18000);

    $asha = fgEnrol('2024-06-01', 'Asha');
    $bala = fgEnrol('2024-06-01', 'Bala');
    $chetan = fgEnrol('2024-06-01', 'Chetan');
    $dev = fgEnrol('2024-06-01', 'Dev', $this->six);

    $this->service->syncGroup($this->session, $junior->id, [$chetan->id], [$chetan->id]);
    $this->service->syncGroup($this->session, $senior->id, [$dev->id], [$dev->id]);

    // Class V listed: Asha ticked, Bala left unticked, Chetan unticked. Dev (Class VI) not listed.
    $result = $this->service->syncGroup($this->session, $junior->id, [$asha->id, $bala->id, $chetan->id], [$asha->id]);

    expect($result)->toBe(['added' => 1, 'removed' => 1, 'unchanged' => 1, 'refused' => []])
        ->and(fgHas($junior, $asha)['has'])->toBeTrue()
        ->and(fgHas($junior, $bala)['has'])->toBeFalse()
        ->and(fgHas($junior, $chetan)['has'])->toBeFalse()
        ->and(fgHas($senior, $dev)['has'])->toBeTrue();

    // Asha: Tuition quarterly at 12,000, Computer half-yearly at 2,400, both carrying the group.
    $asha_ = FeeAssignment::where('student_id', $asha->id)->active()->get();
    expect($asha_)->toHaveCount(2)
        ->and($asha_->pluck('fee_group_id')->unique()->all())->toBe([$junior->id])
        ->and((float) FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->sum('gross_amount'))->toBe(12000.0)
        ->and(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->tuition->id)->count())->toBe(4)
        ->and((float) FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->computer->id)->sum('gross_amount'))->toBe(2400.0)
        ->and(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->computer->id)->count())->toBe(2)
        // Dev: the same head at the senior group's amount.
        ->and((float) FeeDemand::where('student_id', $dev->id)->where('status', FeeDemand::OPEN)->sum('gross_amount'))->toBe(18000.0)
        // Chetan's bill is reversed, never deleted, with the reason kept.
        ->and(FeeDemand::where('student_id', $chetan->id)->where('status', '!=', FeeDemand::CANCELLED)->count())->toBe(0)
        ->and(FeeDemand::where('student_id', $chetan->id)->count())->toBe(6)
        ->and($this->ledger->balanceOf($chetan, $this->session->id))->toBe(0.0)
        ->and(FeeAssignment::where('student_id', $chetan->id)->pluck('note')->unique()->all())->toBe(['Unticked on Assign to students by Meera'])
        // One head-wise price per head, amount and plan - reused between students.
        ->and(FeeStructure::where('origin', FeeStructure::ORIGIN_HEAD)->count())->toBe(3);

    expect($this->service->groups($this->session)->pluck('assigned', 'name')->all())
        ->toBe(['CLASS (I-V) FEE' => 1, 'CLASS (VI-VIII) FEE' => 1]);
});

it('changes nothing when the same ticks are synced twice', function () {
    $group = fgJunior();
    $asha = fgEnrol('2024-06-01', 'Asha');
    $bala = fgEnrol('2024-06-01', 'Bala');

    $first = $this->service->syncGroup($this->session, $group->id, [$asha->id, $bala->id], [$asha->id]);
    $demands = FeeDemand::count();
    $entries = FeeLedgerEntry::count();
    $assignments = FeeAssignment::count();

    $second = $this->service->syncGroup($this->session, $group->id, [$asha->id, $bala->id], [$asha->id]);

    expect($first)->toMatchArray(['added' => 1, 'unchanged' => 1])
        ->and($second)->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 2, 'refused' => []])
        ->and(FeeDemand::count())->toBe($demands)
        ->and(FeeLedgerEntry::count())->toBe($entries)
        ->and(FeeAssignment::count())->toBe($assignments);
});

it('refuses to untick a student who has paid on any head of the group', function () {
    $group = fgJunior();
    $asha = fgEnrol('2024-06-01', 'Asha');

    $this->service->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);
    $this->ledger->payment(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->computer->id)->orderBy('instalment_seq')->first(), 500);

    $result = $this->service->syncGroup($this->session, $group->id, [$asha->id], []);

    expect($result)->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 0, 'refused' => [
        ['student' => 'Asha Test', 'reason' => 'Money has already been taken on CLASS (I-V) FEE, so it cannot be taken off here.'],
    ]])
        ->and(FeeAssignment::where('student_id', $asha->id)->active()->count())->toBe(2);
});

it('skips and reports a head the student has from elsewhere, and never bills it twice', function () {
    $junior = fgJunior();
    $other = $this->service->saveGroup(['name' => 'COMPUTER LAB']);
    $this->service->setGroupHead($other, $this->computer->id, 3000);

    $asha = fgEnrol('2024-06-01', 'Asha');
    $bala = fgEnrol('2024-06-01', 'Bala');

    $this->service->syncGroup($this->session, $other->id, [$asha->id], [$asha->id]);
    app(HeadAssignmentService::class)->sync($this->session, $this->tuition->id, [$bala->id], [$bala->id]);

    $result = $this->service->syncGroup($this->session, $junior->id, [$asha->id, $bala->id], [$asha->id, $bala->id]);

    expect($result['added'])->toBe(2)
        ->and($result['refused'])->toBe([
            ['student' => 'Asha Test', 'reason' => 'Already has Computer from COMPUTER LAB.'],
            ['student' => 'Bala Test', 'reason' => 'Already has Tuition at ₹12,000, given on its own.'],
        ])
        ->and(FeeDemand::where('student_id', $asha->id)->where('fee_head_id', $this->computer->id)->where('status', FeeDemand::OPEN)->sum('gross_amount'))->toEqual(3000)
        ->and(FeeDemand::where('student_id', $bala->id)->where('fee_head_id', $this->tuition->id)->where('status', FeeDemand::OPEN)->count())->toBe(4);

    // Synced again: nothing new, nothing reported again.
    expect($this->service->syncGroup($this->session, $junior->id, [$asha->id, $bala->id], [$asha->id, $bala->id]))
        ->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 2, 'refused' => []]);

    // Unticking the junior group takes off only its own heads.
    $this->service->syncGroup($this->session, $junior->id, [$asha->id], []);
    expect(FeeAssignment::where('student_id', $asha->id)->active()->pluck('fee_group_id')->all())->toBe([$other->id]);

    // A head that came with a group cannot be taken off on its own.
    expect(app(HeadAssignmentService::class)->sync($this->session, $this->computer->id, [$asha->id], [])['refused'][0]['reason'])
        ->toBe('Computer came with the fee group "COMPUTER LAB". Take the group off instead.');
});

it('bills a head put in the group later to a student who already has it, at once (owner 2026-11-18)', function () {
    $group = fgJunior();
    $asha = fgEnrol('2024-06-01', 'Asha');

    $this->service->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);
    $this->service->setGroupHead($group, $this->bus->id);

    // Before 2026-11-18 she was left "partial" until the next tick; now the group's students follow.
    expect(fgHas($group, $asha))->toMatchArray(['partial' => false, 'amount' => 22400.0]);

    expect($this->service->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]))
        ->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 1, 'refused' => []]);
});

it('re-bills already-given students who paid nothing on the head when the group amount changes (owner 2026-11-18)', function () {
    $group = fgJunior();
    $asha = fgEnrol('2024-06-01', 'Asha');
    $bala = fgEnrol('2024-06-01', 'Bala');

    $this->service->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);
    $this->service->setGroupHead($group, $this->tuition->id, 16000);
    $this->service->syncGroup($this->session, $group->id, [$bala->id], [$bala->id]);

    // Asha paid nothing, so she follows the new amount, as Bala given it now.
    expect(fgHas($group, $asha)['amount'])->toBe(18400.0)
        ->and(fgHas($group, $bala)['amount'])->toBe(18400.0);
});

it('refuses a student not on the roll, a group that is not ready, an unknown group and a closed session', function () {
    $group = fgJunior();
    $asha = fgEnrol('2024-06-01', 'Asha');
    $gone = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Gone', 'last_name' => 'Away']);

    $result = $this->service->syncGroup($this->session, $group->id, [$asha->id, $gone->id], [$asha->id, $gone->id]);
    expect($result['added'])->toBe(1)
        ->and($result['refused'])->toBe([['student' => 'Gone Away', 'reason' => 'Not on the roll this session.']]);

    $empty = $this->service->saveGroup(['name' => 'EMPTY']);
    $refusal = fgRefusal(fn () => $this->service->syncGroup($this->session, $empty->id, [$asha->id], [$asha->id]));
    expect($refusal->field)->toBe('group')
        ->and($refusal->getMessage())->toBe('EMPTY cannot be assigned yet: no heads in this group yet.');

    expect(fgRefusal(fn () => $this->service->syncGroup($this->session, 999999, [$asha->id], [$asha->id]))->field)->toBe('group');

    // Nothing listed: nothing done.
    expect($this->service->syncGroup($this->session, $group->id, [], []))->toBe(['added' => 0, 'removed' => 0, 'unchanged' => 0, 'refused' => []]);

    $this->session->update(['is_locked' => true]);
    $count = FeeAssignment::count();

    expect(fgRefusal(fn () => $this->service->syncGroup($this->session->refresh(), $group->id, [$asha->id], []))->getMessage())
        ->toContain('session is closed')
        ->and(FeeAssignment::active()->count())->toBe($count);
});

// ------------------------------------------------------------------- delete

it('deletes a group never given to anybody, and retires one that was, freeing its name', function () {
    $never = $this->service->saveGroup(['name' => 'NEVER']);
    $this->service->setGroupHead($never, $this->tuition->id);
    $this->service->deleteGroup($never);

    expect(FeeGroup::find($never->id))->toBeNull()
        ->and(FeeGroupHead::where('fee_group_id', $never->id)->count())->toBe(0);

    $group = fgJunior();
    $asha = fgEnrol('2024-06-01', 'Asha');
    $this->service->syncGroup($this->session, $group->id, [$asha->id], [$asha->id]);

    $this->service->deleteGroup($group);

    expect(FeeGroup::find($group->id)?->is_active)->toBeFalse()
        ->and($this->service->groups($this->session)->pluck('name')->all())->toBe([])
        // Her bill stays exactly as it was, still tied to the group.
        ->and(FeeAssignment::where('student_id', $asha->id)->active()->pluck('fee_group_id')->unique()->all())->toBe([$group->id])
        ->and((float) FeeDemand::where('student_id', $asha->id)->where('status', FeeDemand::OPEN)->sum('gross_amount'))->toBe(14400.0);

    // Retired: out of every screen, not editable, its name free again.
    expect(fgRefusal(fn () => $this->service->groupRoster($this->session, $group->id))->field)->toBe('group')
        ->and(fgRefusal(fn () => $this->service->setGroupHead($group, $this->bus->id))->field)->toBe('group')
        ->and(fgRefusal(fn () => $this->service->saveGroup(['name' => 'X'], $group->refresh()))->field)->toBe('group');

    $again = $this->service->saveGroup(['name' => 'CLASS (I-V) FEE']);
    expect($again->id)->not->toBe($group->id);

    // Retiring the new one too: two retired groups may share a name.
    $bala = fgEnrol('2024-06-01', 'Bala');
    $this->service->setGroupHead($again, $this->bus->id);
    $this->service->syncGroup($this->session, $again->id, [$bala->id], [$bala->id]);
    $this->service->deleteGroup($again);

    expect(FeeGroup::where('name', 'CLASS (I-V) FEE')->where('is_active', false)->count())->toBe(2);
});
