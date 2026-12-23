<?php

use App\Livewire\Fees\FeePaymentImport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeFineRule;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\FeePaymentImportService;
use App\Services\FeePaymentTemplateService;
use App\Services\FeeStructureService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fakes\RecordingProgressStream;

/*
| Student fees -> Import old fee payments (owner, 2026-11-06): the Excel is
| made from the school's own Fee setup with sample rows, then checked (nothing
| written) and imported as receipts - behind its own permission.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $ukg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'UKG', 'name' => 'UKG', 'sequence' => 30]);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    FeeFineRule::create(['school_id' => $this->school->id, 'mode' => 'PER_DAY', 'grace_days' => 0, 'amount' => 10, 'percent' => 0, 'cap_percent' => 100]);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-10', graceDays: 7, names: [1 => 'April-June', 2 => 'July-Sept', 3 => 'Oct-Dec', 4 => 'Jan-Mar']);

    $structure = $fees->saveStructure(['code' => 'UKG', 'name' => 'UKG', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 24000]]);
    $fees->setScopes($version, [['school_class_id' => $ukg->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'admission_no' => '7701',
        'first_name' => 'Meera', 'middle_name' => null, 'last_name' => 'Joshi',
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $ukg->id, 'status' => 'ACTIVE',
    ]);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');

    $this->files = [];
});

afterEach(function () {
    foreach ($this->files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    // What the page kept under storage/app/imports/fee-payments for this test.
    foreach (glob(storage_path('app/imports/fee-payments/*')) ?: [] as $kept) {
        if (filemtime($kept) >= $this->startedAt ?? 0) {
            @unlink($kept);
        }
    }
});

beforeEach(fn () => $this->startedAt = time());

/** The template as a temp file: sheet name => its rows (heading row first). */
function templateSheets(AcademicSession $session, array &$files): array
{
    $path = tempnam(sys_get_temp_dir(), 'feetpl').'.xlsx';
    $files[] = $path;
    app(FeePaymentTemplateService::class)->write($path, $session);

    $sheets = [];
    foreach (['How to fill', 'Fee Payments', 'Sample', 'Fee types', 'Students'] as $name) {
        $sheets[$name] = array_values(array_map(fn ($row) => array_map(fn ($c) => $c instanceof DateTimeInterface ? $c->format('d/m/Y') : $c, $row), iterator_to_array(Sheet::rows($path, $name))));
    }

    return $sheets;
}

/**
 * A school's sheet with the Concession and Discount columns as well: the
 * template has ten columns (owner, 2026-11-16), the import still reads these.
 */
const PAYMENT_HEADINGS_FULL = ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Concession', 'Discount', 'Mode', 'Remarks'];

function paymentsUpload(array $rows, array &$files): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'feeup').'.xlsx';
    $files[] = $path;

    Sheet::writeBook($path, [[
        'name' => FeePaymentTemplateService::SHEET,
        'headings' => count($rows[0] ?? []) > count(FeePaymentTemplateService::HEADINGS) ? PAYMENT_HEADINGS_FULL : FeePaymentTemplateService::HEADINGS,
        'rows' => $rows,
    ]]);

    return UploadedFile::fake()->createWithContent('payments.xlsx', (string) file_get_contents($path));
}

it('makes the Excel from the school\'s own Fee setup, with sample rows and its students', function () {
    $sheets = templateSheets($this->session, $this->files);

    expect($sheets['Fee Payments'])->toHaveCount(1)
        ->and($sheets['Fee Payments'][0])->toBe(FeePaymentTemplateService::HEADINGS)
        // The school's own ten columns (owner, 2026-11-16).
        ->and(FeePaymentTemplateService::HEADINGS)->toBe(['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Mode', 'Remarks'])
        ->and(array_slice(array_column($sheets['Fee types'], 1), 1, 5))->toBe([
            '1st Instalment (April-June)', '2nd Instalment (July-Sept)', '3rd Instalment (Oct-Dec)', '4th Instalment (Jan-Mar)', 'Previous Year Fee',
        ])
        ->and($sheets['Fee types'][1][0])->toBe('Tuition Fee')
        ->and($sheets['Students'][1])->toBe(['7701', 'Meera Joshi', 'UKG', '', 'Yes', 'No']);

    // The samples use this school's fee and its real instalment amount, and belong to nobody.
    $samples = array_slice($sheets['Sample'], 1);
    expect(collect($samples)->pluck(0)->unique()->every(fn ($adm) => str_starts_with($adm, 'SAMPLE-')))->toBeTrue()
        ->and($samples[0][4])->toBe('Tuition Fee')
        ->and((float) $samples[0][6])->toBe(6000.0)
        ->and(collect($samples)->pluck(4))->toContain('Previous Year Fee')
        ->and(collect($samples)->pluck(7)->filter()->isNotEmpty())->toBeTrue()
        ->and(collect($samples)->pluck(8)->filter()->isNotEmpty())->toBeTrue()
        ->and(collect($samples)->pluck(9)->filter()->isNotEmpty())->toBeTrue();
});

it('leaves the sample rows out if they are uploaded by mistake', function () {
    $sheets = templateSheets($this->session, $this->files);
    $upload = paymentsUpload(array_slice($sheets['Sample'], 1), $this->files);

    Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->checkAll()
        ->assertSet('totals.rows_in', 0)
        ->assertSee('Admission no SAMPLE-1 is not in the ERP.');
});

it('checks without writing, then imports the receipts with fine, concession and discount', function () {
    $upload = paymentsUpload([
        ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 5000, 75, 600, 400, 'Cash', 'Sibling'],
        ['7701', 'Meera Joshi', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 6000, '', '', '', 'Online', ''],
        ['9999', 'Nobody', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 6000, '', '', '', 'Cash', ''],
    ], $this->files);

    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->checkAll()
        ->assertSet('done', false)
        ->assertSet('totals.rows_in', 2)
        ->assertSet('totals.rows_out', 1)
        ->assertSet('totals.received', 11075.0)
        ->assertSee('Admission no 9999 is not in the ERP.');

    expect(FeeReceipt::count())->toBe(0);

    $page->call('askImport')->assertSet('confirmingImport', true)
        ->call('import')
        ->tap(fn ($page) => importAllParts($page))
        ->assertSet('done', true)
        ->assertSet('totals.concession', 600.0)
        ->assertSet('totals.discount', 400.0);

    $receipts = FeeReceipt::orderBy('receipt_date')->get();
    expect($receipts)->toHaveCount(2)
        ->and((float) $receipts[0]->total_amount)->toBe(5075.0)
        ->and((float) $receipts[0]->fine_amount)->toBe(75.0)
        ->and(FeeRules::FINE_NONE)->not->toBe(FeeFineRule::sole()->mode);

    $page->call('downloadReport')->assertFileDownloaded();
});

it('turns the automatic late fee off when the school picks it', function () {
    $upload = paymentsUpload([
        ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
    ], $this->files);

    Livewire::test(FeePaymentImport::class)
        ->set('lateFee', FeePaymentImport::LATE_FEE_OFF)
        ->set('file', $upload)
        ->checkAll()
        ->call('import')
        ->tap(fn ($page) => importAllParts($page))
        ->assertSet('done', true)
        ->assertSee('The automatic late fee is now off');

    expect(FeeFineRule::sole()->mode)->toBe(FeeRules::FINE_NONE)
        ->and((float) FeeFineRule::sole()->amount)->toBe(10.0);
});

it('is a page of its own on Settings -> Permissions, for admin, principal and accountant to start', function () {
    $catalogue = collect(Abilities::catalogue())->flatten(1);

    expect($catalogue->pluck('ability'))->toContain('fees.import')
        ->and(Abilities::defaults('admin'))->toContain('fees.import')
        ->and(Abilities::defaults('principal'))->toContain('fees.import')
        ->and(Abilities::defaults('accountant'))->toContain('fees.import')
        ->and(Abilities::defaults('clerk'))->not->toContain('fees.import')
        ->and(Abilities::defaults('teacher'))->not->toContain('fees.import');

    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher)->get(route('fees.import'))->assertForbidden();
    $this->actingAs($teacher)->get(route('fees.import.template'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('fees.import'))->assertOk()->assertSee('Import old fee payments');
});

it('shows Check and Import step by step on the busy cover, with real counts', function () {
    $progress = RecordingProgressStream::bind();

    $upload = paymentsUpload([
        ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
        ['7701', 'Meera Joshi', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 6000, '', '', '', 'Cash', ''],
        ['7701', 'Meera Joshi', '20/06/2026', '2025-26', 'Tuition Fee', 'Previous Year Fee', 3000, '', '', '', 'Cash', ''],
        ['7701', 'Meera Joshi', '25/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3300, '', '', '', 'Cash', ''],
    ], $this->files);

    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->call('check');

    // Check reads the file in its own request...
    $check = $progress->messages();
    expect($check[0]['steps'])->toBe(['Reading the file', 'Adding previous year dues', 'Adding transport fees', 'Checking the rows', 'Making the report'])
        ->and($progress->stepsSeen())->toBe([1, 4])
        ->and($progress->counts())->toContain('0 of 4 rows')
        // The bar only goes forward.
        ->and(array_column($check, 'percent'))->toBe(collect($check)->pluck('percent')->sort()->values()->all());

    // ...then checks one row a request (owner, 2026-11-26), the cover
    // counting them and naming the row being checked.
    $seen = [];
    while ($page->get('checking') !== null) {
        $cover = $page->viewData('background');
        expect($cover['step'])->toBe(4);
        $seen[] = $cover['count'].' | '.$cover['note'];
        $page->call('checkNext', $page->get('checkDone'));
    }

    // In the order the rows are matched: by date, as before.
    expect($seen)->toBe([
        '0 of 4 rows | Checking Row 2 · 7701',
        '1 of 4 rows | Checking Row 5 · 7701',
        '2 of 4 rows | Checking Row 4 · 7701',
        '3 of 4 rows | Checking Row 3 · 7701',
    ])
        ->and($page->viewData('background'))->toBeNull()
        ->and($page->get('totals.rows_in'))->toBe(4)
        ->and($page->get('totals.previous_dues'))->toBe(1)
        ->and($page->get('totals.transport_fees'))->toBe(1);

    $progress->forget();
    $page->call('import')->assertSet('done', false);

    // Import reads the file and enters the dues in its own request...
    $import = $progress->messages();
    expect($import[0]['steps'])->toBe(['Reading the file', 'Adding previous year dues', 'Adding transport fees', 'Writing the receipts', 'Making the report'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3, 4])
        ->and($progress->counts())->toContain('1 of 1 students')
        ->and(FeeReceipt::count())->toBe(0);

    // ...then the cover shows the rows written so far, between the parts.
    $cover = $page->viewData('background');
    expect($cover['steps'])->toBe(['Reading the file', 'Adding previous year dues', 'Adding transport fees', 'Writing the receipts', 'Making the report'])
        ->and($cover['step'])->toBe(4)
        ->and($cover['count'])->toBe('0 of 4 rows');

    expect(importAllParts($page))->toBe(1);
    $page->assertSet('done', true)->assertSet('running', null)->assertSet('totals.rows_in', 4)
        ->assertSet('totals.transport_fees', 1)
        ->assertSee('Transport fees given');

    expect($page->viewData('background'))->toBeNull()
        ->and(FeeReceipt::count())->toBe(4);
});

it('imports in parts of about 200 rows, never splitting a receipt (owner 2026-11-14)', function () {
    $row = fn (int $n, string $adm, string $date, string $mode = 'Cash') => ['row' => $n, 'admission_no' => $adm, 'date' => $date, 'mode' => $mode];

    $parts = FeePaymentImportService::parts([
        $row(2, '1', '2026-04-01'), $row(3, '2', '2026-04-01'), $row(4, '1', '2026-04-01'),
        $row(5, '3', '2026-04-02'), $row(6, '3', '2026-04-02', 'Online'), $row(7, '4', '2026-04-03'),
    ], 2);

    // Student 1's rows of 1 April stay in one part, and student 3's of 2 April (two modes) too.
    expect(array_map(fn (array $part) => array_column($part, 'row'), $parts))->toBe([[2, 4], [3], [5, 6], [7]]);

    $rows = [];
    for ($i = 0; $i < 450; $i++) {
        $rows[] = $row($i + 2, (string) ($i % 50), '2026-04-'.str_pad((string) (1 + intdiv($i, 50)), 2, '0', STR_PAD_LEFT));
    }

    expect(array_map('count', FeePaymentImportService::parts($rows)))->toBe([200, 200, 50]);
});

it('brings a part asked for twice in only once, and the report holds every part', function () {
    $upload = paymentsUpload([
        ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
        ['9999', 'Nobody', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 6000, '', '', '', 'Cash', ''],
    ], $this->files);

    // Only this test's run file counts: the folder is shared with the app on this machine.
    $runFilesBefore = glob(storage_path('app/imports/fee-payments/run-*.json')) ?: [];

    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->checkAll()
        ->call('import')
        ->assertSet('partsTotal', 1);

    // The page asks for part 0 twice (a double request): the second does nothing.
    $page->call('importNext', 0)->call('importNext', 0)
        ->assertSet('done', true)
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.rows_out', 1)
        ->assertSee('Admission no 9999 is not in the ERP.');

    expect(FeeReceipt::count())->toBe(1)
        ->and(array_values(array_diff(glob(storage_path('app/imports/fee-payments/run-*.json')) ?: [], $runFilesBefore)))->toBe([]);

    $page->call('downloadReport')->assertFileDownloaded();
});

it('leaves the previous year dues and transport fees steps out when they are not ticked', function () {
    $progress = RecordingProgressStream::bind();

    Livewire::test(FeePaymentImport::class)
        ->set('addPreviousDues', false)
        ->set('addTransport', false)
        ->set('file', paymentsUpload([
            ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
        ], $this->files))
        ->checkAll();

    expect($progress->messages()[0]['steps'])->toBe(['Reading the file', 'Checking the rows', 'Making the report']);
});

it('takes a corrected sheet in again by admission number when Replace is ticked (owner, 2026-11-25)', function () {
    Storage::fake('local');

    Livewire::test(FeePaymentImport::class)
        ->set('file', paymentsUpload([
            ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
        ], $this->files))
        ->checkAll()
        ->call('import')
        ->tap(fn ($page) => importAllParts($page))
        ->assertSet('done', true);

    $first = FeeReceipt::sole();

    // The amount was wrong: 5,500. Ticked, Check says what goes, Import replaces it.
    Livewire::test(FeePaymentImport::class)
        ->assertSet('replaceEarlier', false)
        ->set('replaceEarlier', true)
        ->set('file', paymentsUpload([
            ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 5500, '', '', '', 'Cash', ''],
        ], $this->files))
        ->checkAll()
        ->assertSet('totals.rows_in', 1)
        ->assertSet('replaced.receipts', 1)
        ->assertSeeHtml('dusk="replace-note"')
        ->call('import')
        ->tap(fn ($page) => importAllParts($page))
        ->assertSet('done', true);

    expect(FeeReceipt::whereKey($first->id)->exists())->toBeFalse()
        ->and((float) FeeReceipt::sole()->total_amount)->toBe(5500.0);
});

it('gives back the rows not imported under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    Storage::fake('local');

    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', paymentsUpload([
            ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', 'Rcpt 1'],
            ['7701', 'Meera Joshi', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 'six thousand', '', '', '', 'Cash', 'Rcpt 2'],
        ], $this->files))
        ->checkAll()
        ->call('import')
        ->tap(fn ($page) => importAllParts($page))
        ->assertSet('done', true)
        ->assertSet('totals.rows_out', 1)
        ->assertSee('Download 1 row not imported (Excel)');

    expect(FeeReceipt::count())->toBe(1);

    $file = downloadedWorkbook($page->call('downloadNotImported'));
    $this->files[] = $file;
    $sheets = workbookSheets($file);

    expect(array_keys($sheets))->toBe([FeePaymentTemplateService::SHEET])
        ->and($sheets[FeePaymentTemplateService::SHEET][0])->toBe([...PAYMENT_HEADINGS_FULL, 'Why not imported'])
        ->and(array_slice($sheets[FeePaymentTemplateService::SHEET][1], 0, 12))->toBe([7701, 'Meera Joshi', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 'six thousand', '', '', '', 'Cash', 'Rcpt 2'])
        ->and($sheets[FeePaymentTemplateService::SHEET][1][12])->toStartWith('Row 3: ')
        ->and($sheets[FeePaymentTemplateService::SHEET])->toHaveCount(2);

    // The amount fixed: the file goes back on the same page as it is.
    $fix = function (array $rows) {
        $rows[1][6] = 6000;

        return $rows;
    };

    Livewire::test(FeePaymentImport::class)
        ->set('file', fixedWorkbook($file, $fix))
        ->checkAll()
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.rows_out', 0)
        ->call('import')
        ->tap(fn ($page) => importAllParts($page))
        ->assertSet('done', true);

    expect(FeeReceipt::count())->toBe(2);

    // The same file again: that row is in already - left out, not taken twice.
    Livewire::test(FeePaymentImport::class)
        ->set('file', fixedWorkbook($file, $fix))
        ->checkAll()
        ->assertSet('totals.rows_in', 0)
        ->assertSet('totals.rows_out', 1)
        ->assertSee('Already imported as');

    expect(FeeReceipt::count())->toBe(2);
});

it('stops the check with the row and the reason when a row cannot be checked, instead of leaving the cover up', function () {
    $upload = paymentsUpload([
        ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
        ['7701', 'Meera Joshi', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 6000, '', '', '', 'Cash', ''],
    ], $this->files);

    $page = Livewire::test(FeePaymentImport::class)->set('file', $upload)->call('check');
    $file = storage_path('app/'.$page->get('checking'));
    expect($file)->toBeFile();

    $this->partialMock(FeePaymentImportService::class, function ($mock) {
        $mock->shouldReceive('import')->andThrow(new RuntimeException('Allowed memory size exhausted'));
    });

    $page->call('checkNext', 0)
        ->assertSet('checking', null)
        ->assertSet('checkStopped.at', 'Row 2 · 7701')
        ->assertSee('Check stopped')
        ->assertSee('The check stopped at Row 2 · 7701, after 0 of 2 rows.')
        ->assertSee('Allowed memory size exhausted');

    expect($page->viewData('background'))->toBeNull()
        // The check's own file is gone: nothing is left half way.
        ->and(is_file($file))->toBeFalse();

    // Start over clears it.
    $page->call('startOver')->assertSet('checkStopped', null)->assertDontSee('Check stopped');
});

it('stops the check when the page says a row never came back', function () {
    $upload = paymentsUpload([
        ['7701', 'Meera Joshi', '20/05/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 6000, '', '', '', 'Cash', ''],
        ['7701', 'Meera Joshi', '20/08/2026', '2026-27', 'Tuition Fee', '2nd Instalment (July-Sept)', 6000, '', '', '', 'Cash', ''],
    ], $this->files);

    $page = Livewire::test(FeePaymentImport::class)->set('file', $upload)->call('check')
        ->call('checkNext', 0)
        // The page waits for each row and says so when it never comes back.
        ->assertSee('$wire.checkStopped(1, \'timeout\')', false)
        ->assertSee('$wire.checkStopped(1, \'error\')', false);

    // An old row's word is ignored: only the row being checked counts.
    $page->call('checkStopped', 0, 'error')->assertSet('checkStopped', null);

    $page->call('checkStopped', 1, 'timeout')
        ->assertSet('checking', null)
        ->assertSee('The check stopped at Row 3 · 7701, after 1 of 2 rows.')
        ->assertSee('The server did not answer for 90 seconds while checking this row.');
});
