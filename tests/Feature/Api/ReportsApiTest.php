<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\DayBookService;
use App\Services\AttendanceService;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeDuesReportService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Api\Reports\Reports;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/reports (director view, director-app-contract.md §2): the list by
| ability, one shape for every report, each key behind its own ability, and
| figures that are the web report's own service's.
|
| Tuesday 12 May 2026: one instalment due 20/04 is late, receipts in April and May.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-05-12 10:00:00'));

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
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->five->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $this->admin = User::factory()->create(['name' => 'Director', 'role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);
    $enrol = function (string $first, SchoolClass $class, Section $section, bool $rte = false) use ($ledger) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Das', 'category_code' => 'GEN', 'is_rte' => $rte,
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $section->id,
            'status' => 'ACTIVE',
        ]);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->asha = $enrol('Asha', $this->five, $this->a, rte: true);
    $this->bina = $enrol('Bina', $this->five, $this->b);
    $this->chandu = $enrol('Chandu', $this->six, $this->a);

    $collect = app(FeeCollectionService::class);
    $this->april = $collect->collect($this->asha, 10000, ['mode_code' => 'CASH', 'on' => '2026-04-20']);
    $this->may = $collect->collect($this->chandu, 6000, ['mode_code' => 'CASH', 'on' => '2026-05-12']);

    $this->token = fn (array $abilities) => Sanctum::actingAs($this->admin, $abilities);
});

/** Every ability a report route carries. */
function reportAbilities(): array
{
    return array_values(array_unique(Reports::ABILITIES));
}

// ------------------------------------------------------------------- list

it('lists only the reports the token may open, in the contract order', function () {
    ($this->token)(reportAbilities());

    $this->getJson('/api/v1/reports')
        ->assertOk()
        ->assertJsonPath('data.0', ['key' => 'fees-collection', 'title' => 'Fee collection (date-wise)', 'group' => 'Fees'])
        ->assertJsonPath('data.*.key', array_keys(Reports::BUILDERS))
        ->assertJsonPath('data.6.group', 'Accounts')
        ->assertJsonPath('data.7.group', 'Staff')
        ->assertJsonPath('data.8.group', 'Students');

    ($this->token)(['reports.fees.defaulters', 'accounts.view']);

    $this->getJson('/api/v1/reports')
        ->assertOk()
        ->assertJsonPath('data.*.key', ['fees-defaulters', 'accounts-dashboard']);

    ($this->token)([]);
    $this->getJson('/api/v1/reports')->assertOk()->assertExactJson(['data' => []]);
});

it('refuses each report without its own ability, naming it', function () {
    ($this->token)(['accounts.view']);

    foreach (Reports::ABILITIES as $key => $ability) {
        if ($ability === 'accounts.view') {
            continue;
        }

        $this->getJson("/api/v1/reports/{$key}")
            ->assertForbidden()
            ->assertJsonPath('code', 'missing_ability')
            ->assertJsonPath('message', fn ($m) => str_contains($m, $ability));
    }

    $this->getJson('/api/v1/reports/nothing-here')->assertNotFound()->assertJsonPath('code', 'not_found');
});

// ------------------------------------------------------------------ shape

it('answers every report in the one shape the app reads', function (string $key) {
    ($this->token)(reportAbilities());

    $response = $this->getJson("/api/v1/reports/{$key}")
        ->assertOk()
        ->assertJsonPath('data.key', $key)
        ->assertJsonStructure([
            'data' => ['key', 'title', 'subtitle', 'filters', 'summary', 'columns', 'rows', 'totals', 'empty'],
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

    $data = $response->json('data');

    // Exactly one primary column; every kind one the contract knows.
    expect(collect($data['columns'])->where('primary', true))->toHaveCount(1);
    foreach ($data['columns'] as $column) {
        expect(array_keys($column))->toBe(['key', 'label', 'kind', 'primary'])
            ->and($column['kind'])->toBeIn(['text', 'money', 'number', 'percent', 'date', 'status']);
    }

    // A card that narrows the list carries a `drill`; one that does not has no such key.
    foreach ($data['summary'] as $stat) {
        expect(array_keys($stat))->toBeIn([['label', 'value', 'kind'], ['label', 'value', 'kind', 'drill']])
            ->and($stat['kind'])->toBeIn(['text', 'money', 'number', 'percent', 'date']);
        if (isset($stat['drill'])) {
            expect(array_keys($stat['drill']))->toBe(['title', 'query', 'key']);
        }
    }

    foreach ($data['filters'] as $filter) {
        expect(array_keys($filter))->toBe(['name', 'label', 'type', 'value', 'required', 'options', 'depends_on'])
            ->and($filter['type'])->toBeIn(['date', 'month', 'select'])
            ->and($filter['value'] === null || is_string($filter['value']))->toBeTrue();
    }

    // Every row has a cell for every column, and nothing else - but a
    // `drill` (one level down), which is never a column.
    $keys = array_column($data['columns'], 'key');
    foreach ($data['rows'] as $row) {
        expect(array_keys(array_diff_key($row, ['drill' => true])))->toEqualCanonicalizing($keys);
        if (isset($row['drill'])) {
            expect(array_keys($row['drill']))->toBe(['title', 'query', 'key'])
                ->and($row['drill']['key'] === null || array_key_exists($row['drill']['key'], Reports::BUILDERS))->toBeTrue();
        }
    }
    expect($data)->toHaveKey('totals_drill');

    if ($data['totals'] !== null) {
        expect(array_diff(array_keys($data['totals']), $keys))->toBe([]);
    }
})->with(array_keys(Reports::BUILDERS));

// ---------------------------------------------------------------- figures

it('shows a receipt in fee collection, with the same total as the web report', function () {
    ($this->token)(['fees.dues']);

    $response = $this->getJson('/api/v1/reports/fees-collection?from=2026-04-01&to=2026-05-31&show=receipts')
        ->assertOk()
        ->assertJsonPath('data.subtitle', '1 Apr 2026 to 31 May 2026')
        ->assertJsonPath('data.totals.collected', 16000)
        ->assertJsonPath('data.totals.relief', null)
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.rows.0.receipt_no', $this->april->receipt_no)
        ->assertJsonPath('data.rows.0.student', ['text' => 'Asha Das', 'rte' => true])
        ->assertJsonPath('data.rows.0.date', '2026-04-20')
        ->assertJsonPath('data.rows.1.student.rte', false);

    $web = app(FeeCollectionReportService::class)->summary(['from' => '2026-04-01', 'to' => '2026-05-31']);
    expect(collect($response->json('data.summary'))->firstWhere('label', 'Collected')['value'])->toEqual($web['total']);

    // No dates: today, as the page opens - only the May receipt.
    $this->getJson('/api/v1/reports/fees-collection')
        ->assertOk()
        ->assertJsonPath('data.filters.0.value', '2026-05-12')
        ->assertJsonPath('data.totals.collected', 6000);
});

it('narrows by class, and the section options are the chosen class own', function () {
    ($this->token)(['fees.dues']);

    $filters = $this->getJson('/api/v1/reports/fees-collection')->assertOk()->json('data.filters');
    $section = collect($filters)->firstWhere('name', 'section_id');
    expect($section['options'])->toBe([])
        ->and($section['depends_on'])->toBe('class_id')
        ->and(collect($filters)->firstWhere('name', 'class_id')['options'])->toContain(['value' => (string) $this->five->id, 'label' => 'Class V']);

    $response = $this->getJson("/api/v1/reports/fees-collection?from=2026-04-01&to=2026-05-31&class_id={$this->five->id}")->assertOk();
    expect(collect($response->json('data.filters'))->firstWhere('name', 'section_id')['options'])
        ->toBe([['value' => (string) $this->a->id, 'label' => 'A'], ['value' => (string) $this->b->id, 'label' => 'B']])
        ->and($response->json('data.totals.collected'))->toEqual(10000);

    // A section the class does not run is dropped, never obeyed.
    $this->getJson("/api/v1/reports/fees-collection?from=2026-04-01&to=2026-05-31&class_id={$this->six->id}&section_id={$this->b->id}")
        ->assertOk()
        ->assertJsonPath('data.filters.3.value', null)
        ->assertJsonPath('data.totals.collected', 6000);
});

it('gives the dues the web report gives, and only late lines to the defaulters', function () {
    ($this->token)(['reports.fees.dues', 'reports.fees.defaulters']);

    $service = app(FeeDuesReportService::class);
    $all = $service->totals($service->lines([]));
    $late = $service->totals($service->lines([], true));

    $this->getJson('/api/v1/reports/fees-dues')
        ->assertOk()
        ->assertJsonPath('data.totals.balance', fn ($v) => (float) $v === $all['balance'])
        ->assertJsonPath('data.subtitle', '2026-27');

    $defaulters = $this->getJson('/api/v1/reports/fees-defaulters')
        ->assertOk()
        ->assertJsonPath('data.totals.balance', fn ($v) => (float) $v === $late['balance'])
        ->json('data');

    expect($late['balance'])->toBeGreaterThan(0)
        ->and($all['balance'])->toBeGreaterThan($late['balance'])
        ->and(collect($defaulters['summary'])->pluck('label'))->not->toContain('Not due yet');
});

it('sums the session for every student in the fee summary', function () {
    ($this->token)(['fees.dues']);

    $response = $this->getJson('/api/v1/reports/fees-summary')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.totals.paid', 16000);

    expect(collect($response->json('data.rows'))->pluck('student.text')->all())->toBe(['Asha Das', 'Bina Das', 'Chandu Das']);
});

it('pages a long list fifty at a time', function () {
    ($this->token)(['fees.dues']);

    $ledger = app(FeeLedgerService::class);
    foreach (range(1, 52) as $i) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Kid'.$i, 'last_name' => 'Roy']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
        ]);
    }

    $this->getJson('/api/v1/reports/fees-summary?page=2')->assertOk()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.per_page', 50)
        ->assertJsonPath('meta.total', 55)
        ->assertJsonCount(5, 'data.rows')
        // Totals are of the whole list, not the page.
        ->assertJsonPath('data.totals.paid', 16000);

    $this->getJson('/api/v1/reports/fees-summary?page=abc')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('splits head-wise collection by view', function () {
    ($this->token)(['fees.dues']);

    $students = $this->getJson('/api/v1/reports/fees-head-wise?view=students')->assertOk()->json('data');
    expect(collect($students['columns'])->pluck('label'))->toContain('Tuition')
        ->and($students['totals']['total'])->toEqual(16000)
        // Every student on the roll is a row, paid in these dates or not (owner, 2026-12-15).
        ->and(count($students['rows']))->toBe(3);

    $this->getJson('/api/v1/reports/fees-head-wise?view=classes')->assertOk()
        ->assertJsonPath('data.totals.total', 16000)
        ->assertJsonPath('data.columns.1.key', 'strength');
});

it('drills head-wise down as the web page does: type, then classes, then students', function () {
    ($this->token)(['fees.dues']);

    // Types: each row opens its classes; the totals open every class.
    $types = $this->getJson('/api/v1/reports/fees-head-wise')->assertOk()->json('data');
    $paid = collect($types['rows'])->first(fn (array $row) => $row['total'] > 0);
    expect($paid['drill']['query'])->toMatchArray(['view' => 'classes'])
        ->and($paid['drill']['query'])->toHaveKey('type')
        ->and($types['totals_drill']['query'])->toBe(['view' => 'classes']);

    // Classes of that type: a row opens its students, class and section set.
    $classes = $this->getJson('/api/v1/reports/fees-head-wise?'.http_build_query($paid['drill']['query']))->assertOk()->json('data');
    expect(collect($classes['filters'])->firstWhere('name', 'type')['value'])->toBe($paid['drill']['query']['type'])
        ->and($classes['totals']['total'])->toEqual($paid['total']);
    $class = collect($classes['rows'])->first(fn (array $row) => $row['total'] > 0);
    expect($class['drill']['query']['view'])->toBe('students')
        ->and($class['drill']['query']['class_id'])->not->toBeNull();

    // Students: the last head-wise level - a student opens their own
    // collection (another key), and the totals open nothing.
    $query = array_filter([...$paid['drill']['query'], ...$class['drill']['query']]);
    $students = $this->getJson('/api/v1/reports/fees-head-wise?'.http_build_query($query))->assertOk()->json('data');
    expect($students['rows'])->not->toBeEmpty()
        ->and($students['rows'][0]['drill']['key'])->toBe('fees-collection')
        ->and($students['totals_drill'])->toBeNull()
        ->and($students['totals']['total'])->toEqual($class['total']);
});

it('gives the accounts dashboard the web dashboard figures', function () {
    ($this->token)(['accounts.view']);

    $web = app(DayBookService::class)->summary(CarbonImmutable::parse('2026-05-12'));

    $response = $this->getJson('/api/v1/reports/accounts-dashboard')->assertOk()
        ->assertJsonPath('data.filters', [])
        ->assertJsonPath('data.totals', null);

    $summary = collect($response->json('data.summary'));
    expect($summary->firstWhere('label', 'Income this month')['value'])->toEqual((float) $web['income'])
        ->and($summary->firstWhere('label', 'Pending approval')['value'])->toBe($web['pending'])
        ->and(count($response->json('data.rows')))->toBe($web['recent']->count());
});

it('reads staff attendance for a day and a month, without writing anything', function () {
    ($this->token)(['reports.attendance.staff']);

    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $bikram = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bikram', 'last_name' => 'Sen', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    app(AttendanceService::class)->markStaffDay($asha, CarbonImmutable::parse('2026-05-11'), AttendanceStatus::PRESENT);
    app(AttendanceService::class)->markStaffDay($bikram, CarbonImmutable::parse('2026-05-11'), AttendanceStatus::ABSENT);

    $day = $this->getJson('/api/v1/reports/staff-attendance?view=day&date=2026-05-11')->assertOk()->json('data');
    $rows = collect($day['rows'])->keyBy('staff');
    expect($rows['Asha Rao']['status'])->toBe(['text' => 'Present', 'tone' => 'good'])
        ->and($rows['Bikram Sen']['status'])->toBe(['text' => 'Absent', 'tone' => 'bad'])
        ->and(collect($day['filters'])->firstWhere('name', 'date')['depends_on'])->toBe('view');

    $month = $this->getJson('/api/v1/reports/staff-attendance')->assertOk()->json('data');
    expect(collect($month['filters'])->firstWhere('name', 'month')['value'])->toBe('2026-05')
        ->and($month['totals']['present'])->toBe(1)
        ->and($month['totals']['absent'])->toBe(1);

    $this->postJson('/api/v1/reports/staff-attendance')->assertStatus(405);
});

it('counts the roll class by class, and section by section once a class is picked', function () {
    ($this->token)(['students.incomplete']);

    $all = $this->getJson('/api/v1/reports/students-class-wise')->assertOk()->json('data');
    expect($all['totals']['total'])->toBe(3)
        ->and(collect($all['rows'])->pluck('group')->all())->toBe(['Class V', 'Class VI'])
        ->and(collect($all['filters'])->firstWhere('name', 'report')['value'])->toBe('details');

    $five = $this->getJson("/api/v1/reports/students-class-wise?class_id={$this->five->id}")->assertOk()->json('data');
    expect(collect($five['rows'])->pluck('group')->all())->toBe(['A', 'B'])
        ->and($five['columns'][0]['label'])->toBe('Section')
        ->and($five['totals']['total'])->toBe(2);
});

// ----------------------------------------------------------------- drills

/**
 * Follow a drill as the app does (director-app-contract.md §6): `query` laid
 * over the filters now applied (null clears one) - or, with a `key`, only
 * `query`, sent to that report.
 */
function followDrill($test, string $key, array $applied, array $drill): array
{
    $target = $drill['key'] ?? $key;
    $query = $drill['key'] !== null ? $drill['query'] : array_merge($applied, $drill['query']);
    $query = array_filter($query, fn ($v) => $v !== null && $v !== '');

    $data = $test->getJson("/api/v1/reports/{$target}?".http_build_query($query))->assertOk()->json('data');
    expect($data['key'])->toBe($target);

    return [$target, $query, $data];
}

/** The filters a report answered with, as the app sends them back. */
function appliedFilters(array $data): array
{
    return collect($data['filters'])->filter(fn (array $f) => $f['value'] !== null)->mapWithKeys(fn (array $f) => [$f['name'] => $f['value']])->all();
}

function statOf(array $data, string $label): array
{
    return collect($data['summary'])->firstWhere('label', $label) ?? throw new RuntimeException("No card {$label}.");
}

it('drills fee collection: a card narrows the list, a line opens the student', function () {
    ($this->token)(['fees.dues']);

    // A late fee receipt beside the plain ones, by another mode.
    $late = app(FeeCollectionService::class)->collect($this->bina, 4000, ['mode_code' => 'UPI', 'on' => '2026-05-12']);
    $top = $this->getJson('/api/v1/reports/fees-collection?from=2026-04-01&to=2026-05-31&show=receipts')->assertOk()->json('data');
    expect($top['totals']['collected'])->toEqual(20000);

    // A mode card: only that mode's receipts, its total the card's figure.
    $upi = collect($top['summary'])->first(fn (array $s) => str_starts_with($s['label'], 'Mode:') && $s['value'] == 4000);
    expect($upi['drill']['query']['card'])->toStartWith('mode:')->and($upi['drill']['key'])->toBeNull();
    [, $q, $byMode] = followDrill($this, 'fees-collection', appliedFilters($top), $upi['drill']);
    expect($byMode['totals']['collected'])->toEqual($upi['value'])
        ->and(collect($byMode['filters'])->firstWhere('name', 'card')['value'])->toBe($upi['drill']['query']['card'])
        ->and($byMode['subtitle'])->toContain($upi['label'])
        // The picked card does not drill again; the figures above the list stay whole.
        ->and(statOf($byMode, $upi['label']))->not->toHaveKey('drill')
        ->and(statOf($byMode, 'Collected')['value'])->toEqual(20000);

    // A class card, the same as the web page's By class line.
    $five = collect($top['summary'])->firstWhere('label', 'Class: V');
    [, , $byClass] = followDrill($this, 'fees-collection', appliedFilters($top), $five['drill']);
    expect($byClass['totals']['collected'])->toEqual($five['value'])->and($five['value'])->toEqual(14000);

    // A receipt line: that student's own collection, the last level.
    $line = collect($byMode['rows'])->first();
    expect($line['drill']['query'])->toMatchArray(['student_id' => (string) $this->bina->id, 'card' => null]);
    [, , $own] = followDrill($this, 'fees-collection', $q, $line['drill']);
    $student = collect($own['filters'])->firstWhere('name', 'student_id');
    expect($student['options'])->toBe([['value' => (string) $this->bina->id, 'label' => 'Bina Das']])
        ->and($own['totals']['collected'])->toEqual(4000)
        ->and($own['subtitle'])->toContain('Bina Das')
        ->and(collect($own['rows'])->pluck('drill')->filter()->all())->toBe([])
        ->and(collect($own['filters'])->firstWhere('name', 'card')['value'])->toBeNull();

    // Figures equal the web service's for the same filters.
    $web = app(FeeCollectionReportService::class)->listTotals(['from' => '2026-04-01', 'to' => '2026-05-31', 'show' => 'receipts', 'student_id' => $this->bina->id]);
    expect($web['total'])->toEqual(4000.0);

    // A card the page does not know is no card.
    $this->getJson('/api/v1/reports/fees-collection?from=2026-04-01&to=2026-05-31&card=nothing')->assertOk()
        ->assertJsonPath('data.totals.collected', 20000);
});

it('drills fee dues and defaulters: a card narrows the list, a student opens their collection', function (string $key, bool $late, string $name, int $paid) {
    ($this->token)(['reports.fees.dues', 'reports.fees.defaulters', 'fees.dues']);

    $service = app(FeeDuesReportService::class);
    $top = $this->getJson("/api/v1/reports/{$key}")->assertOk()->json('data');

    // Every card the page can pick drills to it, and the list it opens
    // totals to what the web lists for that card.
    $lines = $service->lines([], $late);
    $defaulters = $service->defaulters($lines);
    $drilled = 0;
    foreach ($top['summary'] as $stat) {
        if (! isset($stat['drill']) || ! isset($stat['drill']['query']['card'])) {
            continue;
        }
        $card = $stat['drill']['query']['card'];
        [, , $down] = followDrill($this, $key, appliedFilters($top), $stat['drill']);
        $web = $service->totals($service->listed($lines, $defaulters, $card));
        expect((float) $down['totals']['balance'])->toEqual($web['balance'])
            ->and(collect($down['filters'])->firstWhere('name', 'card')['value'])->toBe($card);
        $drilled++;
    }
    expect($drilled)->toBeGreaterThan(3);

    // The fee head line totals as its card: everybody's balance here.
    $head = collect($top['summary'])->first(fn (array $s) => str_starts_with($s['label'], 'Fee: '));
    expect($head['value'])->toEqual($top['totals']['balance']);

    // A student's line opens fees-collection for them, the session so far.
    $student = Student::query()->where('first_name', $name)->firstOrFail();
    $row = collect($top['rows'])->first(fn (array $r) => $r['student']['text'] === $name.' Das');
    expect($row['drill']['key'])->toBe('fees-collection')
        ->and($row['drill']['query'])->toBe(['from' => '2026-04-01', 'to' => '2026-05-12', 'student_id' => (string) $student->id]);
    [, , $own] = followDrill($this, $key, appliedFilters($top), $row['drill']);
    expect($own['totals']['collected'])->toEqual($paid)
        ->and(collect($own['rows'])->pluck('drill')->filter()->all())->toBe([]);
})->with([['fees-dues', false, 'Asha', 10000], ['fees-defaulters', true, 'Chandu', 6000]]);

it('drills concessions from a student line to their entries', function () {
    ($this->token)(['fees.dues']);

    $ledger = app(FeeLedgerService::class);
    $demand = FeeDemand::query()->where('student_id', $this->bina->id)->orderBy('due_date')->firstOrFail();
    $ledger->waive($demand, 1500, 'Hardship', '2026-05-10');

    $top = $this->getJson('/api/v1/reports/fees-concessions')->assertOk()->json('data');
    expect(statOf($top, 'Students')['drill']['query'])->toBe(['view' => 'students']);

    [, $q, $students] = followDrill($this, 'fees-concessions', appliedFilters($top), statOf($top, 'Students')['drill']);
    $bina = collect($students['rows'])->first(fn (array $r) => $r['student']['text'] === 'Bina Das');
    expect($bina['amount'])->toEqual(1500)
        ->and($students['totals']['amount'])->toEqual($top['totals']['amount']);

    [, , $entries] = followDrill($this, 'fees-concessions', $q, $bina['drill']);
    expect(collect($entries['filters'])->firstWhere('name', 'view')['value'])->toBe('entries')
        ->and($entries['totals']['amount'])->toEqual($bina['amount'])
        ->and(count($entries['rows']))->toBe($bina['entries'])
        ->and(collect($entries['rows'])->pluck('drill')->filter()->all())->toBe([]);
});

it('drills the fee summary to a student collection', function () {
    ($this->token)(['fees.dues']);

    $top = $this->getJson('/api/v1/reports/fees-summary')->assertOk()->json('data');
    $chandu = collect($top['rows'])->first(fn (array $r) => $r['student']['text'] === 'Chandu Das');
    expect($chandu['drill']['key'])->toBe('fees-collection');

    [, , $own] = followDrill($this, 'fees-summary', appliedFilters($top), $chandu['drill']);
    expect($own['totals']['collected'])->toEqual($chandu['paid'])
        ->and($own['subtitle'])->toBe('1 Apr 2026 to 12 May 2026 · Chandu Das');
});

it('drills head-wise students to their collection over the same dates', function () {
    ($this->token)(['fees.dues']);

    $top = $this->getJson('/api/v1/reports/fees-head-wise?view=students&from=2026-04-15&to=2026-05-31')->assertOk()->json('data');
    $asha = collect($top['rows'])->first(fn (array $r) => $r['name']['text'] === 'Asha Das');
    expect($asha['drill']['query'])->toBe(['from' => '2026-04-15', 'to' => '2026-05-31', 'student_id' => (string) $this->asha->id]);

    [, , $own] = followDrill($this, 'fees-head-wise', appliedFilters($top), $asha['drill']);
    expect($own['totals']['collected'])->toEqual($asha['total']);
});

it('drills students class-wise: class, its sections, a value, the students', function () {
    ($this->token)(['students.incomplete']);

    $top = $this->getJson('/api/v1/reports/students-class-wise')->assertOk()->json('data');
    $five = collect($top['rows'])->firstWhere('group', 'Class V');

    [, $q, $sections] = followDrill($this, 'students-class-wise', appliedFilters($top), $five['drill']);
    expect(collect($sections['rows'])->pluck('group')->all())->toBe(['A', 'B'])
        ->and($sections['totals']['total'])->toBe($five['total']);

    $a = collect($sections['rows'])->firstWhere('group', 'A');
    [, $q, $values] = followDrill($this, 'students-class-wise', $q, $a['drill']);
    expect($values['totals']['students'])->toBe($a['total'])
        ->and(collect($values['rows'])->sum('students'))->toBe($a['total']);

    $value = collect($values['rows'])->first(fn (array $r) => $r['students'] > 0);
    [, , $list] = followDrill($this, 'students-class-wise', $q, $value['drill']);
    expect(count($list['rows']))->toBe($value['students'])
        ->and($list['rows'][0]['student'])->toBe(['text' => 'Asha Das', 'rte' => true])
        ->and($list['rows'][0])->not->toHaveKey('drill');

    // A value card in the class: that value's students across its sections.
    $card = collect($sections['summary'])->first(fn (array $s) => isset($s['drill']));
    [, , $cardList] = followDrill($this, 'students-class-wise', appliedFilters($sections), $card['drill']);
    expect(count($cardList['rows']))->toBe($card['value']);
});

it('drills staff attendance from a person in the month to their days', function () {
    ($this->token)(['reports.attendance.staff']);

    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    app(AttendanceService::class)->markStaffDay($asha, CarbonImmutable::parse('2026-05-11'), AttendanceStatus::PRESENT);
    app(AttendanceService::class)->markStaffDay($asha, CarbonImmutable::parse('2026-05-12'), AttendanceStatus::ABSENT);

    $month = $this->getJson('/api/v1/reports/staff-attendance')->assertOk()->json('data');
    $row = collect($month['rows'])->firstWhere('staff', 'Asha Rao');
    expect($row['drill']['query'])->toBe(['staff_id' => (string) $asha->id]);

    [, , $days] = followDrill($this, 'staff-attendance', appliedFilters($month), $row['drill']);
    $byDate = collect($days['rows'])->keyBy('date');
    expect(count($days['rows']))->toBe(31)
        ->and($byDate['2026-05-11']['status'])->toBe(['text' => 'Present', 'tone' => 'good'])
        ->and($byDate['2026-05-12']['status'])->toBe(['text' => 'Absent', 'tone' => 'bad'])
        ->and($byDate['2026-05-10']['status']['text'])->toBe('Sunday')
        ->and(statOf($days, 'Present')['value'])->toBe($row['present'])
        ->and(statOf($days, 'Absent')['value'])->toBe($row['absent'])
        ->and(collect($days['filters'])->firstWhere('name', 'staff_id')['options'])->toBe([['value' => (string) $asha->id, 'label' => 'Asha Rao']])
        ->and(collect($days['rows'])->pluck('drill')->filter()->all())->toBe([]);

    // The day view has no drill.
    $day = $this->getJson('/api/v1/reports/staff-attendance?view=day&date=2026-05-11')->assertOk()->json('data');
    expect(collect($day['rows'])->pluck('drill')->filter()->all())->toBe([]);
});

it('offers the step into Fee collection only to a login that may open it', function () {
    // Dues without fees.dues: the student lines carry no drill, so no tap ends in a 403.
    ($this->token)(['reports.fees.dues']);
    $rows = $this->getJson('/api/v1/reports/fees-dues')->assertOk()->json('data.rows');
    expect($rows)->not->toBeEmpty();
    foreach ($rows as $row) {
        expect($row['drill'] ?? null)->toBeNull();
    }

    ($this->token)(['reports.fees.dues', 'fees.dues']);
    $rows = $this->getJson('/api/v1/reports/fees-dues')->assertOk()->json('data.rows');
    expect($rows[0]['drill']['key'])->toBe('fees-collection');
});
