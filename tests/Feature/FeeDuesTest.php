<?php

use App\Livewire\Fees\FeeDues;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Who owes what, and for how long (M08-12).
|
| Read from the posted ledger in one query, so a school of four hundred opens
| as fast as a school of four. Fines are posted by `fees:accrue`, which these
| tests run explicitly rather than relying on a nightly schedule.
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

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    foreach ([[$this->five, 'JUNIOR', 40000], [$this->six, 'MIDDLE', 48000]] as [$class, $code, $yearly]) {
        $structure = $fees->saveStructure(['code' => $code, 'name' => $code, 'fee_plan_id' => $plan->id]);
        $version = $fees->draftVersion($structure, '2026-04-01');
        $fees->setLines($version, [['head_code' => 'TUI', 'amount' => $yearly]]);
        $fees->setScopes($version, [['school_class_id' => $class->id]]);
        $fees->publish($version);
    }

    $this->reports = app(FeeReportService::class);
});

/** A student on the roll of a class, billed for the year. */
function billedInClass(SchoolClass $class, string $first): Student
{
    $student = Student::factory()->create([
        'school_id' => test()->school->id,
        'first_name' => $first, 'last_name' => 'Sharma',
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
        'status' => 'ACTIVE',
    ]);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

    return $student;
}

it('lists everybody who owes something, with the oldest due date', function () {
    billedInClass($this->five, 'Aarav');
    billedInClass($this->six, 'Bhavya');

    $rows = $this->reports->dues([], '2026-04-01');

    expect($rows)->toHaveCount(2);
    expect($rows->firstWhere('name', 'Aarav Sharma')['balance'])->toBe(40000.0);
    expect($rows->firstWhere('name', 'Bhavya Sharma')['balance'])->toBe(48000.0);
    expect($rows->first()['oldest_due']->toDateString())->toBe('2026-04-20');
    expect($rows->first()['lines'])->toBe(4);
});

it('leaves out a student who has paid up', function () {
    $paid = billedInClass($this->five, 'Aarav');
    billedInClass($this->six, 'Bhavya');

    app(FeeCollectionService::class)->collect($paid, 40000, ['on' => '2026-04-20']);

    $rows = $this->reports->dues([], '2026-04-20');

    expect($rows)->toHaveCount(1);
    expect($rows->first()['name'])->toBe('Bhavya Sharma');
});

it('buckets what is late by how old it is', function () {
    billedInClass($this->five, 'Aarav');

    // Q1 due 20 Apr + 7 days grace. On 1 July that is 72 days past the due date.
    $rows = $this->reports->defaulters([], '2026-07-01');

    expect($rows)->toHaveCount(1);
    expect($rows->first()['days_overdue'])->toBe(72);
    expect($rows->first()['bucket'])->toBe('61-90');

    $aging = $this->reports->aging($rows);

    expect($aging['61-90']['count'])->toBe(1);
    expect($aging['0-30']['count'])->toBe(0);
});

it('counts nobody as a defaulter before the due date', function () {
    billedInClass($this->five, 'Aarav');

    expect($this->reports->dues([], '2026-04-01'))->toHaveCount(1);
    expect($this->reports->defaulters([], '2026-04-01'))->toHaveCount(0);
});

it('narrows by class and by search', function () {
    billedInClass($this->five, 'Aarav');
    billedInClass($this->six, 'Bhavya');

    expect($this->reports->dues(['class' => $this->five->id], '2026-04-01'))->toHaveCount(1);
    expect($this->reports->dues(['search' => 'Bhav'], '2026-04-01'))->toHaveCount(1);
    expect($this->reports->dues(['min' => 45000], '2026-04-01'))->toHaveCount(1);
});

it('reads the whole school in a handful of queries, not one per student', function () {
    foreach (range(1, 12) as $n) {
        billedInClass($n % 2 ? $this->five : $this->six, 'Student'.$n);
    }

    DB::enableQueryLog();
    $rows = $this->reports->dues([], '2026-04-01');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($rows)->toHaveCount(12);
    // One aggregate, whatever the roll size.
    expect($queries)->toBeLessThan(3);
});

it('shows the aging tiles and the list on the screen', function () {
    billedInClass($this->five, 'Aarav');
    billedInClass($this->six, 'Bhavya');

    Livewire::test(FeeDues::class)
        ->assertSee('Aarav Sharma')
        ->assertSee('Bhavya Sharma')
        ->assertSee('Class V')
        ->set('class', $this->five->id)
        ->assertSee('Aarav Sharma')
        ->assertDontSee('Bhavya Sharma');
});

it('opens a row to show which instalments are outstanding', function () {
    $student = billedInClass($this->five, 'Aarav');

    Livewire::test(FeeDues::class)
        ->assertDontSee('What is outstanding')
        ->call('toggle', $student->id)
        ->assertSee('What is outstanding')
        ->assertSee('Tuition');
});

it('switches between all dues and defaulters', function () {
    billedInClass($this->five, 'Aarav');

    Livewire::test(FeeDues::class)
        ->set('view', 'dues')
        ->assertSee('Aarav Sharma')
        ->set('view', 'defaulters')
        // Today is well past the April due date, so they are late.
        ->assertSee('Aarav Sharma');
});

it('posts the accrued fines when the nightly command runs', function () {
    billedInClass($this->five, 'Aarav');

    // Before: the ledger holds the charges only.
    expect($this->reports->dues([], '2026-05-07')->first()['balance'])->toBe(40000.0);

    $this->artisan('fees:accrue', ['--on' => '2026-05-07'])->assertSuccessful();

    // 10 days past grace at 50 a day, on the first quarter only.
    expect($this->reports->dues([], '2026-05-07')->first()['balance'])->toBe(40500.0);
});

it('does not double up when the nightly command runs twice', function () {
    billedInClass($this->five, 'Aarav');

    $this->artisan('fees:accrue', ['--on' => '2026-05-07']);
    $this->artisan('fees:accrue', ['--on' => '2026-05-07']);

    expect($this->reports->dues([], '2026-05-07')->first()['balance'])->toBe(40500.0);
});

it('is closed to somebody without the ability', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get('/fees/dues')->assertForbidden();
    $this->actingAs($this->admin)->get('/fees/dues')->assertOk();
});
