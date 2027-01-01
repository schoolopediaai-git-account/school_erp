<?php

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\QueueTickController;
use App\Jobs\ImportFeePaymentsInBackground;
use App\Livewire\Fees\FeePaymentImport;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeePaymentImportRun;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\FeePaymentImportRunService;
use App\Services\FeePaymentImportService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
| A big fee payments sheet in the background (owner, 2026-11-18): more than
| 500 rows go in parts of 50 on the `imports` queue, the report grows in the
| run's JSON and becomes an Excel only when downloaded, a run that stops part
| way carries on from where it stopped, and no row is ever brought in twice.
| The host gives FTP only, so a cron service opens /queue/tick/<key>.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $lkg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'LKG', 'name' => 'LKG', 'sequence' => 20]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-10', graceDays: 7, names: [1 => 'April-June', 2 => 'July-Sept', 3 => 'Oct-Dec', 4 => 'Jan-Mar']);

    $structure = $fees->saveStructure(['code' => 'LKG', 'name' => 'LKG', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 21600]]);
    $fees->setScopes($version, [['school_class_id' => $lkg->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);

    foreach ([['889923', 'Sidharth', 'Yadav'], ['889924', 'Kartik', 'Sharma']] as [$adm, $first, $last]) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm,
            'first_name' => $first, 'middle_name' => null, 'last_name' => $last,
        ]);

        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $lkg->id, 'status' => 'ACTIVE',
        ]);

        $ledger->raiseDemands($ledger->assign($student, $version), '2026-04-01');
    }

    $this->lkg = $lkg;
    $this->version = $version;
    $this->runs = app(FeePaymentImportRunService::class);
    $this->import = app(FeePaymentImportService::class);
    $this->files = [];
});

afterEach(function () {
    foreach ($this->files as $file) {
        is_file($file) && unlink($file);
    }
});

/**
 * $count rows of ₹10 on the first instalment: each day both students pay
 * once in cash and once online - so every row is its own receipt.
 *
 * @return list<list<mixed>>
 */
function bigFeeRows(int $count): array
{
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        [$adm, $name] = $i % 2 === 0 ? ['889923', 'Sidharth Yadav'] : ['889924', 'Kartik Sharma'];
        $day = Carbon::parse('2026-04-01')->addDays(intdiv($i, 4))->format('d/m/Y');
        $mode = intdiv($i, 2) % 2 === 0 ? 'cash' : 'online';
        $rows[] = [$adm, $name, $day, '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 10, '', '', $mode, 'Row '.($i + 2)];
    }

    return $rows;
}

/**
 * $count rows of ₹10 spread over $students more students of LKG, a day
 * apart for each (so every row is its own receipt) - a real sheet's shape,
 * a few rows a student. Check goes one row a request and matches each row
 * after the student's earlier ones, so two students of 250 rows each would
 * make it slow for nothing.
 *
 * @return list<list<mixed>>
 */
function spreadFeeRows(object $test, int $count, int $students = 20): array
{
    $ledger = app(FeeLedgerService::class);
    $names = [];

    for ($j = 0; $j < $students; $j++) {
        $adm = (string) (770000 + $j);
        $student = Student::factory()->create([
            'school_id' => $test->school->id, 'admission_no' => $adm,
            'first_name' => 'Pupil', 'middle_name' => null, 'last_name' => 'No'.$j,
        ]);
        Enrollment::create([
            'school_id' => $test->school->id, 'academic_session_id' => $test->session->id,
            'student_id' => $student->id, 'school_class_id' => $test->lkg->id, 'status' => 'ACTIVE',
        ]);
        $ledger->raiseDemands($ledger->assign($student, $test->version), '2026-04-01');
        $names[] = [$adm, 'Pupil No'.$j];
    }

    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        [$adm, $name] = $names[$i % $students];
        $day = Carbon::parse('2026-04-01')->addDays(intdiv($i, $students))->format('d/m/Y');
        $rows[] = [$adm, $name, $day, '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 10, '', '', 'cash', 'Row '.($i + 2)];
    }

    return $rows;
}

function bigFeeBook(object $test, array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'feebig').'.xlsx';
    $test->files[] = $path;

    Sheet::writeBook($path, [[
        'name' => 'Fee Payments',
        'headings' => ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Discount', 'Mode', 'Remarks'],
        'rows' => $rows,
    ]]);

    return $path;
}

/** Start a run of the rows, with the queue held back, so each step is worked by hand. */
function startBigRun(object $test, array $rows): FeePaymentImportRun
{
    Queue::fake();
    $path = bigFeeBook($test, $rows);

    return $test->runs->start($test->import->read($path), 'imports/fee-payments/test.xlsx', 'big.xlsx', $test->admin, $test->session, [
        'carry' => false, 'add_dues' => true, 'add_transport' => true,
    ]);
}

/** Steps until the run's next part is all in (a part is written STEP_ROWS rows a step). */
function stepPart(object $test, FeePaymentImportRun $run): void
{
    $parts = (int) $run->refresh()->done_parts;

    while ((int) $run->refresh()->done_parts === $parts && $test->runs->step($run)) {
    }
}

/** Work the run to the end, as the queue would; returns the number of steps. */
function workRun(object $test, FeePaymentImportRun $run): int
{
    $steps = 0;

    while ($test->runs->step($run->refresh())) {
        $steps++;
    }

    return $steps + 1;
}

it('sends a sheet of more than 500 rows to the background, in parts of 50', function () {
    expect($this->runs->inBackground(500))->toBeFalse()
        ->and($this->runs->inBackground(501))->toBeTrue();

    $run = startBigRun($this, bigFeeRows(520));

    Queue::assertPushedOn('imports', ImportFeePaymentsInBackground::class);
    expect($run->status)->toBe(FeePaymentImportRun::WAITING)
        ->and($run->total_rows)->toBe(520)
        ->and($run->total_parts)->toBe(11)
        ->and(FeeReceipt::count())->toBe(0);

    // The set-up step, then a step per STEP_ROWS rows: ten parts of 50 and one of 20.
    expect(workRun($this, $run))->toBe(1 + 10 * 5 + 2);

    $run->refresh();
    expect($run->status)->toBe(FeePaymentImportRun::DONE)
        ->and($run->done_rows)->toBe(520)
        ->and($run->totals['rows_in'])->toBe(520)
        ->and($run->totals['rows_out'])->toBe(0)
        ->and((float) $run->totals['received'])->toBe(5200.0)
        ->and(FeeReceipt::count())->toBe(520);

    // The report is in the JSON (the parts are gone), and is an Excel only when asked for.
    $json = json_decode((string) file_get_contents(storage_path('app/'.$run->run_file)), true);
    expect($json['result']['imported'])->toHaveCount(520)
        ->and($json['parts'])->toBe([]);

    $excel = $this->runs->reportFile($run);
    $sheets = [];
    foreach (Sheet::rows($excel, 'Imported') as $cells) {
        $sheets[] = $cells;
    }
    expect(count($sheets))->toBe(521);
    unlink($excel);
    unlink(storage_path('app/'.$run->run_file));
});

it('puts the person who started it on the vouchers too, when the queue runs with nobody signed in (owner, 2026-12-30)', function () {
    $run = startBigRun($this, bigFeeRows(3));
    auth()->logout();
    workRun($this, $run);

    $receipts = FeeReceipt::all();
    expect($receipts)->toHaveCount(3)
        ->and($receipts->pluck('collected_by')->unique()->all())->toBe([$this->admin->id]);

    $vouchers = Voucher::where('source_type', 'fee_receipt')->get();
    expect($vouchers)->toHaveCount(3)
        ->and($vouchers->pluck('created_by')->unique()->all())->toBe([$this->admin->id]);

    unlink(storage_path('app/'.$run->refresh()->run_file));
});

it('adds each part to the report as it goes, so the report so far can be downloaded', function () {
    $run = startBigRun($this, bigFeeRows(520));

    $this->runs->step($run->refresh()); // set-up
    stepPart($this, $run); // part 1
    stepPart($this, $run); // part 2

    $run->refresh();
    expect($run->done_parts)->toBe(2)
        ->and($run->done_rows)->toBe(100)
        ->and($this->runs->view($run)['totals']['rows_in'])->toBe(100)
        ->and($this->runs->view($run)['percent'])->toBeGreaterThan(0)->toBeLessThan(100);

    $excel = $this->runs->reportFile($run);
    $count = 0;
    foreach (Sheet::rows($excel, 'Imported') as $cells) {
        $count++;
    }
    expect($count)->toBe(101);
    unlink($excel);
    unlink(storage_path('app/'.$run->run_file));
});

it('carries on a stopped run from where it stopped, with no row brought in twice', function () {
    $run = startBigRun($this, bigFeeRows(520));
    $this->runs->step($run->refresh());
    stepPart($this, $run);
    stepPart($this, $run);

    $this->runs->stop($run->refresh());
    expect($run->refresh()->status)->toBe(FeePaymentImportRun::STOPPED)
        ->and($this->runs->step($run))->toBeFalse()
        ->and(FeeReceipt::count())->toBe(100);

    $this->runs->resume($run);
    expect($run->refresh()->status)->toBe(FeePaymentImportRun::WAITING)
        ->and($run->done_parts)->toBe(2);

    workRun($this, $run);

    expect($run->refresh()->status)->toBe(FeePaymentImportRun::DONE)
        ->and($run->totals['rows_in'])->toBe(520)
        ->and(FeeReceipt::count())->toBe(520);
    unlink(storage_path('app/'.$run->run_file));
});

it('brings nothing in twice when a part is done again after the server stopped part way', function () {
    $run = startBigRun($this, bigFeeRows(520));
    $this->runs->step($run->refresh());
    $json = storage_path('app/'.$run->run_file);
    $before = (string) file_get_contents($json);
    $this->runs->step($run->refresh());

    // The server stopped after the step's rows were saved but before the run moved on.
    file_put_contents($json, $before);
    $run->refresh()->update(['done_parts' => 0, 'done_rows' => 0]);

    workRun($this, $run);

    $run->refresh();
    expect(FeeReceipt::count())->toBe(520)
        ->and($run->status)->toBe(FeePaymentImportRun::DONE);

    $reasons = collect(json_decode((string) file_get_contents(storage_path('app/'.$run->run_file)), true)['result']['rejected'])->pluck('reason');
    expect($reasons)->toHaveCount(FeePaymentImportRunService::STEP_ROWS)
        ->and($reasons->every(fn ($r) => str_starts_with($r, 'Already imported')))->toBeTrue();
    unlink(storage_path('app/'.$run->run_file));
});

it('carries on a run nothing has moved for ten minutes, and never starts a second one alongside', function () {
    $run = startBigRun($this, bigFeeRows(520));

    expect(fn () => startBigRun($this, bigFeeRows(520)))->toThrow(DomainRefusal::class);

    // Fresh: Carry on does nothing.
    Queue::fake();
    $this->runs->resume($run);
    Queue::assertNothingPushed();

    $this->travel(11)->minutes();
    $this->runs->resume($run->refresh());
    Queue::assertPushedOn('imports', ImportFeePaymentsInBackground::class);
    unlink(storage_path('app/'.$run->run_file));
});

it('answers the cron link only with its key', function () {
    $this->get('/queue/tick/'.str_repeat('a', 32))->assertNotFound();

    $this->get(QueueTickController::url())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
});

it('imports a big sheet in the background from the page, and shows the run when it is done', function () {
    $path = bigFeeBook($this, spreadFeeRows($this, 501));
    $upload = UploadedFile::fake()->createWithContent('payments.xlsx', (string) file_get_contents($path));

    // The queue is sync here: the run is worked to the end as soon as it starts.
    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->checkAll()
        ->assertSet('totals.rows_in', 501)
        ->call('import');

    $run = FeePaymentImportRun::sole();

    $page->assertSet('runId', $run->id)
        ->assertSee('data-import-state="run-done"', false)
        ->assertSee('Import another file');

    expect($run->status)->toBe(FeePaymentImportRun::DONE)
        ->and(FeeReceipt::count())->toBe(501);

    $page->call('downloadRunReport')->assertFileDownloaded();

    // Back on the page later, the card is still there until it is closed.
    Livewire::test(FeePaymentImport::class)->assertSet('runId', $run->id)->call('closeRun')->assertSet('runId', null);
    expect($run->refresh()->seen_at)->not->toBeNull();
    Livewire::test(FeePaymentImport::class)->assertSet('runId', null);
    @unlink(storage_path('app/'.$run->run_file));
});

it('sets up a big sheet a few students a step, so no step runs for minutes', function () {
    // 30 more admission numbers than SETUP_STUDENTS holds (not in the ERP: left out by the parts).
    $rows = bigFeeRows(520);
    for ($i = 0; $i < FeePaymentImportRunService::SETUP_STUDENTS + 5; $i++) {
        $rows[] = ['7700'.$i, 'Nobody '.$i, '01/04/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 10, '', '', 'cash', ''];
    }

    $run = startBigRun($this, $rows);

    // First step: SETUP_STUDENTS students, still setting up, and the card counts them.
    expect($this->runs->step($run->refresh()))->toBeTrue();
    $run->refresh();
    $json = json_decode((string) file_get_contents(storage_path('app/'.$run->run_file)), true);
    expect($run->phase)->toBe(FeePaymentImportRun::PHASE_SETUP)
        ->and($json['setup_done'])->toBe(FeePaymentImportRunService::SETUP_STUDENTS)
        ->and($json['setup_total'])->toBe(FeePaymentImportRunService::SETUP_STUDENTS + 7)
        ->and($this->runs->view($run)['count'])->not->toBeNull();

    // Second step: the rest, then the parts.
    expect($this->runs->step($run->refresh()))->toBeTrue();
    expect($run->refresh()->phase)->toBe(FeePaymentImportRun::PHASE_ROWS);

    workRun($this, $run);
    $run->refresh();
    expect($run->status)->toBe(FeePaymentImportRun::DONE)
        ->and($run->totals['rows_in'])->toBe(520)
        ->and(FeeReceipt::count())->toBe(520);
    @unlink(storage_path('app/'.$run->run_file));
});

it('asks again a minute later when the run is busy, so the run never stands still without a job', function () {
    $run = startBigRun($this, bigFeeRows(520));

    // A job the host cut off still holds the run's lock.
    $lock = Cache::lock('fee-payment-import-run:'.$run->id, 300);
    expect($lock->get())->toBeTrue();

    // The job that started the run has been picked up (its unique lock is free).
    Cache::lock('laravel_unique_job:'.ImportFeePaymentsInBackground::class.':'.$run->id)->forceRelease();
    Queue::fake();
    (new ImportFeePaymentsInBackground($run->id))->handle($this->runs);

    Queue::assertPushedOn('imports', ImportFeePaymentsInBackground::class, fn ($job) => $job->runId === $run->id && $job->delay !== null);
    expect($run->refresh()->phase)->toBe(FeePaymentImportRun::PHASE_SETUP);

    // The lock free again: the next job moves the run on.
    $lock->release();
    expect($this->runs->step($run->refresh()))->toBeTrue()
        ->and($this->runs->wasBusy())->toBeFalse();
    @unlink(storage_path('app/'.$run->run_file));
});

it('leaves out a receipt that keeps stopping the import, with why, and carries on after it', function () {
    $run = startBigRun($this, bigFeeRows(520));
    $this->runs->step($run->refresh()); // set-up
    stepPart($this, $run);              // part 1: 50 rows in

    // The next step is cut off by the host: first, one receipt at a time from there.
    $job = new ImportFeePaymentsInBackground($run->id);
    $job->failed(new MaxAttemptsExceededException('cut off'));
    expect($run->refresh()->done_rows)->toBe(50)
        ->and($run->status)->toBe(FeePaymentImportRun::WAITING);

    // The same single receipt cut off again: left out with why, and the run goes on.
    $job->failed(new MaxAttemptsExceededException('cut off'));
    expect($run->refresh()->done_rows)->toBe(52);

    workRun($this, $run);
    $run->refresh();
    expect($run->status)->toBe(FeePaymentImportRun::DONE)
        ->and($run->totals['rows_in'])->toBe(518)
        ->and($run->totals['rows_out'])->toBe(2)
        ->and(FeeReceipt::count())->toBe(518);

    $reasons = collect(json_decode((string) file_get_contents(storage_path('app/'.$run->run_file)), true)['result']['rejected'])->pluck('reason');
    expect($reasons->every(fn ($r) => str_starts_with($r, 'The server stopped while this row was being imported')))->toBeTrue();
    expect($this->runs->notImported($run))->not->toBeNull();
    @unlink(storage_path('app/'.$run->run_file));
});

it('leaves out a student whose set-up keeps failing, with why, and imports the rest', function () {
    $run = startBigRun($this, bigFeeRows(520));

    // The first set-up step errors twice: one student at a time, then that student is left out.
    $job = new ImportFeePaymentsInBackground($run->id);
    $job->failed(new RuntimeException('Deadlock found'));
    $job->failed(new RuntimeException('Deadlock found'));

    workRun($this, $run);
    $run->refresh();
    expect($run->status)->toBe(FeePaymentImportRun::DONE)
        ->and($run->totals['rows_in'])->toBe(260)
        ->and($run->totals['rows_out'])->toBe(260);

    $reasons = collect(json_decode((string) file_get_contents(storage_path('app/'.$run->run_file)), true)['result']['rejected'])->pluck('reason')->unique();
    expect($reasons)->toHaveCount(1)
        ->and($reasons->first())->toContain('The student could not be made ready')
        ->and($reasons->first())->toContain('Deadlock found');
    @unlink(storage_path('app/'.$run->run_file));
});

it('imports the rows Check read, without reading the Excel again', function () {
    Queue::fake();
    $path = bigFeeBook($this, spreadFeeRows($this, 501));
    $upload = UploadedFile::fake()->createWithContent('payments.xlsx', (string) file_get_contents($path));

    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->checkAll()
        ->assertSet('totals.rows_in', 501)
        // The big sheet's page reloads itself if Import never comes back.
        ->assertSee('data-import-watchdog', false);

    // The checked Excel gone: Import still has the rows.
    unlink(storage_path('app/'.$page->get('stored')));
    $page->call('import');

    $run = FeePaymentImportRun::sole();
    expect($run->total_rows)->toBe(501)
        ->and($run->status)->toBe(FeePaymentImportRun::WAITING);
    @unlink(storage_path('app/'.$run->run_file));
});

it('shows the import on its page and leaves the rest of the app open, with Stop asking on the card', function () {
    Queue::fake();
    $path = bigFeeBook($this, spreadFeeRows($this, 501));
    $upload = UploadedFile::fake()->createWithContent('payments.xlsx', (string) file_get_contents($path));

    $page = Livewire::test(FeePaymentImport::class)
        ->set('file', $upload)
        ->checkAll()
        ->call('import');

    $run = FeePaymentImportRun::sole();
    expect($run->status)->toBe(FeePaymentImportRun::WAITING);

    // No lock over the app (owner, 2026-11-25): the progress is on the card, the poll on.
    $page->assertDontSee('data-run-lock', false)
        ->assertDontSee('x-trap.inert', false)
        ->assertSee('data-run-progress', false)
        ->assertSee('wire:poll.5s.keep-alive="pollRun"', false)
        ->assertSee('You can work on other pages or close this one')
        ->assertDontSee('data-confirm-stop', false);

    // Stop asks on the card; Cancel keeps it running.
    $page->call('askStop')->assertSee('data-confirm-stop', false)
        ->set('confirmingStop', false)->assertDontSee('data-confirm-stop', false);
    expect($run->refresh()->status)->toBe(FeePaymentImportRun::WAITING);

    // Stopped: Carry on shows.
    $page->call('askStop')->call('stopRun')
        ->assertDontSee('data-confirm-stop', false)
        ->assertSee('dusk="resume-run"', false);
    expect($run->refresh()->status)->toBe(FeePaymentImportRun::STOPPED);
    @unlink(storage_path('app/'.$run->run_file));
});
