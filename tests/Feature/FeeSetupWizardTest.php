<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\ClassFeeChart;
use App\Livewire\Fees\FeeAssignments;
use App\Livewire\Fees\FeeHeadDrawer;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\InstalmentDrawer;
use App\Livewire\Fees\LateFeeRule;
use App\Livewire\Fees\TickGroups;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Support\Fees\FeeRules;
use App\Models\FeeGroup;
use App\Models\FeeGroupHead;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeStructure;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeChartClassService;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeePlanDatesService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Fee setup (M08-22) since 2026-10-13: the old three-step wizard is gone and
| the first screen is the class fee chart. What the wizard did now lives in
| small drawers on the chart - a fee head (FeeHeadDrawer), a plan's dates
| (InstalmentDrawer, FeePlanDatesService) - and the groups given by ticks
| moved to "Assign to students" (TickGroups). These tests carry the old
| wizard's behaviours over to those homes.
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

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->actingAs($this->admin);

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->dates = app(FeePlanDatesService::class);

    $this->travelTo('2026-05-15 10:00:00');
});

/** A quarterly plan saved straight through the service: 20 Apr, 20 Jul, 20 Oct, 20 Jan. */
function fwQuarterlyPlan(string $name = 'Quarterly'): FeePlan
{
    $fees = app(FeeStructureService::class);
    $plan = $fees->savePlan(['code' => strtoupper($name), 'name' => $name, 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, test()->session, '2026-04-20', graceDays: 7);

    return $plan->refresh();
}

/** A head saved straight through the service, its code made from its name. */
function fwHead(string $name, ?FeePlan $plan = null, ?float $amount = null, string $kind = 'TUITION'): FeeHead
{
    return app(FeeStructureService::class)->saveHead(array_filter([
        'code' => FeeHead::codeFor($name),
        'name' => $name,
        'kind_code' => $kind,
        'fee_plan_id' => $plan?->id,
        'amount' => $amount,
    ], fn ($v) => $v !== null));
}

/** A student on Class V's roll this session. */
function fwStudent(): Student
{
    $student = Student::factory()->create(['school_id' => test()->school->id, 'category_code' => 'GEN']);
    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => test()->five->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

/**
 * Bill a student on this head the way the chart does: a group linked to
 * Class V with the head in it, given to the class's students. That is what
 * makes the head (and its plan) "billed".
 */
function fwBillThroughClass(FeeHead $head, float $amount = 12000): Student
{
    $student = fwStudent();
    $groups = app(FeeGroupService::class);

    $group = FeeGroup::query()->where('name', 'Class V Fee')->first() ?? $groups->saveGroup(['name' => 'Class V Fee']);
    $groups->setGroupHead($group, (int) $head->id, $amount);
    $groups->setClasses($group, [test()->five->id]);
    $groups->assignClasses(test()->session);

    return $student;
}

/** A role holding only these abilities (Settings → Permissions). */
function fwClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

/** The due dates of a plan this session, in order. */
function fwDates(FeePlan $plan): array
{
    return $plan->instalments()->orderBy('seq')->pluck('due_date')->map->toDateString()->all();
}

// =============================================================== the page

it('opens on the class fee chart, with its two tabs - Assign to students hidden, late fee in Settings', function () {
    Livewire::test(FeeSetup::class)
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->assertSee('Class fee chart')
        ->assertSee('Who pays what')
        ->assertSeeHtml('dusk="tab-chart"')
        ->assertDontSeeHtml('dusk="tab-fine"')
        ->assertSeeHtml('dusk="tab-overview"')
        // Hidden by the owner, 2026-10-14.
        ->assertDontSeeHtml('dusk="tab-students"')
        // The wizard's stepper and buttons are gone.
        ->assertDontSeeHtml('goToStep(')
        ->assertDontSeeHtml('dusk="continue"')
        ->assertDontSee('Publish fees');
});

it('lands an old wizard link (?tab=lists) on the chart, and switches tabs', function () {
    Livewire::withQueryParams(['tab' => 'lists', 'step' => 2])->test(FeeSetup::class)
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->call('showTab', 'fine')
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->call('showTab', 'students')
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->call('showTab', 'overview')
        ->assertSet('tab', FeeSetup::TAB_OVERVIEW)
        ->call('showTab', 'nonsense')
        ->assertSet('tab', FeeSetup::TAB_CHART);
});

// ============================================== Assign to students: hidden

it('lands an old ?tab=students link on the chart, with neither Assign screen on it', function () {
    Livewire::withQueryParams(['tab' => 'students'])->test(FeeSetup::class)
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->assertSeeLivewire(ClassFeeChart::class)
        ->assertDontSeeLivewire(FeeAssignments::class)
        ->assertDontSeeLivewire(TickGroups::class);

    $this->get('/fees/setup?tab=students')
        ->assertOk()
        ->assertSeeLivewire(ClassFeeChart::class)
        ->assertDontSee('Groups given by ticks');
});

it('sends an old ?tab=students link that names a class to Give fees for that class', function () {
    Livewire::withQueryParams(['tab' => 'students', 'class' => (string) $this->five->id, 'section' => '3'])->test(FeeSetup::class)
        ->assertRedirect(route('fees.setup.give', ['classes' => (string) $this->five->id]));

    // Not a class number: the chart, nothing guessed.
    Livewire::withQueryParams(['tab' => 'students', 'class' => 'abc'])->test(FeeSetup::class)
        ->assertNoRedirect()
        ->assertSet('tab', FeeSetup::TAB_CHART);

    expect(FeeSetup::assignUrl($this->five->id))->toBe(route('fees.setup.give', ['classes' => (string) $this->five->id]))
        ->and(FeeSetup::assignUrl(null))->toBe(route('fees.setup'));
});

// ===================================================== late fee in Settings

it('shows the late fee rule in Settings, with what it is for', function () {
    // Moved from its own tab into the Settings drawer (owner, 2026-11-24).
    Livewire::test(FeeSettingsDrawer::class)
        ->assertDontSeeLivewire(LateFeeRule::class)
        ->call('openSettings')
        ->assertSeeHtml('dusk="late-fee-section"')
        ->assertSeeLivewire(LateFeeRule::class);

    Livewire::test(LateFeeRule::class)
        ->assertSee('A late fee is added when an instalment is not paid by its due date')
        ->assertSee('How much is the late fee?')
        ->assertSee('Save late fee');
});

it('lands an old ?tab=fine link on the chart with Settings opening', function () {
    $this->get('/fees/setup?tab=fine')
        ->assertOk()
        ->assertSeeLivewire(ClassFeeChart::class)
        ->assertSee('x-init="setTimeout(() => $dispatch(\'open-fee-settings\')', false);

    Livewire::withQueryParams(['tab' => 'fine'])->test(FeeSetup::class)
        ->assertSet('tab', FeeSetup::TAB_CHART)
        ->assertSet('openSettings', true);
});

it('saves the late fee from the tab, checking each field for its mode', function () {
    Livewire::test(LateFeeRule::class)
        ->assertSet('fine.mode', 'PER_DAY')
        ->set('fine.mode', 'FLAT')
        ->set('fine.amount', '')
        ->call('saveFineRule')
        ->assertHasErrors('fine.amount')
        ->set('fine.amount', 'abc')
        ->call('saveFineRule')
        ->assertHasErrors('fine.amount')
        ->set('fine.amount', '250')
        ->set('fine.grace_days', '181')
        ->call('saveFineRule')
        ->assertHasErrors('fine.grace_days')
        ->set('fine.grace_days', '10')
        ->set('fine.cap_percent', '')
        ->call('saveFineRule')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    $rule = FeeFineRule::query()->sole();
    expect($rule->mode)->toBe('FLAT')
        ->and($rule->grace_days)->toBe(10)
        ->and($rule->amount)->toBe(250.0)
        ->and($rule->cap_percent)->toBeNull();

    // Saved twice, still one rule for the school.
    Livewire::test(LateFeeRule::class)
        ->assertSet('fine.amount', '250')
        ->set('fine.mode', 'NONE')
        ->call('saveFineRule')
        ->assertHasNoErrors();

    expect(FeeFineRule::query()->count())->toBe(1)
        ->and(FeeFineRule::query()->value('mode'))->toBe('NONE');
});

it('works the example out on the tab as it is typed', function () {
    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'PER_DAY')
        ->set('fine.amount', '10')
        ->set('fine.grace_days', '5')
        ->set('fine.cap_percent', '')
        ->assertSeeHtml('dusk="fine-example"')
        // 10 rupees a day for 20 days.
        ->assertSee('paid 25 days after its due date: ₹200.00 late fee.')
        ->set('fine.cap_percent', '2')
        // Capped at 2% of 6,000.
        ->assertSee('₹120.00 late fee.')
        ->set('fine.mode', 'NONE')
        ->assertDontSeeHtml('dusk="fine-example"')
        ->assertDontSeeHtml('dusk="fine-grace"');
});

it('saves a late fee that grows each month, stopping after the months typed', function () {
    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'PER_MONTH_STEP')
        ->assertSeeHtml('dusk="fine-max-months"')
        ->set('fine.amount', '')
        ->call('saveFineRule')
        ->assertHasErrors('fine.amount')
        ->set('fine.amount', '100')
        ->set('fine.grace_days', '10')
        ->set('fine.cap_percent', '')
        ->set('fine.max_months', '0')
        ->call('saveFineRule')
        ->assertHasErrors('fine.max_months')
        ->set('fine.max_months', '3')
        // Month by month: 100, 200, 300, then it stays.
        ->assertSee('Month 1: ₹100.00')
        ->assertSee('Month 3: ₹300.00')
        ->assertDontSee('Month 4:')
        ->assertSee('then it stays the same')
        ->call('saveFineRule')
        ->assertHasNoErrors();

    $rule = FeeFineRule::query()->sole();
    expect($rule->mode)->toBe('PER_MONTH_STEP')
        ->and($rule->amount)->toBe(100.0)
        ->and($rule->max_months)->toBe(3);

    FeeFineRule::forget();
    // Days past the days of grace: a month is 30 days or part of them.
    expect(FeeRules::fine(5000, 1, 5000))->toBe(100.0)
        ->and(FeeRules::fine(5000, 30, 5000))->toBe(100.0)
        ->and(FeeRules::fine(5000, 31, 5000))->toBe(200.0)
        ->and(FeeRules::fine(5000, 75, 5000))->toBe(300.0)
        ->and(FeeRules::fine(5000, 400, 5000))->toBe(300.0)
        ->and(FeeRules::fine(5000, 0, 5000))->toBe(0.0);

    // Blank months: it keeps growing. Another mode forgets the limit.
    Livewire::test(LateFeeRule::class)
        ->assertSet('fine.max_months', '3')
        ->set('fine.max_months', '')
        ->assertSee('and so on')
        ->call('saveFineRule');
    FeeFineRule::forget();
    expect(FeeRules::fine(5000, 400, 5000))->toBe(1400.0);

    Livewire::test(LateFeeRule::class)
        ->set('fine.max_months', '5')
        ->set('fine.mode', 'PER_DAY')
        ->call('saveFineRule');
    expect(FeeFineRule::query()->value('max_months'))->toBeNull();
});

it('puts no late fee on an instalment due before the "From date", and the full rule on one due on or after it (owner, 2026-11-25)', function () {
    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'PER_MONTH_STEP')
        ->set('fine.amount', '100')
        ->set('fine.grace_days', '12')
        ->set('fine.cap_percent', '')
        ->set('fine.max_months', '3')
        ->assertSeeHtml('dusk="fine-applies-from"')
        ->assertSee('From date')
        ->set('fine.applies_from', '01-10-2026')
        ->call('saveFineRule')
        ->assertHasErrors('fine.applies_from')
        ->set('fine.applies_from', '2026-10-01')
        ->call('saveFineRule')
        ->assertHasNoErrors();

    FeeFineRule::forget();
    expect(FeeFineRule::current()->applies_from->toDateString())->toBe('2026-10-01');

    // The quarters of a year whose old fees came in from the school's sheet.
    $april = new FeeDemand(['due_date' => '2026-04-10', 'grace_days' => 12]);
    $july = new FeeDemand(['due_date' => '2026-07-10', 'grace_days' => 12]);
    $october = new FeeDemand(['due_date' => '2026-10-10', 'grace_days' => 12]);
    $nextYear = new FeeDemand(['due_date' => '2027-04-10', 'grace_days' => 12]);
    $fine = fn (FeeDemand $d, string $on) => FeeRules::fine(10816, $d->fineDaysLate($on), 10816, $d->fineMonthsLate($on));

    // Due before 1 October: still shown as overdue, but no late fee.
    expect($april->daysOverdue('2026-11-25'))->toBeGreaterThan(0)
        ->and($april->monthsOverdue('2026-11-25'))->toBe(8)
        ->and($fine($april, '2026-11-25'))->toBe(0.0)
        ->and($fine($july, '2026-11-25'))->toBe(0.0)
        // Due on or after it: the rule in full, from its own due date (late from 23 October).
        ->and($fine($october, '2026-11-25'))->toBe(200.0)
        ->and($fine($october, '2027-03-25'))->toBe(300.0)
        // The next year: every instalment is after the date, the normal rule.
        ->and($fine($nextYear, '2027-05-22'))->toBe(100.0)
        ->and($fine($nextYear, '2027-05-23'))->toBe(200.0);

    // Blank: every instalment again.
    Livewire::test(LateFeeRule::class)
        ->assertSet('fine.applies_from', '2026-10-01')
        ->set('fine.applies_from', '')
        ->call('saveFineRule');
    FeeFineRule::forget();
    expect($fine($april, '2026-11-25'))->toBe(300.0);
});

it('counts late months by the calendar, so each month\'s length and a 366-day year come out right (owner, 2026-11-25)', function () {
    $months = fn (string $first, string $on) => FeeRules::calendarMonthsLate(Carbon::parse($first), Carbon::parse($on));

    // A month runs to the same date the next month, whatever its length.
    expect($months('2027-01-31', '2027-01-30'))->toBe(0)
        ->and($months('2027-01-31', '2027-01-31'))->toBe(1)
        ->and($months('2027-01-31', '2027-02-27'))->toBe(1)
        ->and($months('2027-01-31', '2027-02-28'))->toBe(2)
        // 2028 is a leap year: the month from 31 January ends on 28 February, 29 February is the next.
        ->and($months('2028-01-31', '2028-02-28'))->toBe(1)
        ->and($months('2028-01-31', '2028-02-29'))->toBe(2)
        // A whole year late is 12 months, in a 365-day year and in a 366-day one.
        ->and($months('2026-05-01', '2027-04-30'))->toBe(12)
        ->and($months('2027-05-01', '2028-04-30'))->toBe(12)
        ->and($months('2027-05-01', '2028-05-01'))->toBe(13);

    // Grows each month, 100 a month, no limit: the bill shows the calendar figure.
    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'PER_MONTH_STEP')
        ->set('fine.amount', '100')
        ->set('fine.grace_days', '10')
        ->set('fine.cap_percent', '')
        ->set('fine.max_months', '')
        ->call('saveFineRule')
        ->assertHasNoErrors();
    FeeFineRule::forget();

    // Due 20 April 2027 + 10 days: first day late 1 May 2027; 30 April 2028 is 366 days on.
    $demand = new FeeDemand(['due_date' => '2027-04-20', 'grace_days' => 10]);

    expect($demand->daysOverdue('2028-04-30'))->toBe(366)
        ->and($demand->fineMonthsLate('2028-04-30'))->toBe(12)
        ->and(FeeRules::fine(5000, 366, 5000, $demand->fineMonthsLate('2028-04-30')))->toBe(1200.0)
        ->and($demand->monthsOverdue('2028-05-01'))->toBe(13)
        ->and(FeeRules::lateText(366, $demand->monthsOverdue('2028-04-30')))->toBe('12 months late');
});

it('lists every due date with the day its late fee starts, by the days typed', function () {
    $plan = fwQuarterlyPlan();
    fwHead('Tuition', $plan, 3000);
    // A plan no head uses is not a due date anybody pays on.
    $unused = app(FeeStructureService::class)->savePlan(['code' => 'SPARE', 'name' => 'Spare', 'cycle' => FeePlan::QUARTERLY]);
    app(FeeStructureService::class)->generateInstalments($unused, $this->session, '2026-05-01', graceDays: 7);

    $screen = Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'PER_DAY')
        ->set('fine.grace_days', '7')
        ->assertSeeHtml('dusk="fine-calendar"')
        ->assertSee('Late fee starts on')
        ->assertSee('20/04/2026')
        // 20 April + 7 days of grace: late from 28 April.
        ->assertSee('28/04/2026')
        ->assertSee('28/01/2027')
        ->assertDontSee('01/05/2026');

    expect(count($screen->viewData('calendar')))->toBe(4);

    $screen->set('fine.grace_days', '0')->assertSee('21/04/2026')
        ->set('fine.grace_days', 'x')->assertDontSee('21/04/2026')
        ->set('fine.mode', 'NONE')->assertSee('No late fee');
});

it('says what to do when there are no due dates yet', function () {
    Livewire::test(LateFeeRule::class)
        ->assertSeeHtml('dusk="fine-calendar-empty"')
        ->assertSee('No due dates yet');
});

it('lets View only see the late fee but not save it', function () {
    FeeFineRule::query()->create(['mode' => 'FLAT', 'grace_days' => 3, 'amount' => 100, 'percent' => 0, 'cap_percent' => null]);
    $viewer = fwClerk(['fees.setup']);

    $this->actingAs($viewer)->get('/fees/setup?tab=fine')->assertOk();
    Livewire::actingAs($viewer)->test(FeeSettingsDrawer::class)->call('openSettings')->assertSee('Late fee setting');

    Livewire::actingAs($viewer)->test(LateFeeRule::class)
        ->assertSet('fine.amount', '100')
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="save-fine"')
        ->assertSeeHtml('dusk="fine-read-only"')
        ->set('fine.amount', '900')
        ->call('saveFineRule')
        // Refused with a toast, never run (#[Can]).
        ->assertDispatched('toast', variant: 'error');

    expect(FeeFineRule::query()->value('amount'))->toBe(100.0);
});

it('keeps the late fee open to change in a closed session, as it was - the rule is the school\'s', function () {
    $this->session->forceFill(['is_locked' => true])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'FLAT')
        ->set('fine.amount', '75')
        ->call('saveFineRule')
        ->assertHasNoErrors();

    expect(FeeFineRule::query()->value('amount'))->toBe(75.0);
});

it('holds the mid-year rule, the late fee and the RTE note in the Settings drawer', function () {
    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSee('Mid-year admissions')
        ->assertSeeHtml('dusk="save-mid-year"')
        ->assertSeeHtml('dusk="late-fee-section"')
        ->assertSeeLivewire(LateFeeRule::class)
        ->assertSeeHtml('dusk="rte-moved-note"');

    // The late fee is saved by its own component, not the drawer.
    expect(method_exists(FeeSettingsDrawer::class, 'saveFineRule'))->toBeFalse();
});

it('is closed to somebody without the ability, the page and every drawer', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get('/fees/setup')->assertForbidden();
    Livewire::actingAs($teacher)->test(FeeSetup::class)->assertForbidden();
    Livewire::actingAs($teacher)->test(FeeHeadDrawer::class)->assertForbidden();
    Livewire::actingAs($teacher)->test(InstalmentDrawer::class)->assertForbidden();
    Livewire::actingAs($teacher)->test(TickGroups::class)->assertForbidden();
    Livewire::actingAs($teacher)->test(LateFeeRule::class)->assertForbidden();
    $this->actingAs($teacher)->get('/fees/setup?tab=fine')->assertForbidden();
    Livewire::actingAs($teacher)->test(ClassFeeChart::class)->assertForbidden();

    $this->actingAs($this->admin)->get('/fees/setup')->assertOk();
});

// ===================================================== heads: FeeHeadDrawer

it('adds a head from the drawer, and refuses one with no name or no plan', function () {
    $plan = fwQuarterlyPlan();

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertSet('open', true)
        ->assertSet('headId', null)
        ->assertSee('What does the school charge for?')
        ->set('form.name', '   ')
        ->set('form.plan', (string) $plan->id)
        ->call('save')
        ->assertHasErrors('form.name')
        ->set('form.name', 'Bus fee')
        ->set('form.kind_code', 'TRANSPORT')
        ->set('form.plan', '')
        ->call('save')
        ->assertHasErrors('form.plan')
        ->assertSee('Pick when it falls due: one of your plans, or a new one below.')
        ->set('form.plan', (string) $plan->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('fee-setup-changed')
        ->assertDispatched('toast', variant: 'success', message: 'Bus fee added. Type its amount for each class on the chart.');

    $bus = FeeHead::where('code', 'BUS_FEE')->sole();
    expect($bus->name)->toBe('Bus fee')
        ->and($bus->kind_code)->toBe('TRANSPORT')
        ->and($bus->fee_plan_id)->toBe($plan->id)
        // A chart head's amount is per class, never the head's own.
        ->and($bus->amount)->toBeNull();
});

it('makes the short code from the name, whatever the browser sends', function () {
    expect(FeeHead::codeFor('CLASS (I-V) FEE'))->toBe('CLASS_I_V_FEE')
        ->and(FeeHead::codeFor(' Tuition fee '))->toBe('TUITION_FEE')
        ->and(FeeHead::codeFor('A very long development fee name'))->toBe('A_VERY_LONG_DEVELOPM');

    $plan = fwQuarterlyPlan();

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        // There is no code box to type in.
        ->assertDontSeeHtml('name="form.code"')
        ->set('form.name', 'Computer lab')
        ->set('form.plan', (string) $plan->id)
        // Forced from the console, a code is ignored: it is made from the name.
        ->set('form.code', 'HACKED')
        ->call('save')
        ->assertHasNoErrors();

    expect(FeeHead::where('code', 'COMPUTER_LAB')->exists())->toBeTrue()
        ->and(FeeHead::where('code', 'HACKED')->exists())->toBeFalse();
});

it('says which head a name clashes with, and how to go on, instead of failing', function () {
    $plan = fwQuarterlyPlan();

    $drawer = Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')->set('form.name', 'CLASS (I-V) FEE')->set('form.plan', (string) $plan->id)->call('save')->assertHasNoErrors()
        ->call('openHead')->set('form.name', 'Class (I-V) fee')->set('form.plan', (string) $plan->id)->call('save')
        ->assertHasErrors('form.name')
        ->assertSet('open', true)
        ->assertSee('is already on the list, with the short code CLASS_I_V_FEE')
        ->assertSee('give this head a different name');

    expect(FeeHead::where('code', 'CLASS_I_V_FEE')->count())->toBe(1);

    // A head under its own code still clashes on the same name.
    fwHead('Tuition', $plan)->update(['code' => 'TUITION']);
    $drawer->call('openHead')->set('form.name', 'tuition')->set('form.plan', (string) $plan->id)->call('save')
        ->assertHasErrors('form.name')
        ->assertSee('with the short code TUITION');
});

it('brings a removed head back when its name is added again', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    fwBillThroughClass($tuition);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->call('askRemove')
        ->assertSet('confirmingRemove', true)
        ->call('remove')
        ->assertDispatched('toast', message: 'Tuition Fee removed from the list. Fees already given for it stand.');

    expect($tuition->refresh()->is_active)->toBeFalse();

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Tuition Fee')
        ->set('form.plan', (string) $plan->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', message: 'This head had been removed earlier, so it is back on the list with these answers.');

    $tuition->refresh();
    expect($tuition->is_active)->toBeTrue()
        ->and($tuition->name)->toBe('Tuition Fee')
        ->and(FeeHead::withoutGlobalScopes()->where('code', 'TUITION_FEE')->count())->toBe(1); // scope-exempt: counting every row with the code
});

it('retires a head that was billed instead of deleting it, and deletes one never used', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $exam = fwHead('Exam Fee', $plan, kind: 'EXAM');
    fwBillThroughClass($tuition);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->assertSeeHtml('dusk="head-remove"')
        ->call('askRemove')
        ->assertSee('Students have been billed for it, so it is kept')
        ->call('remove')
        ->assertDispatched('toast', variant: 'success', message: 'Tuition Fee removed from the list. Fees already given for it stand.')
        ->call('openHead', $exam->id)
        ->call('askRemove')
        ->assertSee('Nobody has been billed for it.')
        ->call('remove')
        ->assertDispatched('toast', variant: 'success', message: 'Exam Fee removed.');

    expect($tuition->refresh()->is_active)->toBeFalse()
        // Out of every group, and the bill already raised stands.
        ->and(FeeGroupHead::where('fee_head_id', $tuition->id)->exists())->toBeFalse()
        ->and(FeeDemand::where('fee_head_id', $tuition->id)->exists())->toBeTrue()
        ->and(FeeHead::find($exam->id))->toBeNull();
});

it('puts a head added in the drawer on the chart as its own columns', function () {
    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Tuition Fee')
        ->call('pickQuick', FeePlan::QUARTERLY)
        ->assertSet('form.plan', 'new:QUARTERLY')
        ->call('save')
        ->assertHasNoErrors();

    $chart = app(FeeSheetService::class)->chart($this->session);
    $tuition = FeeHead::where('code', 'TUITION_FEE')->sole();

    expect(collect($chart['columns'])->where('head_id', $tuition->id)->pluck('instalment')->all())
        ->toBe(['April-June', 'July-Sept', 'Oct-Dec', 'Jan-Mar']);

    // With a class on it, the chart draws the head over its columns.
    app(FeeChartClassService::class)->add([$this->five->id], $this->session);
    Livewire::test(ClassFeeChart::class)->assertSee('Tuition Fee')->assertSeeHtml('dusk="head-'.$tuition->id.'"');
});

it('offers a ready-made plan only for a cycle the school does not have yet', function () {
    expect(array_keys($this->dates->missingQuickCycles()))
        ->toBe([FeePlan::ONE_TIME, FeePlan::QUARTERLY, FeePlan::MONTHLY, FeePlan::TERMLY]);

    $drawer = Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertSeeHtml('dusk="quick-plan-QUARTERLY"')
        ->assertSeeHtml('dusk="quick-plan-ONE_TIME"');

    $this->dates->makePlan($this->session, FeePlan::QUARTERLY);

    expect(array_keys($this->dates->missingQuickCycles()))->toBe([FeePlan::ONE_TIME, FeePlan::MONTHLY, FeePlan::TERMLY]);

    $drawer->call('openHead')
        ->assertDontSeeHtml('dusk="quick-plan-QUARTERLY"')
        ->assertSeeHtml('dusk="quick-plan-MONTHLY"')
        // The made plan is in the list instead, with its dates.
        ->assertSee('Quarterly · 4 dates')
        // A cycle that is not a quick choice is ignored.
        ->call('pickQuick', 'FORTNIGHTLY')
        ->assertSet('form.plan', '');
});

it('makes the quick plan picked, with its dates, and puts the head on it - in one Save', function () {
    expect(FeePlan::count())->toBe(0);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Tuition Fee')
        ->call('pickQuick', FeePlan::MONTHLY)
        ->assertSee('New: Every month')
        ->call('save')
        ->assertHasNoErrors();

    $plan = FeePlan::sole();
    expect($plan->cycle)->toBe(FeePlan::MONTHLY)
        ->and($plan->name)->toBe('Monthly')
        ->and($plan->instalments()->count())->toBe(12)
        ->and(fwDates($plan)[0])->toBe('2026-04-10')
        ->and(FeeHead::where('code', 'TUITION_FEE')->value('fee_plan_id'))->toBe($plan->id);
});

it('makes no quick plan when the head itself is refused', function () {
    $plan = fwQuarterlyPlan();
    fwHead('Tuition Fee', $plan);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Tuition fee')
        ->call('pickQuick', FeePlan::MONTHLY)
        ->call('save')
        ->assertHasErrors('form.name');

    // The plan made for it went back with the refusal.
    expect(FeePlan::pluck('name')->all())->toBe(['Quarterly'])
        ->and(FeePlanInstalment::count())->toBe(4);
});

it('keeps a second plan beside the first - monthly tuition, one-time admission', function () {
    $drawer = Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->set('form.name', 'Tuition Fee')
        ->call('pickQuick', FeePlan::MONTHLY)
        ->call('save')
        ->assertHasNoErrors()
        ->call('openHead')
        // Every month is had now; it is in the list, not offered again.
        ->assertDontSeeHtml('dusk="quick-plan-MONTHLY"')
        ->set('form.name', 'Admission Fee')
        ->set('form.kind_code', 'ADMISSION')
        // An admission fee is for new admissions until somebody says otherwise.
        ->assertSet('form.applies_to_code', 'NEW')
        ->call('pickQuick', FeePlan::ONE_TIME)
        ->call('save')
        ->assertHasNoErrors();

    $plans = FeePlan::orderBy('id')->get();

    expect($plans->pluck('name')->all())->toBe(['Monthly', 'One time'])
        ->and($plans[0]->instalments()->count())->toBe(12)
        ->and(fwDates($plans[1]))->toBe(['2026-04-01'])
        ->and($plans->pluck('code')->unique())->toHaveCount(2);

    $admission = FeeHead::where('code', 'ADMISSION_FEE')->sole();
    expect($admission->fee_plan_id)->toBe($plans[1]->id)
        ->and($admission->applies_to_code)->toBe('NEW');

    // Either head's plan can be opened in the instalment drawer.
    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', FeeHead::where('code', 'TUITION_FEE')->value('id'))
        ->assertCount('rows', 12)
        ->call('openFor', $admission->id)
        ->assertCount('rows', 1);
});

it('keeps a head on its plan in the drawer, and switches it to another unbilled plan', function () {
    $quarterly = fwQuarterlyPlan();
    $monthly = $this->dates->makePlan($this->session, FeePlan::MONTHLY);
    $tuition = fwHead('Tuition Fee', $quarterly);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->assertSet('form.name', 'Tuition Fee')
        ->assertSet('form.plan', (string) $quarterly->id)
        ->assertDontSeeHtml('dusk="head-plan-locked"')
        ->set('form.plan', (string) $monthly->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', message: 'Tuition Fee saved. Changes apply to fees given from now on.');

    expect($tuition->refresh()->fee_plan_id)->toBe($monthly->id);
});

it('keeps a billed head on its plan, but lets its name change', function () {
    $quarterly = fwQuarterlyPlan();
    $monthly = $this->dates->makePlan($this->session, FeePlan::MONTHLY);
    $tuition = fwHead('Tuition Fee', $quarterly);
    fwBillThroughClass($tuition);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->assertSeeHtml('dusk="head-plan-locked"')
        ->set('form.plan', (string) $monthly->id)
        ->call('save')
        ->assertHasErrors('form.plan')
        ->set('form.plan', (string) $quarterly->id)
        ->set('form.name', 'Tuition Fee 2026')
        ->call('save')
        ->assertHasNoErrors();

    expect($tuition->refresh())
        ->fee_plan_id->toBe($quarterly->id)
        ->name->toBe('Tuition Fee 2026');
});

it('takes the amount of a head for picked students, and sends them to pick students', function () {
    $plan = fwQuarterlyPlan();

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertDontSeeHtml('dusk="head-amount"')
        ->set('form.name', 'Bus Route 1')
        ->set('form.kind_code', 'TRANSPORT')
        ->set('form.applies_to_code', 'CHOSEN')
        ->assertSeeHtml('dusk="head-amount"')
        ->set('form.plan', (string) $plan->id)
        ->set('form.amount', 'abc')
        ->call('save')
        ->assertHasErrors('form.amount')
        ->set('form.amount', '₹9,600')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('open-pick-students')
        ->assertDispatched('toast', message: 'Bus Route 1 added. Now pick the students who pay it.');

    $bus = FeeHead::where('code', 'BUS_ROUTE_1')->sole();
    expect((float) $bus->amount)->toBe(9600.0)
        // Never on the chart.
        ->and(collect(app(FeeSheetService::class)->chart($this->session)['columns'])->pluck('head_id'))->not->toContain($bus->id);
});

// ============================================ plan dates: InstalmentDrawer

it('saves a plan\'s dates on their own, charging nobody', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);

    $drawer = Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSet('open', true)
        ->assertSet('savedCount', 4)
        ->assertSee('Tuition Fee')
        ->assertSee('Quarterly');

    expect(collect($drawer->get('rows'))->pluck('due_date')->all())
        ->toBe(['2026-04-20', '2026-07-20', '2026-10-20', '2027-01-20']);

    foreach ([0, 1, 2, 3] as $i) {
        $drawer->set("rows.{$i}.grace_days", 5);
    }

    $drawer->set('rows.0.due_date', '2026-04-15')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('open', false)
        ->assertDispatched('fee-setup-changed')
        ->assertDispatched('toast', variant: 'success');

    expect(fwDates($plan))->toBe(['2026-04-15', '2026-07-20', '2026-10-20', '2027-01-20'])
        ->and($plan->instalments()->pluck('grace_days')->unique()->values()->all())->toBe([5])
        ->and($plan->refresh()->cycle)->toBe(FeePlan::QUARTERLY)
        // Nothing priced, nothing billed.
        ->and(FeeStructure::count())->toBe(0)
        ->and(FeeDemand::count())->toBe(0);
});

it('keeps a due date moved by hand, and edits the dates again later', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->set('rows.2.due_date', '2026-11-05')
        ->call('save')
        ->assertHasNoErrors();

    expect(FeePlanInstalment::where('seq', 3)->value('due_date')->toDateString())->toBe('2026-11-05');

    // Opened again, the saved dates come back - and one moves again.
    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSet('rows.2.due_date', '2026-11-05')
        ->assertSet('rows.0.due_date', '2026-04-20')
        ->set('rows.3.due_date', '2027-01-25')
        ->set('rows.3.name', 'Last quarter')
        ->call('save')
        ->assertHasNoErrors();

    expect(FeePlan::count())->toBe(1)
        ->and(FeePlanInstalment::where('seq', 4)->first())
        ->due_date->toDateString()->toBe('2027-01-25')
        ->name->toBe('Last quarter');
});

it('takes a month out and saves eleven instalments as a custom plan', function () {
    $plan = $this->dates->makePlan($this->session, FeePlan::MONTHLY);
    $tuition = fwHead('Tuition Fee', $plan);

    $drawer = Livewire::test(InstalmentDrawer::class)->call('openFor', $tuition->id);

    expect($drawer->get('rows')[2]['name'])->toBe('June');

    $drawer->call('removeRow', 2)->call('save')->assertHasNoErrors();

    $plan->refresh();
    expect($plan->cycle)->toBe(FeePlan::CUSTOM)
        ->and($plan->instalment_count)->toBe(11)
        ->and($plan->instalments()->pluck('name')->all())->not->toContain('June')
        ->and($plan->instalments()->where('name', 'July')->value('due_date')->toDateString())->toBe('2026-07-10');
});

it('adds an instalment, and the chart gets a column for it', function () {
    $plan = $this->dates->makePlan($this->session, FeePlan::TERMLY);
    $tuition = fwHead('Tuition Fee', $plan);
    $sheets = app(FeeSheetService::class);

    expect(collect($sheets->chart($this->session)['columns'])->where('head_id', $tuition->id))->toHaveCount(2);

    $drawer = Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSeeHtml('dusk="instalment-add"')
        ->call('addRow')
        ->assertCount('rows', 3);

    // Six months after October is April - next session; moved into this one.
    expect($drawer->get('rows')[2]['due_date'])->toBe('2027-04-10');
    $drawer->set('rows.2.due_date', '2027-01-10')->set('rows.2.name', 'Jan-Mar')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('fee-setup-changed');

    expect(collect($sheets->chart($this->session)['columns'])->where('head_id', $tuition->id)->pluck('instalment')->all())
        ->toBe(['April-Sept', 'Oct-Mar', 'Jan-Mar'])
        ->and($plan->refresh()->cycle)->toBe(FeePlan::CUSTOM);
});

it('refuses an instalment with no name, no date, or dates out of order, and saves nothing', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->set('rows.1.name', '  ')
        ->call('save')
        ->assertHasErrors('rows.1.name')
        ->assertSet('open', true)
        ->set('rows.1.name', 'Quarter 2')
        ->set('rows.2.due_date', '')
        ->call('save')
        ->assertHasErrors('rows.2.due_date')
        ->set('rows.2.due_date', '2026-03-01')
        ->call('save')
        ->assertHasErrors(['rows.2.due_date' => 'Quarter 3 falls due before the instalment above it. Put the dates in order.'])
        ->set('rows.2.due_date', '2026-10-20')
        ->set('rows.3.grace_days', '-2')
        ->call('save')
        ->assertHasErrors('rows.3.grace_days');

    expect(fwDates($plan))->toBe(['2026-04-20', '2026-07-20', '2026-10-20', '2027-01-20'])
        ->and(FeePlanInstalment::where('seq', 2)->value('name'))->toBe('Quarter 2');
});

it('lets a billed plan move a date, and lose an instalment after a confirm that bills again', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    fwBillThroughClass($tuition);

    expect($this->fees->planIsBilled($plan))->toBeTrue();

    // Since 2026-10-15 a billed plan with nothing collected can gain or lose
    // an instalment: the bills are worked out again, after a confirm.
    $drawer = Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSeeHtml('dusk="plan-billed"')
        ->assertSeeHtml('dusk="instalment-add"')
        ->call('removeRow', 3)
        ->call('save')
        ->assertSet('confirming', fn ($value) => is_array($value));

    expect($plan->instalments()->count())->toBe(4);

    $drawer->call('confirmSave')->assertDispatched('fee-setup-changed');
    expect($plan->instalments()->count())->toBe(3);

    // Moving a date is fine - the board moved an exam.
    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->set('rows.2.due_date', '2026-10-25')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('fee-setup-changed');

    expect($plan->instalments()->where('seq', 3)->value('due_date')->toDateString())->toBe('2026-10-25');
});

it('takes out an instalment of a plan billed through a class group, and bills it again', function () {
    $plan = $this->dates->makePlan($this->session, FeePlan::MONTHLY);
    $tuition = fwHead('Tuition Fee', $plan);
    fwBillThroughClass($tuition, 24000);

    expect(FeeDemand::where('fee_head_id', $tuition->id)->count())->toBeGreaterThan(0);

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->call('removeRow', 2)
        ->assertCount('rows', 11)
        ->call('save')
        ->assertSet('confirming', fn ($value) => is_array($value))
        ->call('confirmSave');

    expect($plan->instalments()->count())->toBe(11)
        // The year's total is unchanged, now over eleven lines.
        ->and(round((float) FeeDemand::where('fee_head_id', $tuition->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount'), 2))->toBe(24000.0);
});

it('locks a plan\'s dates once money is collected on it', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $student = fwBillThroughClass($tuition);

    app(FeeCollectionService::class)->collect($student, 3000, ['mode_code' => 'CASH']);

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSeeHtml('dusk="plan-locked"')
        ->assertDontSeeHtml('dusk="instalment-save"')
        // Pressed from the console, still refused.
        ->set('rows.2.due_date', '2026-10-25')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect($plan->instalments()->where('seq', 3)->value('due_date')->toDateString())->toBe('2026-10-20');

    expect(fn () => $this->dates->saveInstalments($plan, $this->session, $this->dates->rows($plan, $this->session)))
        ->toThrow(DomainRefusal::class, 'so its dates are locked');
});

it('warns that a plan\'s dates belong to every head on it', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $exam = fwHead('Exam Fee', $plan, kind: 'EXAM');
    $alone = fwHead('Lab Fee', $this->dates->makePlan($this->session, FeePlan::MONTHLY));

    expect($this->dates->sharedWith($plan))->toBe(['Exam Fee', 'Tuition Fee'])
        ->and($this->dates->sharedWith($plan, $tuition->id))->toBe(['Exam Fee']);

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSeeHtml('dusk="plan-shared"')
        ->assertSee('This also changes Exam Fee - they fall due on the same plan.')
        ->set('headId', $alone->id)
        ->assertCount('rows', 12)
        ->assertDontSeeHtml('dusk="plan-shared"');

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $exam->id)
        ->assertSeeHtml('dusk="head-plan-shared"')
        ->assertSee('Also falls due on this plan: Tuition Fee.');
});

// ============================================================ permissions

it('lets View open the drawers but not save, even from the console', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $viewer = fwClerk(['fees.setup']);

    Livewire::actingAs($viewer)->test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->assertSet('open', true)
        ->assertSet('form.name', 'Tuition Fee')
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="head-save"')
        ->assertDontSeeHtml('dusk="head-remove"')
        ->set('form.name', 'Renamed')
        ->call('save')
        ->assertDispatched('toast', variant: 'error')
        ->call('askRemove')
        ->assertDispatched('toast', variant: 'error')
        ->call('remove')
        ->call('openHead')
        ->set('form.name', 'Sneaky')
        ->set('form.plan', (string) $plan->id)
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    Livewire::actingAs($viewer)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSet('open', true)
        ->assertCount('rows', 4)
        ->assertDontSeeHtml('dusk="instalment-save"')
        ->assertDontSeeHtml('dusk="instalment-add"')
        ->set('rows.1.due_date', '2026-08-01')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect($tuition->refresh()->name)->toBe('Tuition Fee')
        ->and($tuition->is_active)->toBeTrue()
        ->and(FeeHead::where('code', 'SNEAKY')->exists())->toBeFalse()
        ->and(fwDates($plan)[1])->toBe('2026-07-20');
});

it('lets Add make a head and an instalment, but not edit one', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $adder = fwClerk(['fees.setup', 'fees.setup:add']);

    Livewire::actingAs($adder)->test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertSeeHtml('dusk="head-save"')
        ->set('form.name', 'Computer Fee')
        ->set('form.plan', (string) $plan->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->call('openHead', $tuition->id)
        ->assertDontSeeHtml('dusk="head-save"')
        ->set('form.name', 'Renamed')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    // One more instalment is an Add; moving a date as well is fine with it.
    Livewire::actingAs($adder)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->call('addRow')
        ->set('rows.4.due_date', '2027-03-10')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    expect(FeeHead::where('code', 'COMPUTER_FEE')->exists())->toBeTrue()
        ->and($tuition->refresh()->name)->toBe('Tuition Fee')
        ->and($plan->instalments()->count())->toBe(5);

    // The same count with a date moved is an Edit, which Add is not.
    Livewire::actingAs($adder)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->set('rows.4.due_date', '2027-03-15')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(fwDates($plan)[4])->toBe('2027-03-10');
});

it('lets Edit change a head and move a date, but not add one or make a plan', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $editor = fwClerk(['fees.setup', 'fees.setup:edit']);

    Livewire::actingAs($editor)->test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->set('form.name', 'Tuition Fee 2026')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        // A quick plan is a new plan: an Add.
        ->call('openHead', $tuition->id)
        ->call('pickQuick', FeePlan::MONTHLY)
        ->call('save')
        ->assertDispatched('toast', variant: 'error')
        ->call('openHead')
        ->assertDontSeeHtml('dusk="head-save"')
        ->set('form.name', 'Sneaky')
        ->set('form.plan', (string) $plan->id)
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect($tuition->refresh()->name)->toBe('Tuition Fee 2026')
        ->and($tuition->fee_plan_id)->toBe($plan->id)
        ->and(FeePlan::count())->toBe(1)
        ->and(FeeHead::where('code', 'SNEAKY')->exists())->toBeFalse();

    Livewire::actingAs($editor)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->set('rows.1.due_date', '2026-07-25')
        ->call('save')
        ->assertHasNoErrors()
        ->call('openFor', $tuition->id)
        ->call('addRow')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(fwDates($plan))->toBe(['2026-04-20', '2026-07-25', '2026-10-20', '2027-01-20']);
});

it('lets Delete remove a head and take an instalment out, and nobody else', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $exam = fwHead('Exam Fee', $this->dates->makePlan($this->session, FeePlan::TERMLY), kind: 'EXAM');
    $editor = fwClerk(['fees.setup', 'fees.setup:edit']);

    // Edit alone cannot take an instalment out.
    Livewire::actingAs($editor)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertDontSeeHtml('dusk="instalment-remove-')
        ->call('removeRow', 3)
        ->call('save')
        ->assertDispatched('toast', variant: 'error');
    expect($plan->instalments()->count())->toBe(4);

    $deleter = fwClerk(['fees.setup', 'fees.setup:delete']);

    Livewire::actingAs($deleter)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSeeHtml('dusk="instalment-remove-3"')
        ->call('removeRow', 3)
        ->call('save')
        ->assertHasNoErrors();
    expect($plan->instalments()->count())->toBe(3);

    Livewire::actingAs($deleter)->test(FeeHeadDrawer::class)
        ->call('openHead', $exam->id)
        ->assertSeeHtml('dusk="head-remove"')
        ->call('askRemove')
        ->call('remove')
        ->assertDispatched('toast', variant: 'success', message: 'Exam Fee removed.');
    expect(FeeHead::find($exam->id))->toBeNull();
});

// ========================================================= closed session

it('shows a closed session read only, and saves nothing from any drawer', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);
    $group = $this->groups->saveGroup(['name' => 'BUS ROUTE 1']);
    $this->session->update(['is_locked' => true, 'closed_at' => now()]);
    app(SchoolContext::class)->forget();

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $tuition->id)
        ->assertSee('This session is closed, so its fees cannot change.')
        ->assertDontSeeHtml('dusk="head-save"')
        ->assertDontSeeHtml('dusk="head-remove"')
        ->set('form.name', 'Renamed')
        ->call('save')
        ->assertDispatched('toast', variant: 'error', message: 'This session is closed, so its fees cannot change.')
        ->call('askRemove')
        ->call('remove')
        ->assertDispatched('toast', variant: 'error');

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSee('This session is closed. Its instalment dates are shown as they stand and cannot change.')
        ->assertDontSeeHtml('dusk="instalment-save"')
        ->set('rows.1.due_date', '2026-08-01')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    Livewire::test(TickGroups::class)
        ->assertDontSeeHtml('dusk="new-group-name"')
        ->set('newGroupName', 'HOSTEL')
        ->call('addGroup')
        ->assertDispatched('toast', variant: 'error')
        ->call('renameGroup', $group->id, 'RENAMED')
        ->assertDispatched('toast', variant: 'error');

    Livewire::test(ClassFeeChart::class)
        ->assertSee('The chart is read only.')
        ->assertDontSeeHtml('dusk="add-fee-head"');

    expect($tuition->refresh()->name)->toBe('Tuition Fee')
        ->and($tuition->is_active)->toBeTrue()
        ->and(fwDates($plan)[1])->toBe('2026-07-20')
        ->and(FeeGroup::pluck('name')->all())->toBe(['BUS ROUTE 1']);
});

// ============================================= groups given by ticks: TickGroups

/** Tuition on a dated quarterly plan at ₹12,000, and Computer at ₹2,400 with no plan. */
function fwPricedHeads(): array
{
    $plan = fwQuarterlyPlan();

    return [fwHead('Tuition fee', $plan, 12000), fwHead('Computer fee', null, 2400), $plan];
}

it('starts a group from its name, refuses a blank or taken one, and renames it in place', function () {
    Livewire::test(TickGroups::class)
        ->assertSee('No groups given by ticks yet.')
        ->set('newGroupName', '   ')
        ->call('addGroup')
        ->assertHasErrors('newGroupName')
        ->set('newGroupName', 'BUS ROUTE 1')
        ->call('addGroup')
        ->assertHasNoErrors()
        ->assertSet('newGroupName', '')
        ->assertDispatched('toast', variant: 'success')
        ->assertDispatched('fee-groups-changed')
        ->assertSee('No heads in this group yet')
        ->assertDontSee('No groups given by ticks yet.')
        ->set('newGroupName', 'BUS ROUTE 1')
        ->call('addGroup')
        ->assertHasErrors(['newGroupName' => 'There is already a fee group called "BUS ROUTE 1".']);

    $group = FeeGroup::sole();

    $page = Livewire::test(TickGroups::class)
        // Saved on change; Enter leaves the box.
        ->assertSeeHtml('$wire.renameGroup('.$group->id.', $event.target.value)')
        ->call('renameGroup', $group->id, '  BUS ROUTE 1 (NORTH)  ')
        ->assertHasNoErrors();

    expect($group->refresh()->name)->toBe('BUS ROUTE 1 (NORTH)');

    $page->call('renameGroup', $group->id, '')->assertHasErrors(["groupName.{$group->id}" => 'A group needs a name.']);
    expect($group->refresh()->name)->toBe('BUS ROUTE 1 (NORTH)');
});

it('adds a head to a group at the amount typed, or its own, and edits it inside the group', function () {
    [$tuition, $computer] = fwPricedHeads();
    $group = $this->groups->saveGroup(['name' => 'HOSTEL']);

    $page = Livewire::test(TickGroups::class)
        ->assertSeeHtml('dusk="add-group-head-'.$group->id.'"')
        ->set("adding.{$group->id}.head", (string) $tuition->id)
        ->set("adding.{$group->id}.amount", '₹30,000')
        ->call('addGroupHead', $group->id)
        ->assertHasNoErrors()
        ->assertSet('adding', [])
        // The plan it falls due on is shown beside it.
        ->assertSee('Quarterly')
        ->assertSeeHtml('value="30,000"')
        // The same background quick save as before.
        ->assertSeeHtml('$wire.setGroupHeadAmount('.$group->id.', '.$tuition->id.', $event.target.value)')
        ->assertSeeHtml('x-on:keydown.enter.prevent="$el.blur()"')
        ->call('setGroupHeadAmount', $group->id, $tuition->id, '₹36,000')
        ->assertHasNoErrors()
        ->assertSeeHtml('value="36,000"');

    $row = FeeGroupHead::where('fee_group_id', $group->id)->where('fee_head_id', $tuition->id)->sole();
    expect((float) $row->amount)->toBe(36000.0)
        // The head's own amount is only the default: it did not move.
        ->and((float) $tuition->refresh()->amount)->toBe(12000.0);

    // An empty amount box takes the head's own amount; the total adds up.
    $page->set("adding.{$group->id}.head", (string) $computer->id)
        ->call('addGroupHead', $group->id)
        ->assertHasNoErrors()
        ->assertSee('₹38,400');

    expect((float) FeeGroupHead::where('fee_group_id', $group->id)->where('fee_head_id', $computer->id)->sole()->amount)->toBe(2400.0);
});

it('says what is wrong with an amount under its box, and saves nothing', function () {
    [$tuition] = fwPricedHeads();
    $group = $this->groups->saveGroup(['name' => 'HOSTEL']);
    $this->groups->setGroupHead($group, $tuition->id);
    $key = "groupAmount.{$group->id}.{$tuition->id}";

    Livewire::test(TickGroups::class)
        ->call('setGroupHeadAmount', $group->id, $tuition->id, 'twelve')
        ->assertHasErrors([$key => 'Type the amount for Tuition fee in rupees.'])
        ->call('setGroupHeadAmount', $group->id, $tuition->id, '0')
        ->assertHasErrors([$key => 'Type an amount above ₹0 for Tuition fee.'])
        ->call('setGroupHeadAmount', $group->id, $tuition->id, '')
        ->assertHasErrors($key)
        ->assertSee('Type an amount above ₹0, or take the head out of this group.')
        // Fixed, the error clears.
        ->call('setGroupHeadAmount', $group->id, $tuition->id, '15000')
        ->assertHasNoErrors();

    expect((float) FeeGroupHead::where('fee_group_id', $group->id)->sole()->amount)->toBe(15000.0);
});

it('refuses a head with no amount anywhere, asks for a head, and takes a head out', function () {
    [$tuition] = fwPricedHeads();
    $bare = fwHead('Lab fee');
    $group = $this->groups->saveGroup(['name' => 'HOSTEL']);

    Livewire::test(TickGroups::class)
        ->call('addGroupHead', $group->id)
        ->assertHasErrors(["adding.{$group->id}.head" => 'Choose a head to add.'])
        ->set("adding.{$group->id}.head", (string) $bare->id)
        ->call('addGroupHead', $group->id)
        ->assertHasErrors("adding.{$group->id}.head")
        ->assertSee('Lab fee')
        ->set("adding.{$group->id}.head", (string) $tuition->id)
        ->set("adding.{$group->id}.amount", 'lots')
        ->call('addGroupHead', $group->id)
        ->assertHasErrors("adding.{$group->id}.head")
        ->set("adding.{$group->id}.amount", '')
        ->call('addGroupHead', $group->id)
        ->assertHasNoErrors()
        ->assertSeeHtml('wire:click="removeGroupHead('.$group->id.', '.$tuition->id.')"')
        ->call('removeGroupHead', $group->id, $tuition->id)
        ->assertSee('No heads in this group yet');

    expect(FeeGroupHead::where('fee_group_id', $group->id)->count())->toBe(0)
        // Taking it out of a group leaves the head itself alone.
        ->and(FeeHead::find($tuition->id)?->is_active)->toBeTrue();
});

it('tags a group ready, or says why not', function () {
    [$tuition, $computer] = fwPricedHeads();
    $empty = $this->groups->saveGroup(['name' => 'EMPTY']);
    $undated = $this->groups->saveGroup(['name' => 'UNDATED']);
    $this->groups->setGroupHead($undated, $computer->id);
    $ready = $this->groups->saveGroup(['name' => 'HOSTEL']);
    $this->groups->setGroupHead($ready, $tuition->id);

    Livewire::test(TickGroups::class)
        ->assertSeeHtml('dusk="group-not-ready-'.$empty->id.'"')
        ->assertSeeHtml('dusk="group-not-ready-'.$undated->id.'"')
        ->assertSee('Computer fee has no due dates')
        ->assertSeeHtml('dusk="group-ready-'.$ready->id.'"')
        ->assertDontSeeHtml('dusk="group-ready-'.$empty->id.'"')
        ->assertSee('No students assigned');
});

it('lists only groups with no class - a class group belongs to the chart', function () {
    [$tuition] = fwPricedHeads();
    $classGroup = $this->groups->saveGroup(['name' => 'Class V Fee']);
    $this->groups->setGroupHead($classGroup, $tuition->id);
    $this->groups->setClasses($classGroup, [$this->five->id]);
    $tick = $this->groups->saveGroup(['name' => 'HOSTEL']);

    Livewire::test(TickGroups::class)
        ->assertSeeHtml('dusk="group-'.$tick->id.'"')
        ->assertDontSeeHtml('dusk="group-'.$classGroup->id.'"')
        // Called on it anyway, nothing happens.
        ->call('renameGroup', $classGroup->id, 'RENAMED')
        ->call('removeGroupHead', $classGroup->id, $tuition->id)
        ->call('askDeleteGroup', $classGroup->id)
        ->assertSet('confirmingGroupDelete', null);

    expect($classGroup->refresh()->name)->toBe('Class V Fee')
        ->and(FeeGroupHead::where('fee_group_id', $classGroup->id)->count())->toBe(1);
});

it('deletes a group nobody has, and retires one given to a student', function () {
    [$tuition] = fwPricedHeads();
    $spare = $this->groups->saveGroup(['name' => 'SPARE']);
    $given = $this->groups->saveGroup(['name' => 'HOSTEL']);
    $this->groups->setGroupHead($given, $tuition->id);

    $student = fwStudent();
    $this->groups->syncGroup($this->session, $given->id, [$student->id], [$student->id]);

    $page = Livewire::test(TickGroups::class)
        ->assertSee('1 student assigned')
        ->call('askDeleteGroup', $spare->id)
        ->assertSee('has not been given to anybody, so it will be deleted')
        ->call('cancelDeleteGroup')
        ->assertSet('confirmingGroupDelete', null)
        ->call('askDeleteGroup', $spare->id)
        ->call('deleteGroup')
        ->assertDispatched('toast', message: 'Group “SPARE” deleted.');

    expect(FeeGroup::whereKey($spare->id)->exists())->toBeFalse();

    $page->call('askDeleteGroup', $given->id)
        ->assertSee('so it will be retired, not erased')
        ->assertSee('Retire group')
        ->call('deleteGroup')
        ->assertDispatched('toast', message: 'Group “HOSTEL” retired. Fees already given stand.')
        ->assertDontSeeHtml('dusk="group-'.$given->id.'"');

    $retired = FeeGroup::find($given->id);
    expect($retired)->not->toBeNull()->and($retired?->is_active)->toBeFalse();
});

it('shows a viewer the groups but lets them change nothing, even from the console', function () {
    [$tuition] = fwPricedHeads();
    $group = $this->groups->saveGroup(['name' => 'HOSTEL']);
    $this->groups->setGroupHead($group, $tuition->id, 30000);
    $viewer = fwClerk(['fees.setup']);

    Livewire::actingAs($viewer)->test(TickGroups::class)
        ->assertSee('HOSTEL')
        ->assertSee('₹30,000')
        ->assertDontSeeHtml('dusk="new-group-name"')
        ->assertDontSeeHtml('dusk="group-name-'.$group->id.'"')
        ->assertDontSeeHtml('dusk="group-amount-')
        ->assertDontSeeHtml('dusk="add-group-head-')
        ->assertDontSeeHtml('dusk="remove-group-head-')
        ->assertDontSeeHtml('dusk="delete-group-')
        ->set('newGroupName', 'SNEAKY')
        ->call('addGroup')
        ->assertDispatched('toast', variant: 'error')
        ->call('renameGroup', $group->id, 'RENAMED')
        ->call('setGroupHeadAmount', $group->id, $tuition->id, '1')
        ->call('removeGroupHead', $group->id, $tuition->id)
        ->call('askDeleteGroup', $group->id)
        ->call('deleteGroup');

    expect(FeeGroup::count())->toBe(1)
        ->and($group->refresh()->name)->toBe('HOSTEL')
        ->and($group->is_active)->toBeTrue()
        ->and((float) FeeGroupHead::where('fee_group_id', $group->id)->sole()->amount)->toBe(30000.0);
});

// ======================================================= another school

it('neither offers nor changes another school\'s heads, plans or groups', function () {
    $plan = fwQuarterlyPlan();
    $tuition = fwHead('Tuition Fee', $plan);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherPlan = FeePlan::create(['school_id' => $other->id, 'code' => 'THEIRS', 'name' => 'Their plan', 'cycle' => FeePlan::QUARTERLY, 'instalment_count' => 4, 'is_active' => true]);
    $otherHead = FeeHead::create([
        'school_id' => $other->id, 'code' => 'CMP', 'name' => 'Their Computer Fee', 'kind_id' => $tuition->kind_id,
        'applies_to_id' => $tuition->applies_to_id, 'amount' => 100, 'fee_plan_id' => $otherPlan->id, 'is_active' => true,
    ]);
    $otherGroup = FeeGroup::create(['school_id' => $other->id, 'name' => 'THEIR GROUP', 'is_active' => true]);

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $otherHead->id)
        ->assertSet('open', false)
        ->assertDispatched('toast', variant: 'error', message: 'That fee head is no longer on the list. Reload the page.')
        ->call('openHead')
        ->assertDontSee('Their plan')
        // Their plan, forced from the console, is not one of ours.
        ->set('form.name', 'Sneaky')
        ->set('form.plan', (string) $otherPlan->id)
        ->call('save')
        ->assertHasErrors('form.plan');

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $otherHead->id)
        ->assertSet('rows', [])
        ->assertDontSee('Their Computer Fee')
        ->call('addRow')
        ->assertSet('rows', [])
        ->call('save');

    Livewire::test(TickGroups::class)
        ->assertDontSee('THEIR GROUP')
        ->call('renameGroup', $otherGroup->id, 'MINE NOW')
        ->call('askDeleteGroup', $otherGroup->id)
        ->assertSet('confirmingGroupDelete', null);

    $mine = $this->groups->saveGroup(['name' => 'HOSTEL']);
    Livewire::test(TickGroups::class)
        ->set("adding.{$mine->id}.head", (string) $otherHead->id)
        ->set("adding.{$mine->id}.amount", '500')
        ->call('addGroupHead', $mine->id)
        ->assertHasErrors("adding.{$mine->id}.head");

    // scope-exempt: proving the other school's rows are untouched
    expect(FeeHead::withoutGlobalScopes()->find($otherHead->id))
        ->name->toBe('Their Computer Fee')
        ->is_active->toBeTrue()
        ->and(FeeGroup::withoutGlobalScopes()->find($otherGroup->id)->name)->toBe('THEIR GROUP') // scope-exempt: as above
        ->and(FeeHead::where('code', 'SNEAKY')->exists())->toBeFalse()
        ->and(FeeGroupHead::where('fee_group_id', $mine->id)->count())->toBe(0)
        ->and(FeePlanInstalment::withoutGlobalScopes()->where('fee_plan_id', $otherPlan->id)->count())->toBe(0); // scope-exempt: as above
});

// ============================== heads already made, from "+ Fee head" (2026-10-15)

it('lists the heads already made under a new one, each to edit or delete', function () {
    $plan = fwQuarterlyPlan();
    $bus = $this->fees->saveHead(['code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT']);
    $bus->forceFill(['fee_plan_id' => $plan->id])->save();

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertSeeHtml('dusk="head-existing"')
        ->assertSee('Bus fee')
        ->call('openHead', $bus->id)
        ->assertSet('headId', $bus->id)
        // Editing one, the list is not shown.
        ->assertDontSeeHtml('dusk="head-existing"')
        ->call('close')
        ->call('askRemoveFor', $bus->id)
        ->assertSet('headId', $bus->id)
        ->assertSet('confirmingRemove', true)
        ->call('remove');

    expect(FeeHead::query()->where('is_active', true)->whereKey($bus->id)->exists())->toBeFalse();
});

it('offers no Delete on the list to somebody who may not delete', function () {
    $plan = fwQuarterlyPlan();
    $bus = $this->fees->saveHead(['code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT']);
    $bus->forceFill(['fee_plan_id' => $plan->id])->save();

    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    foreach (['fees.setup', 'fees.setup:add', 'fees.setup:edit'] as $ability) {
        RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
    }
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))
        ->test(FeeHeadDrawer::class)
        ->call('openHead')
        ->assertSee('Bus fee')
        ->assertDontSeeHtml('dusk="head-delete-'.$bus->id.'"')
        ->call('askRemoveFor', $bus->id)
        ->assertSet('confirmingRemove', false);
});
