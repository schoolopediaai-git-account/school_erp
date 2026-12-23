<?php

use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeOneOffChargeService;
use App\Services\FeeOverviewService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| The dashboard's student tile and fee card (owner, 2026-11-24): every count
| and amount agrees across pages. Both read the one roll rule
| (Enrollment::onRoll), and the fee card's billed / collected / owed come from
| one population and one line set, one-off lines included.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    // Quarterly, due on the 20th: Apr, Jul, Oct, Jan - ₹3,000 a quarter.
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'sort_order' => 1, 'amount' => 12000, 'fee_plan_id' => $plan->id]);

    $groups = app(FeeGroupService::class);
    $this->group = $groups->saveGroup(['name' => 'CLASS V FEE']);
    $groups->setGroupHead($this->group, $tuition->id);

    $this->travelTo('2026-09-15 10:00:00');
});

/** A student on Class V A this session, with the ₹12,000 group and a ₹2,000 one-off line. */
function figEnrolWithFees(string $first): Student
{
    $student = Student::factory()->admittedOn('2024-06-01')->create(['school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test']);
    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id, 'student_id' => $student->id,
        'school_class_id' => test()->class->id, 'section_id' => test()->section->id, 'status' => 'ACTIVE',
    ]);

    app(FeeGroupService::class)->syncGroup(test()->session, test()->group->id, [$student->id], [$student->id]);
    // A line with no fee assignment, like previous-year dues or a library fine.
    app(FeeOneOffChargeService::class)->raise($student->id, 'test_one_off', 'ONEOFF', 'Old dues', '2000.00', 'Old dues', 'test', $student->id, '2026-05-01');

    return $student;
}

function figStatus(Student $student, string $mapsTo): void
{
    $lookups = app(LookupCatalogue::class);
    $student->forceFill(['status_id' => $lookups->id('student_status', $lookups->firstMappedTo('student_status', $mapsTo))])->save();
}

it('counts only students on the roll on the tile and the fee card', function () {
    $asha = figEnrolWithFees('Asha');
    figStatus(figEnrolWithFees('Bina'), 'LWTC');
    figStatus(figEnrolWithFees('Chan'), 'TRANSFERRED');
    figEnrolWithFees('Dev')->delete();

    $figures = app(FeeOverviewService::class)->rollFigures($this->session);

    // Only Asha: ₹12,000 of tuition and ₹2,000 one-off.
    expect($figures['billed'])->toBe(14000.0)
        ->and($figures['collected'])->toBe(0.0)
        // Every open line owes, due yet or not - Fee dues' reading.
        ->and($figures['owed'])->toBe(14000.0)
        ->and($figures['late'])->toBe(14000.0)
        ->and($figures['late_students'])->toBe(1);

    Livewire::test(Dashboard::class)
        ->assertViewHas('stats', fn (array $stats) => collect($stats)->firstWhere('section', 'dashboard.figure-students')['value'] === '1')
        ->assertViewHas('fees', fn (array $fees) => $fees['billed'] === Money::compact(14000.0));

    // Who pays what reads the same roll and the same total.
    $totals = app(FeeOverviewService::class)->totals($this->session);
    expect($totals['students'])->toBe(1)
        ->and($totals['annual'])->toBe($figures['billed']);
});

it('reconciles billed, collected, concession and owed, and agrees with Who pays what and Fee dues', function () {
    $asha = figEnrolWithFees('Asha');
    figEnrolWithFees('Ravi');

    app(FeeCollectionService::class)->collect($asha, 5000);
    // A ₹1,000 concession on Asha's October quarter.
    $october = FeeDemand::query()->where('student_id', $asha->id)->whereNotNull('fee_assignment_id')
        ->whereDate('due_date', '2026-10-20')->firstOrFail();
    app(FeeLedgerService::class)->concession($october, 1000, '2026-09-15', 'Sibling');

    $f = app(FeeOverviewService::class)->rollFigures($this->session);

    expect($f['billed'])->toBe(28000.0)
        ->and($f['collected'])->toBe(5000.0)
        // The counter posts Asha's late fees before it takes money: owed,
        // never billed.
        ->and($f['fines'])->toBeGreaterThan(0.0)
        ->and($f['other'])->toBe(1000.0)
        // Billed and fines, less collected, less the concession, is owed.
        ->and(round($f['billed'] + $f['fines'] - $f['collected'] - $f['other'], 2))->toBe($f['owed'])
        ->and($f['owed'])->toBe(22000.0 + $f['fines']);

    // Fee dues (on-roll students only here) adds up to the same owed.
    $dues = app(FeeReportService::class)->dues([], now(), $this->session->id);
    expect(Money::paise((float) $dues->sum('balance')))->toBe($f['owed'])
        // 30+ days late as Fee dues ages it.
        ->and(Money::paise((float) collect(app(FeeReportService::class)->aging($dues))->except('0-30')->sum('total')))->toBe($f['late'])
        ->and($f['late_students'])->toBe(2);

    // Who pays what: the same billed and paid, one-off lines included.
    $totals = app(FeeOverviewService::class)->totals($this->session);
    $row = app(FeeOverviewService::class)->rows($this->session)->first(fn (array $r) => $r['student']->id === $asha->id);
    expect($totals['annual'])->toBe($f['billed'])
        ->and($totals['paid'])->toBe($f['collected'])
        ->and($row['one_off'])->toBe([['head' => 'Old dues', 'amount' => 2000.0]])
        ->and($row['balance'])->toBe($dues->firstWhere('student_id', $asha->id)['balance']);

    // The card's rows: collected, owed under 30 days, overdue - all of it late here.
    Livewire::test(Dashboard::class)->assertViewHas('fees', function (array $fees) use ($f) {
        $amounts = collect($fees['rows'])->pluck('amount')->all();

        return $amounts === [Money::rupees(5000.0, false), Money::rupees(0.0, false), Money::rupees($f['owed'], false)]
            && $fees['billed'] === Money::compact(28000.0);
    });
});

it('shows nothing billed when nobody is on the roll', function () {
    figStatus(figEnrolWithFees('Bina'), 'LWTC');

    $f = app(FeeOverviewService::class)->rollFigures($this->session);

    expect($f)->toMatchArray(['billed' => 0.0, 'collected' => 0.0, 'owed' => 0.0, 'late' => 0.0, 'late_students' => 0]);

    Livewire::test(Dashboard::class)
        ->assertViewHas('fees', fn (array $fees) => $fees['empty'] === true);
});
