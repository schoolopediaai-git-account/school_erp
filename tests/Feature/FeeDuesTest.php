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

it('marks RTE students with a badge beside the name in the dues list', function () {
    // Marked RTE after billing, so the year's fees are still owed and listed.
    billedInClass($this->five, 'Aarav')->update(['is_rte' => true]);
    billedInClass($this->five, 'Bhavya')->update(['concession_type_id' => app(LookupCatalogue::class)->id('concession_type', 'RTE')]);
    billedInClass($this->six, 'Chetan');

    $rows = $this->reports->dues([], '2026-04-01');
    expect($rows->firstWhere('name', 'Aarav Sharma')['rte'])->toBeTrue()
        ->and($rows->firstWhere('name', 'Bhavya Sharma')['rte'])->toBeTrue()
        ->and($rows->firstWhere('name', 'Chetan Sharma')['rte'])->toBeFalse();

    $html = preg_replace('/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '', Livewire::test(FeeDues::class)->html()); // without Livewire's @if markers

    expect($html)->toMatch('/Aarav Sharma<\/a>\s*<span data-rte/')
        ->and($html)->toMatch('/Bhavya Sharma<\/a>\s*<span data-rte/')
        ->and($html)->not->toMatch('/Chetan Sharma<\/a>\s*<span data-rte/')
        ->and(substr_count($html, 'data-rte'))->toBe(2);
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

// ------------------------------------------------------------ figures as links

it('opens each aging band as the defaulters in it, keeping the class', function () {
    billedInClass($this->five, 'Aarav');

    $band = fn (array $query) => 'href="'.e(route('fees.dues', $query)).'"';

    Livewire::withQueryParams(['class' => $this->five->id])
        ->test(FeeDues::class)
        ->assertSeeHtml($band(['view' => 'defaulters', 'bucket' => '0-30', 'class' => $this->five->id]))
        ->assertSeeHtml($band(['view' => 'defaulters', 'bucket' => '90+', 'class' => $this->five->id]));

    // The band already chosen lets go of it, and keeps the rest.
    Livewire::withQueryParams(['view' => 'defaulters', 'bucket' => '90+'])
        ->test(FeeDues::class)
        ->assertSeeHtml($band(['view' => 'defaulters']))
        ->assertSeeHtml($band(['view' => 'defaulters', 'bucket' => '31-60']));
});

it('narrows the defaulters to the band in the address', function () {
    billedInClass($this->five, 'Aarav');

    // The first quarter fell due in April, so today it is in the oldest band.
    $late = $this->reports->defaulters()->first()['bucket'];
    $other = collect(array_keys(FeeReportService::BUCKETS))->first(fn ($band) => $band !== $late);

    Livewire::withQueryParams(['view' => 'defaulters', 'bucket' => $late])
        ->test(FeeDues::class)
        ->assertSee('Aarav Sharma');

    Livewire::withQueryParams(['view' => 'defaulters', 'bucket' => $other])
        ->test(FeeDues::class)
        ->assertDontSee('Aarav Sharma');
});

// ------------------------------------------------------------ Excel

/** The workbook export() streams, read back sheet by sheet. */
function duesWorkbook(\Livewire\Features\SupportTesting\Testable $page, string $sheet): array
{
    $response = $page->instance()->export();
    ob_start();
    $response->sendContent();
    $path = tempnam(sys_get_temp_dir(), 'dues').'.xlsx';
    file_put_contents($path, ob_get_clean());

    $rows = iterator_to_array(\App\Support\Imports\Sheet::rows($path, $sheet), false);
    @unlink($path);

    return $rows;
}

it('downloads the list as it stands to Excel, with its total and the aging bands', function () {
    billedInClass($this->five, 'Aarav')->update(['is_rte' => true]);
    billedInClass($this->six, 'Bhavya');

    $page = Livewire::test(FeeDues::class)
        ->assertSee('Export to Excel')
        ->set('class', $this->five->id);

    $page->call('export')->assertFileDownloaded('fee-dues-'.now()->format('Y-m-d').'.xlsx');

    $rows = duesWorkbook($page, 'All dues');
    expect($rows[0])->toContain('Student', 'Adm. no', 'RTE', 'Balance')
        ->and(collect($rows)->pluck(0)->filter()->values()->all())->toBe(['Student', 'Aarav Sharma', 'Total', 'Of it late'])
        ->and($rows[1][2])->toBe('Yes')
        ->and((float) $rows[1][8])->toBe(40000.0)
        ->and((float) collect($rows)->firstWhere(0, 'Total')[8])->toBe(40000.0);

    expect(collect(duesWorkbook($page, 'How late'))->pluck(0)->all())->toContain('Days late', '90+ days');

    // The defaulters view names its own file.
    $page->set('view', 'defaulters')->call('export')
        ->assertFileDownloaded('fee-defaulters-'.now()->format('Y-m-d').'.xlsx');
});

it('offers no Excel file for an empty list, and none without the ability', function () {
    Livewire::test(FeeDues::class)->assertDontSee('Export to Excel');

    billedInClass($this->five, 'Aarav');
    $page = Livewire::test(FeeDues::class);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]));
    $page->call('export')->assertForbidden();
});

it('puts every instalment a student owes on their row of the Excel file', function () {
    billedInClass($this->five, 'Aarav');

    $page = Livewire::test(FeeDues::class)->set('class', $this->five->id);
    $rows = duesWorkbook($page, 'All dues');

    $headings = $rows[0];
    $aarav = collect($rows)->firstWhere(0, 'Aarav Sharma');
    $amounts = collect($headings)->filter(fn ($h) => str_ends_with((string) $h, ' - amount'))->keys();

    // Four quarters owed, each with a due date and an amount column.
    expect($amounts)->toHaveCount(4)
        ->and($headings[10])->toBe('Tuition · Instalment 1 - due date')
        ->and($headings[11])->toBe('Tuition · Instalment 1 - amount')
        ->and($aarav[10])->toBe('20-04-2026')
        ->and($amounts->sum(fn ($i) => (float) $aarav[$i]))->toBe(40000.0)
        ->and((float) collect($rows)->firstWhere(0, 'Total')[11])->toBe((float) $aarav[11]);
});

it('counts only late instalments on the defaulter list, never ones still to come', function () {
    billedInClass($this->five, 'Aarav');

    // On 1 July only the first quarter (20 Apr) is late; the rest are still to come.
    $all = $this->reports->dues([], '2026-07-01')->first();
    $late = $this->reports->defaulters([], '2026-07-01')->first();

    expect($all['balance'])->toBe(40000.0)
        ->and($late['lines'])->toBeLessThan($all['lines'])
        ->and($late['balance'])->toBeLessThan($all['balance'])
        ->and($late['balance'])->toBeGreaterThan(0.0);
});

it('leaves coming instalments out of the defaulters Excel file', function () {
    $student = billedInClass($this->five, 'Aarav');

    $page = Livewire::test(FeeDues::class)->set('view', 'defaulters');
    $rows = duesWorkbook($page, 'Defaulters');
    $aarav = collect($rows)->firstWhere(0, 'Aarav Sharma');

    $lateLines = $this->reports->linesForStudents([$student->id], lateOnly: true)->get($student->id);
    $amounts = collect($rows[0])->filter(fn ($h) => str_ends_with((string) $h, ' - amount'))->keys();

    expect($rows[0][8])->toBe('Late amount')
        ->and($amounts)->toHaveCount($lateLines->count())
        ->and($lateLines->every(fn ($line) => $line->due_date->lt(today())))->toBeTrue()
        ->and((float) $aarav[8])->toBe(round((float) $lateLines->sum('balance'), 2));
});

it('shows the list fifty students a page, while the total counts everybody', function () {
    foreach (range(1, FeeDues::PER_PAGE + 1) as $n) {
        billedInClass($this->five, 'Child'.str_pad((string) $n, 3, '0', STR_PAD_LEFT));
    }

    $page = Livewire::test(FeeDues::class)
        ->assertSee('51 students')
        ->assertSee('Child001')
        ->assertDontSee('Child051');

    expect($page->viewData('rows')->count())->toBe(FeeDues::PER_PAGE)
        ->and($page->viewData('rows')->total())->toBe(FeeDues::PER_PAGE + 1);

    $page->call('nextPage')->assertSee('Child051')->assertDontSee('Child001');

    // A filter goes back to the first page.
    $page->set('search', 'Child05')->assertSee('Child051');
});
