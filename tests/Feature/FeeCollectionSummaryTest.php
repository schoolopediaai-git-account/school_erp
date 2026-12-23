<?php

use App\Livewire\Reports\FeeCollectionSummary;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Fee collection summary: one row per student for a session - each one-time
| head, each instalment's paid / due / concession / waive off / late fee, the
| year's payable, paid and balance (FeeStandingFigures), and the totals - on
| screen and in Excel.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-10-20 10:00:00');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->five->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    $this->six->sections()->attach([$this->a->id => ['school_id' => $this->school->id, 'is_active' => true]]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id]);
    // Charged once, on the first instalment of the quarterly list.
    $fees->saveHead(['code' => 'ADM', 'name' => 'Admission', 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id, 'charge_once' => true]);

    $structure = $fees->saveStructure(['code' => 'SCHOOL', 'name' => 'Whole school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'ADM', 'amount' => 5000, 'instalment_seq' => 1],
    ]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $enrol = function (string $first, SchoolClass $class, Section $section, string $status = 'ACTIVE'): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
        ]);
        $enrollment = Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $section->id, 'status' => 'ACTIVE',
        ]);

        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');
        $enrollment->update(['status' => $status]);

        return $student;
    };

    $this->yashvi = $enrol('Yashvi', $this->five, $this->a);
    $this->kabir = $enrol('Kabir', $this->five, $this->b);
    $this->ira = $enrol('Ira', $this->six, $this->a);
    $this->left = $enrol('Leela', $this->six, $this->a, 'LEFT');

    $collect = app(FeeCollectionService::class);
    $collect->collect($this->yashvi, 15000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $this->cancelled = $collect->collect($this->ira, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $collect->cancel($this->cancelled, 'Wrong student');

    // Kabir's second quarter of tuition let off in full.
    $q2 = FeeDemand::query()->where('student_id', $this->kabir->id)->where('instalment_seq', 2)
        ->whereHas('head', fn ($q) => $q->where('code', 'TUI'))->firstOrFail();
    app(FeeLedgerService::class)->waive($q2, 10000, 'Hardship', '2026-07-01');
});

afterEach(function () {
    Carbon::setTestNow();
});

function summaryReport(array $filters = []): array
{
    return app(FeeCollectionSummaryService::class)->report(
        AcademicSession::query()->firstOrFail(),
        $filters['class'] ?? [],
        $filters['section'] ?? null,
        $filters['students'] ?? 'active',
        $filters['search'] ?? '',
    );
}

function summaryRow(array $report, Student $student): array
{
    return collect($report['rows'])->first(fn (array $r) => $r['student']->id === $student->id);
}

// ------------------------------------------------------------------ access

it('keeps out a guest and a teacher, lets in the accountant, and is on the menu', function () {
    auth()->logout();
    $this->get('/reports/fees/summary')->assertRedirect();

    app(RoleAbilities::class)->forget();
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]))
        ->get('/reports/fees/summary')->assertForbidden();

    $accountant = User::factory()->create(['role_id' => Role::where('code', 'accountant')->value('id')]);
    $this->actingAs($accountant)->get('/reports/fees/summary')->assertOk()->assertSee('Fee collection summary');
    $this->actingAs($accountant)->get('/dashboard')->assertSee(route('reports.fees.summary'), false);
});

// ----------------------------------------------------------------- columns

it('gives a charge-once head its own column and the quarterly heads four instalments', function () {
    $report = summaryReport();

    expect(array_column($report['heads'], 'name'))->toBe(['Admission'])
        ->and(array_column($report['instalments'], 'label'))->toBe(['Instalment 1', 'Instalment 2', 'Instalment 3', 'Instalment 4'])
        ->and($report['instalments'][0]['hint'])->toBe('Apr 2026');
});

it('shows a one-time head added in Fee setup without any change to the report', function () {
    $once = app(FeeStructureService::class)->savePlan(['code' => 'ONCE', 'name' => 'One time', 'cycle' => FeePlan::ONE_TIME]);
    app(FeeStructureService::class)->saveHead(['code' => 'CAU', 'name' => 'Caution money', 'kind_code' => 'TUITION', 'fee_plan_id' => $once->id]);

    expect(array_column(summaryReport()['heads'], 'name'))->toContain('Admission', 'Caution money');

    Livewire::test(FeeCollectionSummary::class)->assertSee('Caution money');
});

// ------------------------------------------------------------------ money

it('reads paid, due and balance from the ledger', function () {
    $row = summaryRow(summaryReport(), $this->yashvi);

    // 45,000 billed (40,000 tuition + 5,000 admission), 15,000 paid.
    expect($row['payable'])->toBe(45000.0)
        ->and($row['paid'])->toBe(15000.0)
        ->and($row['balance'])->toBe(30000.0)
        ->and($row['heads'][FeeHead::where('code', 'ADM')->value('id')]['paid'] + array_sum(array_column($row['instalments'], 'paid')))->toBe(15000.0);
});

it('puts a waive off under its instalment as a waive off, not paid, off the balance and off Payable', function () {
    $report = summaryReport();
    $row = summaryRow($report, $this->kabir);
    $q2 = $report['instalments'][1]['key'];

    expect($row['instalments'][$q2]['waiver'])->toBe(10000.0)
        ->and($row['instalments'][$q2]['concession'])->toBe(0.0)
        ->and($row['instalments'][$q2]['balance'])->toBe(0.0)
        ->and($row['paid'])->toBe(0.0)
        ->and($row['waiver'])->toBe(10000.0)
        ->and($row['concession'])->toBe(0.0)
        // Owner, 2026-12-15: Payable = fees + late fee - concession - waive off.
        ->and($row['payable'])->toBe(35000.0)
        ->and($row['balance'])->toBe(35000.0);
});

it('counts nothing for a cancelled receipt', function () {
    $row = summaryRow(summaryReport(), $this->ira);

    // Cancelling the receipt posts the late fee now owed on Ira's overdue
    // lines (2,500), so the balance is the 45,000 billed plus that.
    expect($row['paid'])->toBe(0.0)
        ->and($row['fine'])->toBe(2500.0)
        ->and($row['payable'])->toBe(47500.0)
        ->and($row['balance'])->toBe(47500.0);
});

it('totals every student on the list', function () {
    $totals = summaryReport()['totals'];

    // 135,000 billed + 2,500 late fee (Ira) - 10,000 waived off (Kabir).
    expect($totals['payable'])->toBe(127500.0)
        ->and($totals['paid'])->toBe(15000.0)
        ->and($totals['waiver'])->toBe(10000.0)
        ->and($totals['concession'])->toBe(0.0)
        ->and($totals['balance'])->toBe(112500.0);
});

// ----------------------------------------------------------------- filters

it('narrows to a class, then a section, and lists TC students apart', function () {
    $names = fn (array $report) => collect($report['rows'])->map(fn (array $r) => $r['student']->first_name)->all();

    expect($names(summaryReport()))->toBe(['Yashvi', 'Kabir', 'Ira'])
        ->and($names(summaryReport(['class' => [$this->five->id]])))->toBe(['Yashvi', 'Kabir'])
        ->and($names(summaryReport(['class' => [$this->five->id], 'section' => $this->b->id])))->toBe(['Kabir'])
        ->and($names(summaryReport(['class' => [$this->five->id, $this->six->id]])))->toBe(['Yashvi', 'Kabir', 'Ira'])
        // A section is ignored once two classes are picked.
        ->and($names(summaryReport(['class' => [$this->five->id, $this->six->id], 'section' => $this->b->id])))->toBe(['Yashvi', 'Kabir', 'Ira'])
        ->and($names(summaryReport(['students' => 'tc'])))->toBe(['Leela']);
});

it('empties the section when the classes change, and shows the totals row', function () {
    Livewire::test(FeeCollectionSummary::class)
        ->assertSet('session', $this->session->id)
        ->assertSee('Total (all pages)')
        ->assertSee('Yashvi')
        ->set('class', [$this->five->id])
        ->set('section', $this->b->id)
        ->assertSee('Kabir')
        ->assertDontSee('Yashvi')
        ->set('class', [$this->five->id, $this->six->id])
        ->assertSet('section', null)
        ->assertSee('Yashvi')
        ->assertSee('Ira');
});

it('reads several classes from the address and drops ones that do not exist', function () {
    Livewire::withQueryParams(['class' => [$this->six->id, 'x', 99999]])
        ->test(FeeCollectionSummary::class)
        ->assertSet('class', [$this->six->id])
        ->assertSee('Ira')
        ->assertDontSee('Kabir');
});

// ------------------------------------------------------------------ export

it('finds a student by name or admission number', function () {
    $byName = summaryReport(['search' => 'yash']);
    expect(collect($byName['rows'])->pluck('student.id')->all())->toBe([$this->yashvi->id]);

    $byNumber = summaryReport(['search' => (string) $this->ira->admission_no]);
    expect(collect($byNumber['rows'])->pluck('student.id')->all())->toBe([$this->ira->id]);

    Livewire::test(FeeCollectionSummary::class)
        ->set('search', 'Kabir')
        ->assertSee('Kabir')
        ->assertDontSee('Yashvi')
        ->call('clearFilters')
        ->assertSet('search', '');
});

it('exports the list to Excel named after the session', function () {
    Livewire::test(FeeCollectionSummary::class)
        ->call('export')
        ->assertFileDownloaded('fee-collection-summary-2026-27.xlsx');

    $report = summaryReport();
    $service = app(FeeCollectionSummaryService::class);
    $rows = iterator_to_array($service->sheetRows($report), false);

    expect($service->headings($report))->toContain('Admission - Paid', 'Instalment 2 - Waive off', 'Instalment 2 - Concession', 'Concession', 'Waive off', 'RTE claim', 'Balance')
        ->and(count($rows))->toBe(5)                       // three students, a blank line, the total
        ->and(end($rows)[1])->toBe('Total')
        ->and(end($rows)[array_key_last(end($rows))])->toBe(112500.0);
});

it('offers the sections of the session picked on the page, and drops one that session does not run', function () {
    // Last year Class V ran only section C.
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);
    $this->five->sectionsIn($old->id)->attach($c->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $screen = Livewire::test(FeeCollectionSummary::class)
        ->set('class', [$this->five->id])
        ->set('section', $this->b->id);

    expect($screen->viewData('sections'))->toBe([$this->a->id => 'A', $this->b->id => 'B']);

    $screen->set('session', $old->id)->assertSet('section', null);

    expect($screen->viewData('sections'))->toBe([$c->id => 'C']);
});
