<?php

use App\Livewire\Reports\FeeHeadWiseCollection;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\LwtcStudent;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeHeadWiseCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\LwtcService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Fee collection head-wise: receipts over a date range split by fee head,
| beside the session's Payable / Paid / Concession / Waive off / Balance
| (FeeStandingFigures), student by student under each class with a subtotal,
| class by class or type by type. Every student the Students filter lists is
| a row, paid in these dates or not (owner, 2026-12-15).
*/

beforeEach(function () {
    Carbon::setTestNow('2026-04-20 10:00:00');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->five->sections()->attach([$a->id => ['school_id' => $this->school->id, 'is_active' => true]]);
    $this->six->sections()->attach([$a->id => ['school_id' => $this->school->id, 'is_active' => true]]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $fees = app(FeeStructureService::class);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, AcademicSession::query()->firstOrFail(), '2026-04-20', graceDays: 7);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id]);
    $fees->saveHead(['code' => 'ADM', 'name' => 'Admission', 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id, 'charge_once' => true]);

    $structure = $fees->saveStructure(['code' => 'SCHOOL', 'name' => 'Whole school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'ADM', 'amount' => 5000, 'instalment_seq' => 1],
    ]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $session = AcademicSession::query()->firstOrFail();
    $enrol = function (string $first, SchoolClass $class) use ($a, $session): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $a->id, 'status' => 'ACTIVE',
        ]);
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->yashvi = $enrol('Yashvi', $this->five);
    $this->aarav = $enrol('Aarav', $this->five);
    $this->ira = $enrol('Ira', $this->six);
    $this->kabir = $enrol('Kabir', $this->six);

    $collect = app(FeeCollectionService::class);
    // Previous year first, then by instalment: the admission fee, then tuition.
    $collect->collect($this->yashvi, 15000, ['mode_code' => 'CASH', 'on' => '2026-04-10']);
    $collect->collect($this->aarav, 3000, ['mode_code' => 'UPI', 'on' => '2026-04-12']);
    $collect->collect($this->ira, 8000, ['mode_code' => 'CASH', 'on' => '2026-04-15']);
    $collect->cancel($collect->collect($this->kabir, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-15']), 'Wrong student');
});

afterEach(function () {
    Carbon::setTestNow();
});

function headWise(array $filters = []): array
{
    return app(FeeHeadWiseCollectionService::class)->report(['from' => '2026-04-01', 'to' => '2026-04-30', ...$filters]);
}

function headKey(array $report, string $name): string
{
    return collect($report['heads'])->firstWhere('name', $name)['key'];
}

it('keeps out a teacher, lets in the accountant, and is on the menu', function () {
    app(RoleAbilities::class)->forget();
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]))
        ->get('/reports/fees/head-wise')->assertForbidden();

    $accountant = User::factory()->create(['role_id' => Role::where('code', 'accountant')->value('id')]);
    $this->actingAs($accountant)->get('/reports/fees/head-wise')->assertOk()->assertSee('Fee collection head-wise');
    $this->actingAs($accountant)->get('/dashboard')->assertSee(route('reports.fees.head-wise'), false);
});

it('splits each student’s money by head, grouped class by class in class order', function () {
    $report = headWise();
    $tui = headKey($report, 'Tuition');
    $adm = headKey($report, 'Admission');

    expect(array_column($report['groups'], 'class'))->toBe(['V / A', 'VI / A'])
        // Names in order inside a class.
        ->and(array_column($report['groups'][0]['rows'], 'name'))->toBe(['Aarav Test', 'Yashvi Test']);

    $yashvi = collect($report['groups'][0]['rows'])->firstWhere('name', 'Yashvi Test');
    expect($yashvi['heads'][$adm])->toBe(5000.0)
        ->and($yashvi['heads'][$tui])->toBe(10000.0)
        ->and($yashvi['total'])->toBe(15000.0)
        ->and($report['groups'][0]['totals']['heads'][$adm])->toBe(5000.0)
        ->and($report['groups'][0]['totals']['total'])->toBe(18000.0);
});

it('counts only issued receipts in the range, and agrees with the Fee collection report', function () {
    $report = headWise();
    $kabir = collect($report['groups'])->pluck('rows')->flatten(1)->firstWhere('name', 'Kabir Test');

    // Kabir is listed (on the roll) but his only receipt was cancelled: nothing received.
    expect($kabir['total'])->toBe(0.0)
        ->and($kabir['receipts'])->toBe(0)
        ->and($kabir['paid'])->toBe(0.0)
        ->and($report['totals']['strength'])->toBe(4)
        ->and($report['totals']['students'])->toBe(3)
        ->and($report['totals']['total'])->toBe(26000.0)
        ->and($report['totals']['receipts'])->toBe(3)
        ->and(array_sum($report['totals']['heads']) + $report['totals']['fine'] + $report['totals']['advance'])->toBe(26000.0);

    $collected = app(FeeCollectionReportService::class)->summary(['from' => '2026-04-01', 'to' => '2026-04-30']);
    expect((float) $collected['total'])->toBe(26000.0);
});

it('narrows by class, section, mode and search', function () {
    expect(headWise(['class_id' => $this->six->id])['totals']['total'])->toBe(8000.0)
        ->and(headWise(['mode_code' => 'UPI'])['totals']['total'])->toBe(3000.0)
        ->and(headWise(['search' => 'Yashvi'])['totals']['students'])->toBe(1)
        ->and(headWise(['to' => '2026-04-12'])['totals']['total'])->toBe(18000.0);
});

it('shows student-wise or class-wise on screen and exports to Excel', function () {
    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30', 'by' => 'students'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSee('Yashvi Test')
        ->assertSee('Total V / A')
        ->assertSee('Grand total')
        ->set('by', 'classes')
        ->assertDontSee('Yashvi Test')
        ->assertSee('VI / A')
        ->set('class', $this->five->id)
        ->assertSet('section', null)
        ->call('export')
        ->assertFileDownloaded('fee-collection-head-wise-2026-04-01-to-2026-04-30.xlsx');

    $service = app(FeeHeadWiseCollectionService::class);
    $report = headWise();
    $rows = $service->sheetRows($report, 'students');

    expect($service->headings($report, 'students'))->toContain('Tuition', 'Admission', 'Late fee', 'Payable', 'Concession', 'Waive off', 'Paid', 'Balance', 'Receipts')
        // Two + two students, a subtotal per class, the grand total.
        ->and(count($rows))->toBe(7)
        ->and(end($rows)[0])->toBe('Grand total')
        ->and(count($service->sheetRows($report, 'classes')))->toBe(3);
});

it('pages student-wise by Rows a page, a class running over two pages with its subtotal on the last', function () {
    $group = fn (string $key, int $students) => ['key' => $key, 'rows' => range(1, $students)];
    $groups = [$group('a', 6), $group('b', 7), $group('c', 3)];

    $one = FeeHeadWiseCollection::page($groups, 10, 1);
    $two = FeeHeadWiseCollection::page($groups, 10, 2);

    expect($one['total'])->toBe(16)
        ->and(array_column($one['groups'], 'key'))->toBe(['a', 'b'])
        ->and($one['groups'][0]['ends'])->toBeTrue()
        // Class b: 4 students here, 3 on the next page, its subtotal there.
        ->and($one['groups'][1]['rows'])->toBe([1, 2, 3, 4])
        ->and($one['groups'][1]['ends'])->toBeFalse()
        ->and(array_column($two['groups'], 'key'))->toBe(['b', 'c'])
        ->and($two['groups'][0]['rows'])->toBe([5, 6, 7])
        ->and($two['groups'][0]['continued'])->toBeTrue()
        ->and($two['groups'][0]['ends'])->toBeTrue()
        ->and(FeeHeadWiseCollection::page([], 10, 1))->toBe(['groups' => [], 'total' => 0]);

    // On the screen: 10 a page by default, Rows a page to change it, standard page links.
    Livewire::test(FeeHeadWiseCollection::class)
        ->set('by', 'students')
        ->assertSet('perPage', 10)
        ->set('perPage', 25)->assertSet('perPage', 25)
        ->set('perPage', 7)->assertSet('perPage', 10);
});

it('splits by student type - LWTC, then RTE, then the admission type - and narrows to one type', function () {
    $lookups = app(LookupCatalogue::class);
    $this->yashvi->update(['is_rte' => true]);
    $this->ira->update(['status_id' => $lookups->id('student_status', $lookups->firstMappedTo('student_status', 'LWTC'))]);
    // LWTC wins over RTE.
    $this->ira->update(['is_rte' => true]);
    // Kabir (receipt cancelled) shares Aarav's admission type.
    $this->kabir->update(['admission_type_id' => $this->aarav->fresh()->admission_type_id]);

    $service = app(FeeHeadWiseCollectionService::class);
    $report = headWise();
    $types = $service->types();

    // Active students (the default): Ira is LWTC, so she is not listed.
    expect(array_column($report['types'], 'class'))->toBe([$types['rte'], $types['a'.$this->aarav->fresh()->admission_type_id]])
        ->and(array_column(array_column($report['types'], 'totals'), 'total'))->toBe([15000.0, 3000.0])
        ->and(collect($report['groups'][0]['rows'])->firstWhere('name', 'Yashvi Test')['type_label'])->toBe('RTE')
        // Total students counts every listed student of the type, paid or
        // not: Kabir's only receipt was cancelled, so he is in the total only.
        ->and(array_column(array_column($report['types'], 'totals'), 'strength'))->toBe([1, 2])
        ->and(array_column(array_column($report['types'], 'totals'), 'students'))->toBe([1, 1])
        ->and($report['totals']['strength'])->toBe(3)
        ->and(headWise(['class_id' => $this->five->id])['totals']['strength'])->toBe(2)
        ->and(headWise(['type' => 'rte'])['totals']['strength'])->toBe(1);

    // LWTC students on their own, under the Students filter.
    $left = headWise(['students' => 'lwtc']);
    expect(array_column($left['types'], 'class'))->toBe([$types['lwtc']])
        ->and($left['totals']['total'])->toBe(8000.0);

    // A type with students but nobody paying under it is still listed, at 0.
    $this->kabir->update(['is_rte' => true]);
    $rteRow = collect(headWise(['class_id' => $this->six->id])['types'])->firstWhere('key', 'rte');
    expect($rteRow['totals']['strength'])->toBe(1)
        ->and($rteRow['totals']['students'])->toBe(0)
        ->and($rteRow['totals']['total'])->toBe(0.0);
    $this->kabir->update(['is_rte' => false]);

    $rte = headWise(['type' => 'rte']);
    expect($rte['totals']['total'])->toBe(15000.0)
        ->and($rte['totals']['students'])->toBe(1);

    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30', 'by' => 'types'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSet('students', 'active')
        ->assertDontSee('Yashvi Test')
        ->set('type', 'nonsense')
        ->assertSet('type', '')
        // LWTC is the Students filter's, not a type to pick.
        ->set('type', 'lwtc')
        ->assertSet('type', '')
        ->set('type', 'rte')
        ->call('export')
        ->assertFileDownloaded();

    expect(array_slice($service->headings($report, 'types'), 0, 3))->toBe(['Student type', 'Total students', 'Paid students'])
        ->and(array_slice(collect($service->sheetRows($report, 'types'))->last(), 0, 3))->toBe(['Grand total', 3, 2])
        ->and(count($service->sheetRows($report, 'types')))->toBe(3);
});

it('adds money taken on LWTC receipts as its own column, in Total, under the LWTC type', function () {
    $lwtc = app(LwtcService::class);
    $lwtc->mark([$this->kabir->id], '2026-04-16', null, auth()->id());
    $row = LwtcStudent::query()->where('student_id', $this->kabir->id)->firstOrFail();
    $lwtc->setDue($row, 10000, auth()->id());
    $lwtc->receive($row, ['amount' => 2500, 'mode_code' => 'CASH', 'received_at' => '2026-04-18 11:00'], auth()->id());
    $lwtc->cancel($lwtc->receive($row, ['amount' => 900, 'mode_code' => 'CASH', 'received_at' => '2026-04-18 12:00'], auth()->id()), 'Typed wrong', auth()->id());

    $service = app(FeeHeadWiseCollectionService::class);

    // Active students (the default) leave Kabir out now he is LWTC.
    expect(headWise()['has_lwtc'])->toBeFalse()
        ->and(collect(headWise()['groups'])->pluck('rows')->flatten(1)->pluck('name')->all())->not->toContain('Kabir Test');

    $lwtcOnly = ['students' => 'lwtc'];
    $report = headWise($lwtcOnly);
    $kabir = collect($report['groups'])->pluck('rows')->flatten(1)->firstWhere('name', 'Kabir Test');

    expect($report['has_lwtc'])->toBeTrue()
        ->and($kabir['lwtc'])->toBe(2500.0)
        ->and($kabir['total'])->toBe(2500.0)
        // LWTC receipts are in Paid (owner, 2026-12-15), but never taken off Balance.
        ->and($kabir['paid'])->toBe(2500.0)
        ->and($kabir['balance'])->toBe($kabir['payable'])
        ->and($kabir['type'])->toBe('lwtc')
        ->and($report['totals']['total'])->toBe(2500.0)
        ->and($report['types'][0]['class'])->toBe('LWTC')
        ->and($report['types'][0]['totals']['lwtc'])->toBe(2500.0)
        ->and($service->headings($report, 'classes'))->toContain('LWTC paid')
        // Narrowed by class like everything else.
        ->and(headWise([...$lwtcOnly, 'class_id' => $this->five->id])['has_lwtc'])->toBeFalse()
        // The due stands whatever the mode, so the LWTC columns stay.
        ->and(headWise([...$lwtcOnly, 'mode_code' => 'UPI'])['has_lwtc'])->toBeTrue()
        ->and(headWise([...$lwtcOnly, 'mode_code' => 'UPI'])['totals']['lwtc'])->toBe(0.0);

    // Due 10,000; 2,500 received (the 900 cancelled never counts); 7,500 left.
    expect($kabir['lwtc_due'])->toBe(10000.0)
        ->and($kabir['lwtc_balance'])->toBe(7500.0)
        ->and($report['types'][0]['totals']['lwtc_due'])->toBe(10000.0)
        ->and($report['types'][0]['totals']['lwtc_balance'])->toBe(7500.0)
        ->and($service->grandTotals($report, 'types')['lwtc_balance'])->toBe(7500.0)
        ->and(collect($service->groupsFor($report, 'classes'))->firstWhere('class', 'VI / A')['totals']['lwtc_due'])->toBe(10000.0)
        ->and($service->headings($report, 'types'))->toContain('LWTC due', 'LWTC paid', 'LWTC balance')
        // Balance on the last day of the range: before the receipt, all of it.
        ->and(headWise([...$lwtcOnly, 'to' => '2026-04-17'])['totals']['lwtc_balance'])->toBe(10000.0);

    // No LWTC money or due, no column.
    expect($service->headings(headWise(['class_id' => $this->five->id]), 'classes'))->not->toContain('LWTC paid');

    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30', 'by' => 'types', 'students' => 'lwtc'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSee('LWTC paid')
        ->assertSee('2,500.00');
});

it('drills down from a student type to its classes, with total and paid students, and back', function () {
    $this->yashvi->update(['is_rte' => true]);
    // Kabir: RTE, his only receipt cancelled - in Total students, not paid.
    $this->kabir->update(['is_rte' => true]);

    $service = app(FeeHeadWiseCollectionService::class);
    $classes = $service->groupsFor(headWise(['type' => 'rte']), 'classes');

    expect(array_column($classes, 'class'))->toBe(['V / A', 'VI / A'])
        ->and(array_column(array_column($classes, 'totals'), 'strength'))->toBe([1, 1])
        ->and(array_column(array_column($classes, 'totals'), 'students'))->toBe([1, 0])
        ->and(array_column(array_column($classes, 'totals'), 'total'))->toBe([15000.0, 0.0])
        ->and(array_slice($service->headings(headWise(), 'classes'), 0, 3))->toBe(['Class', 'Total students', 'Paid students']);

    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSet('by', 'types')
        ->call('drill', 'rte')
        ->assertSet('by', 'classes')
        ->assertSet('type', 'rte')
        ->assertSee('VI / A')
        ->assertSee('All student types')
        ->call('allTypes')
        ->assertSet('by', 'types')
        ->assertSet('type', '')
        ->call('drill', 'nonsense')
        ->assertSet('type', '');
});

it('drills down from a class to its students, keeping the type, and back', function () {
    $section = $this->yashvi->enrollments()->value('section_id');

    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30', 'by' => 'classes'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSee('drillClass', false)
        ->call('drillClass', $this->five->id.'-'.$section)
        ->assertSet('by', 'students')
        ->assertSet('class', $this->five->id)
        ->assertSet('section', $section)
        ->assertSee('Yashvi Test')
        ->assertDontSee('Ira Test')
        ->assertSee('All classes')
        ->call('allClasses')
        ->assertSet('by', 'classes')
        ->assertSet('class', null)
        ->assertSet('section', null)
        // A class the school does not have changes nothing.
        ->call('drillClass', '999999-1')
        ->assertSet('by', 'classes');
});

it('shows the session Payable - late fee in, concessions and waive offs out - and the Balance against what came in', function () {
    $service = app(FeeHeadWiseCollectionService::class);
    $ledger = app(FeeLedgerService::class);
    $billed = fn (Student $student) => (float) FeeDemand::query()
        ->where('student_id', $student->id)->where('status', '!=', 'CANCELLED')->sum('gross_amount');
    $row = fn (array $report, string $name) => collect($report['groups'])->pluck('rows')->flatten(1)->firstWhere('name', $name);

    $yashvi = $row(headWise(), 'Yashvi Test');
    expect($yashvi['payable'])->toBe($billed($this->yashvi))
        ->and($yashvi['paid'])->toBe(15000.0)
        ->and($service->balance($yashvi))->toBe($billed($this->yashvi) - 15000.0);

    // A late fee of 300 adds; 100 of it waived, and a 500 concession, take off.
    $demand = FeeDemand::query()->where('student_id', $this->yashvi->id)->where('status', 'OPEN')->orderByDesc('due_date')->firstOrFail();
    $ledger->fine($demand, 300, '2026-04-18', 'Late fee');
    $ledger->waive($demand, 100, 'Late fee waived', '2026-04-18');
    $ledger->concession($demand, 500, '2026-04-18', 'Sibling');

    $report = headWise();
    $yashvi = $row($report, 'Yashvi Test');
    expect($yashvi['payable'])->toBe($billed($this->yashvi) + 300 - 100 - 500)
        ->and($yashvi['concession'])->toBe(500.0)
        ->and($yashvi['waiver'])->toBe(100.0)
        ->and($service->balance($yashvi))->toBe($billed($this->yashvi) + 300 - 100 - 500 - 15000.0);

    // Kabir paid nothing (receipt cancelled): his payable is all balance.
    $six = collect($service->groupsFor($report, 'classes'))->firstWhere('class', 'VI / A');
    expect($six['totals']['payable'])->toBe($billed($this->ira) + $billed($this->kabir))
        ->and($six['totals']['paid'])->toBe(8000.0)
        ->and($service->balance($six['totals']))->toBe($six['totals']['payable'] - 8000.0)
        ->and($service->headings($report, 'classes'))->toContain('Payable', 'Paid', 'Balance');

    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30', 'by' => 'classes'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSee('Fees + late fee − concession − waive off.')
        ->assertSee('Payable − fees and late fee received in these dates.')
        ->assertSee('Balance');
});

it('shows the same figures as graphs on the Graph tab, and a bar drills down like the table', function () {
    $this->yashvi->update(['is_rte' => true]);
    $service = app(FeeHeadWiseCollectionService::class);
    $report = headWise();

    $charts = $service->charts($report, 'types', $service->groupsFor($report, 'types'));
    $rte = array_search('rte', $charts['collection']['ids'], true);
    $rteGroup = collect($report['types'])->firstWhere('key', 'rte');

    // Paid + balance = the type's total payable; students are counts beside.
    expect($charts['collection']['series'][0]['data'][$rte])->toBe(15000.0)
        ->and($charts['collection']['series'][0]['data'][$rte] + $charts['collection']['series'][1]['data'][$rte])->toBe($rteGroup['totals']['payable'])
        ->and($charts['students']['series'][1]['data'][$rte])->toBe(1)
        ->and(array_sum($charts['heads']['series'][0]['data']))->toBe(26000.0)
        // A student's bar is not a drill-down; there is no students chart.
        ->and($service->charts($report, 'students', $report['groups'])['collection']['clickable'])->toBeFalse()
        ->and($service->charts($report, 'students', $report['groups'])['students'])->toBeNull();

    $section = $this->yashvi->enrollments()->value('section_id');

    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30'])
        ->test(FeeHeadWiseCollection::class)
        ->assertSet('tab', 'table')
        ->call('showTab', 'graph')
        ->assertSet('tab', 'graph')
        ->assertSee('Paid and balance')
        ->assertSee('Received by fee head')
        ->assertDontSeeHtml('dusk="head-wise-table"')
        ->call('chartClick', 'collection', 'rte')
        ->assertSet('by', 'classes')
        ->assertSet('type', 'rte')
        ->call('chartClick', 'collection', $this->five->id.'-'.$section)
        ->assertSet('by', 'students')
        ->assertSet('class', $this->five->id)
        // Student by student: the table, even on the Graph tab.
        ->assertSeeHtml('dusk="head-wise-table"')
        ->assertDontSee('Paid and balance')
        ->call('chartClick', 'collection', $this->yashvi->id)
        ->assertSet('by', 'students')
        ->call('showTab', 'nonsense')
        ->assertSet('tab', 'table');
});
