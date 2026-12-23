<?php

use App\Listeners\Accounts\FeePoster;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeLedgerService;
use App\Services\FeePaymentImportService;
use App\Services\FeeStructureService;
use App\Services\TransportFeeService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/*
| Transport fees in the fee payments sheet (owner, 2026-11-18: "Transport Fee
| yea student wise add hoga like previous year fees"): a student's "Transport
| Fee" rows give the student ONE transport line (as Collect fees -> Transport
| fees does) of what the rows paid and let off, and the rows pay it as normal
| receipts - credited to the "Transport fees" income ledger in Accounts and
| shown on Fee collection and Fee collection summary.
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

    $this->sidharth = Student::where('admission_no', '889923')->sole();
    $this->kartik = Student::where('admission_no', '889924')->sole();
    $this->import = app(FeePaymentImportService::class);
    $this->transport = app(TransportFeeService::class);
});

afterEach(function () {
    if (isset($this->file) && is_file($this->file)) {
        unlink($this->file);
    }
});

/** A "Fee Payments" workbook in the school's own columns, with Discount; returns its path. */
function transportFeesBook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'feetr').'.xlsx';

    Sheet::writeBook($path, [[
        'name' => 'Fee Payments',
        'headings' => ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Discount', 'Mode', 'Remarks'],
        'rows' => $rows,
    ]]);

    return $path;
}

/** Import the rows; $commit false is the page's Check. */
function importTransportBook(object $test, array $rows, bool $addTransport = true, bool $commit = true): array
{
    $test->file = transportFeesBook($rows);

    return $test->import->import($test->import->read($test->file), $commit, $test->admin, false, false, false, null, [], $addTransport);
}

/** The sheet line => why it is left out. */
function transportReasons(array $result): array
{
    return collect($result['rejected'])->mapWithKeys(fn ($r) => [$r['row'] => $r['reason']])->all();
}

it('gives each student one transport line from the Transport Fee rows, paid by receipts that reach accounts and the reports', function () {
    $result = importTransportBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3300, '', '', 'cash', 'Receipt 31014'],
        /* 3 */ ['889924', 'Kartik Sharma', '10/08/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3000, 50, 300, 'online', 'Receipt 32001 | route changed'],
        /* 4 */ ['889923', 'Sidharth Yadav', '15/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 4200, '', '', 'cash', ''],
        // Tuition on the same sheet still comes in on its instalment.
        /* 5 */ ['889923', 'Sidharth Yadav', '15/05/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5400, '', '', 'cash', ''],
    ]);

    expect(transportReasons($result))->toBe([])
        ->and(collect($result['imported'])->pluck('row')->sort()->values()->all())->toBe([2, 3, 4, 5])
        ->and($result['transport_fees'])->toHaveCount(2)
        ->and(FeePaymentImportService::totals($result)['transport_fees_amount'])->toBe(10800.0);

    // One line per student: what the rows paid and let off (the fine is not the fee), dated the first payment.
    $kartik = array_values($this->transport->lines($this->kartik));
    $sidharth = array_values($this->transport->lines($this->sidharth));

    expect($kartik)->toHaveCount(1)
        ->and($kartik[0]['amount'])->toBe(6600.0)
        // Paid: the fee and the fine taken on it.
        ->and($kartik[0]['paid'])->toBe(6350.0)
        ->and($kartik[0]['outstanding'])->toBe(0.0)
        ->and($kartik[0]['detail'])->toBe('From the fee payments sheet, rows 2, 3')
        ->and(FeeDemand::find($kartik[0]['id'])->due_date->toDateString())->toBe('2026-05-05')
        ->and($sidharth[0]['amount'])->toBe(4200.0)
        ->and($sidharth[0]['outstanding'])->toBe(0.0);

    // Kartik's two receipts, every line on the transport line; the fine on the second.
    $receipts = FeeReceipt::with('lines')->where('student_id', $this->kartik->id)->orderBy('receipt_date')->get();

    expect($receipts)->toHaveCount(2)
        ->and($receipts->pluck('receipt_date')->map->toDateString()->all())->toBe(['2026-05-05', '2026-08-10'])
        ->and((float) $receipts[0]->total_amount)->toBe(3300.0)
        ->and((float) $receipts[1]->total_amount)->toBe(3050.0)
        ->and((float) $receipts[1]->fine_amount)->toBe(50.0)
        ->and($receipts->flatMap->lines->pluck('fee_demand_id')->unique()->values()->all())->toBe([$kartik[0]['id']])
        ->and($receipts->flatMap->lines->pluck('head_name')->unique()->values()->all())->toBe([TransportFeeService::HEAD_NAME]);

    // Accounts: Cr Transport fees for the fee, Cr Late fine for the fine.
    $credits = function (FeeReceipt $receipt) {
        $voucher = Voucher::with('lines.ledger')->where('source_key', FeePoster::receiptKey($receipt->id))->sole();

        return $voucher->lines->filter(fn ($l) => (float) $l->credit_amount > 0)
            ->mapWithKeys(fn ($l) => [$l->ledger->name => (float) $l->credit_amount])->all();
    };

    expect($credits($receipts[0]))->toBe(['Transport fees' => 3300.0])
        ->and($credits($receipts[1]))->toBe(['Transport fees' => 3000.0, 'Late fine' => 50.0]);

    // Fee collection report: both receipts, named as transport fees.
    $report = app(FeeCollectionReportService::class);
    $filters = ['from' => '2026-04-01', 'to' => '2026-11-18', 'show' => FeeCollectionReportService::SHOW_RECEIPTS, 'search' => '889924'];
    $lines = $report->linesFor($report->lines($filters)->get(), $filters);

    expect(collect($lines)->pluck('fees')->all())->toBe([3300.0, 3000.0])
        ->and(collect($lines)->pluck('head')->unique()->all())->toBe([TransportFeeService::HEAD_NAME])
        ->and($report->summary(['from' => '2026-04-01', 'to' => '2026-11-18'])['total'])->toBe(15950.0);

    // Fee collection summary: the transport head has its column, settled.
    $summary = app(FeeCollectionSummaryService::class)->report($this->session);
    $headId = (int) FeeHead::where('system_key', TransportFeeService::HEAD_KEY)->value('id');
    $row = collect($summary['rows'])->first(fn ($r) => $r['student']->id === $this->kartik->id);

    expect(collect($summary['heads'])->pluck('id')->all())->toContain($headId)
        ->and($row['heads'][$headId]['fee'])->toBe(6600.0)
        ->and($row['heads'][$headId]['balance'])->toBe(0.0);
});

it('leaves the Transport Fee rows out, saying what to do, when the tick is off and no transport fee is given', function () {
    $result = importTransportBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3300, '', '', 'cash', ''],
    ], addTransport: false);

    expect(transportReasons($result)[2])->toContain('no transport fee is given to this student')
        ->and($this->transport->lines($this->kartik))->toBe([])
        ->and(FeeReceipt::count())->toBe(0);
});

it('pays a transport fee already given on Collect fees, when it covers the rows', function () {
    $this->transport->add($this->kartik, '9600.00', '₹800.00 a month × 12 months');

    $result = importTransportBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3300, '', '', 'cash', ''],
    ]);

    $lines = array_values($this->transport->lines($this->kartik));

    expect(transportReasons($result))->toBe([])
        ->and($result['transport_fees'])->toBe([])
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]['amount'])->toBe(9600.0)
        ->and($lines[0]['paid'])->toBe(3300.0);
});

it('raises an unpaid transport fee smaller than the rows, and leaves a part-paid one as it is', function () {
    $this->transport->add($this->kartik, '1000.00', 'typed on Collect fees');
    $partPaid = $this->transport->add($this->sidharth, '1000.00', 'typed on Collect fees');
    $this->import->import($this->import->read($this->file = transportFeesBook([
        ['889923', 'Sidharth Yadav', '01/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 400, '', '', 'cash', ''],
    ])), true, $this->admin);
    unlink($this->file);

    $result = importTransportBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3300, '', '', 'cash', ''],
        /* 3 */ ['889923', 'Sidharth Yadav', '06/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3000, '', '', 'cash', ''],
    ]);

    $kartik = array_values($this->transport->lines($this->kartik));

    expect($kartik)->toHaveCount(1)
        ->and($kartik[0]['amount'])->toBe(3300.0)
        ->and($kartik[0]['detail'])->toBe('From the fee payments sheet, row 2 (in place of the ₹1,000 entered before)')
        ->and(transportReasons($result))->toHaveKey(3)
        ->and(transportReasons($result)[3])->toContain('only ₹600 is still owed')
        ->and(array_keys($this->transport->lines($this->sidharth)))->toBe([$partPaid]);
});

it('brings nothing in twice, and a Check takes the transport line back', function () {
    $rows = [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2026-27', 'Transport Fee', '1st Instalment (One-time)', 3300, '', '', 'cash', ''],
    ];

    $check = importTransportBook($this, $rows, commit: false);
    expect($check['transport_fees'])->toHaveCount(1)
        ->and(collect($check['imported'])->pluck('row')->all())->toBe([2])
        ->and($this->transport->lines($this->kartik))->toBe([]);
    unlink($this->file);

    importTransportBook($this, $rows);
    unlink($this->file);
    $again = importTransportBook($this, $rows);

    expect($again['transport_fees'])->toBe([])
        ->and(transportReasons($again)[2])->toStartWith('Already imported')
        ->and($this->transport->lines($this->kartik))->toHaveCount(1)
        ->and(FeeReceipt::where('student_id', $this->kartik->id)->count())->toBe(1);
});
