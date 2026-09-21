<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeStructureVersion;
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
| Is the setup complete for the school that actually exists? (M08-02)
|
| `fees:check` answers it and `fees:assign` fixes it. These exist because the
| first run of the demonstration seeder priced a class code the school does not
| use — `HKG` where the roll says `UKG` — and twenty children went unbilled
| with every screen looking perfectly healthy.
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
    $this->ukg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'UKG', 'name' => 'Upper KG', 'sequence' => 30]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->bus = $this->fees->saveHead(['code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT']);

    $this->plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->plan, $this->session, '2026-04-20', graceDays: 7);
});

/** A price list for one class. */
function priceList(string $code, SchoolClass $class, float $yearly = 40000, bool $addon = false, ?FeeHead $head = null): FeeStructureVersion
{
    $structure = test()->fees->saveStructure([
        'code' => $code, 'name' => $code, 'fee_plan_id' => test()->plan->id, 'is_addon' => $addon,
    ]);

    $version = test()->fees->draftVersion($structure, '2026-04-01');
    test()->fees->setLines($version, [['fee_head_id' => ($head ?? test()->tuition)->id, 'amount' => $yearly]]);

    if (! $addon) {
        test()->fees->setScopes($version, [['school_class_id' => $class->id]]);
    }

    return test()->fees->publish($version);
}

/** A student on the roll of a class. */
function onRoll(SchoolClass $class, string $first, array $attributes = []): Student
{
    $student = Student::factory()->create(array_merge([
        'school_id' => test()->school->id,
        'first_name' => $first, 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ], $attributes));

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
        'status' => 'ACTIVE',
    ]);

    return $student;
}

// ------------------------------------------------------------- the check

it('names a class on the roll that nobody has priced', function () {
    priceList('JUNIOR', $this->five);
    onRoll($this->five, 'Aarav');
    onRoll($this->ukg, 'Bhavya');

    $this->artisan('fees:check')
        ->expectsOutputToContain('Upper KG')
        ->assertSuccessful();
});

it('says nothing is outstanding once every class is priced and billed', function () {
    priceList('JUNIOR', $this->five);
    priceList('PRE', $this->ukg);

    // The bus head exists, so it has to be priced somewhere too — an unpriced
    // head is a finding of its own, and rightly.
    priceList('BUS', $this->five, 14400, addon: true, head: $this->bus);

    onRoll($this->five, 'Aarav');
    onRoll($this->ukg, 'Bhavya');

    $this->artisan('fees:assign')->assertSuccessful();

    $this->artisan('fees:check')
        ->expectsOutputToContain('Nothing outstanding')
        ->assertSuccessful();
});

it('names a head that exists but is priced nowhere', function () {
    priceList('JUNIOR', $this->five);
    onRoll($this->five, 'Aarav');
    $this->artisan('fees:assign');

    // The bus head was made in beforeEach and never priced.
    $this->artisan('fees:check')
        ->expectsOutputToContain('Bus fee')
        ->assertSuccessful();
});

// ------------------------------------------------------------ the catch-up

it('bills everybody who was left off a price list', function () {
    priceList('JUNIOR', $this->five);
    priceList('PRE', $this->ukg);

    onRoll($this->five, 'Aarav');
    onRoll($this->ukg, 'Bhavya');

    expect(FeeAssignment::count())->toBe(0);

    $this->artisan('fees:assign')->assertSuccessful();

    expect(FeeAssignment::count())->toBe(2);
    expect(FeeDemand::distinct()->count('student_id'))->toBe(2);
});

it('bills nobody twice when it runs again', function () {
    priceList('JUNIOR', $this->five);
    onRoll($this->five, 'Aarav');

    $this->artisan('fees:assign');
    $demands = FeeDemand::count();

    $this->artisan('fees:assign')->assertSuccessful();

    expect(FeeDemand::count())->toBe($demands);
    expect(FeeAssignment::count())->toBe(1);
});

it('changes nothing on a dry run', function () {
    priceList('JUNIOR', $this->five);
    onRoll($this->five, 'Aarav');

    $this->artisan('fees:assign', ['--dry' => true])->assertSuccessful();

    expect(FeeAssignment::count())->toBe(0);
    expect(FeeDemand::count())->toBe(0);
});

it('leaves an unpriced student alone rather than guessing', function () {
    priceList('JUNIOR', $this->five);
    onRoll($this->ukg, 'Bhavya');

    $this->artisan('fees:assign')->assertSuccessful();

    expect(FeeAssignment::count())->toBe(0);
});

// ---------------------------------------------------------------- add-ons

it('publishes a price list with no scope only when it is an add-on', function () {
    $structure = $this->fees->saveStructure(['code' => 'X', 'name' => 'X', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [['fee_head_id' => $this->bus->id, 'amount' => 14400]]);

    // Not an add-on: a price list nobody is scoped to is the mistake the
    // publish check exists for.
    expect(fn () => $this->fees->publish($version))->toThrow(DomainRefusal::class);

    $addon = priceList('BUS', $this->five, 14400, addon: true);

    expect($addon->isDraft())->toBeFalse();
    expect($addon->scopes()->count())->toBe(0);
});

it('never matches an add-on by class, only by being given', function () {
    priceList('JUNIOR', $this->five);
    $bus = priceList('BUS', $this->five, 14400, addon: true, head: $this->bus);

    $rider = onRoll($this->five, 'Aarav', ['needs_transport' => true]);

    $this->artisan('fees:assign');

    // The scope match found the class price list, not the bus.
    expect(FeeAssignment::where('student_id', $rider->id)->count())->toBe(1);
    expect($this->ledger->balanceOf($rider))->toBe(40000.0);

    // The bus is added by hand, and the student then carries two assignments.
    $this->ledger->raiseDemands(
        $this->ledger->assign($rider, $bus, FeeAssignment::MANUAL, note: 'needs transport'),
        '2026-04-01',
    );

    expect(FeeAssignment::where('student_id', $rider->id)->count())->toBe(2);
    expect($this->ledger->balanceOf($rider))->toBe(54400.0);
});

// -------------------------------------------------------- as at which day

it('bills against the price list in force today, not the one on day one', function () {
    $this->travelTo('2026-09-19');

    onRoll($this->ukg, 'Bhavya');

    // Priced on 1 September, well after the session opened — which is what a
    // class that was missed and corrected mid-term looks like (ADR-011).
    $structure = $this->fees->saveStructure(['code' => 'PRE', 'name' => 'Pre', 'fee_plan_id' => $this->plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-09-01');
    $this->fees->setLines($version, [['fee_head_id' => $this->tuition->id, 'amount' => 30000]]);
    $this->fees->setScopes($version, [['school_class_id' => $this->ukg->id]]);
    $this->fees->publish($version);

    // Asking as at the session start resolves against a version that did not
    // exist yet, and the child stays unbilled.
    $this->artisan('fees:assign', ['--on' => '2026-04-01'])->assertSuccessful();
    expect(FeeAssignment::count())->toBe(0);

    // The default is today, so the corrected price list is the one that counts.
    $this->artisan('fees:assign')->assertSuccessful();
    expect(FeeAssignment::count())->toBe(1);
});
